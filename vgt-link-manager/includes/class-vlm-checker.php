<?php
/**
 * Determines the HTTP status of an internal URL.
 *
 * Order: local file (uploads / wp-content) → redirect plugins (Rank Math, Redirection)
 *        → real HTTP request (no auto-follow) → WordPress-internal resolver as fallback
 *        when the request is blocked by a firewall / anti-bot or fails.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VLM_Checker {

	const MAX_HOPS = 6;

	private static $in_request = false;
	private static $memo       = array();

	public static function register_hooks() {
		add_action( 'http_api_curl', array( __CLASS__, 'curl_resolve' ), 10, 3 );
	}

	/** Force our own requests to connect to a configured server IP (bypass external firewall / CDN). */
	public static function curl_resolve( $handle, $args, $url ) {
		if ( ! self::$in_request ) {
			return;
		}
		$ip = VLM_Settings::get( 'loopback_ip' );
		if ( ! $ip || ! defined( 'CURLOPT_RESOLVE' ) ) {
			return;
		}
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( $host && VLM_URL::is_internal_host( $host ) ) {
			$port    = (int) wp_parse_url( $url, PHP_URL_PORT );
			$resolve = array( "{$host}:443:{$ip}", "{$host}:80:{$ip}" );
			if ( $port && ! in_array( $port, array( 80, 443 ), true ) ) {
				$resolve[] = "{$host}:{$port}:{$ip}";
			}
			curl_setopt( $handle, CURLOPT_RESOLVE, $resolve ); // phpcs:ignore
		}
	}

	public static function status_class( $code ) {
		$code = (int) $code;
		if ( $code >= 200 && $code < 300 ) {
			return 'ok';
		}
		if ( $code >= 300 && $code < 400 ) {
			return 'redirect';
		}
		if ( $code >= 400 && $code < 500 ) {
			return 'broken';
		}
		if ( $code >= 500 ) {
			return 'server_error';
		}
		return 'error';
	}

	/**
	 * Check a link row and persist the result.
	 *
	 * @param object $link    Row from vlm_links.
	 * @param int    $scan_id Current scan id.
	 */
	public static function check_and_save( $link, $scan_id = 0 ) {
		global $wpdb;
		$url = 'malformed' === $link->kind ? strtok( (string) $link->fix_url, '#' ) : $link->url;
		$res = self::check( $url );

		$class = 'malformed' === $link->kind ? 'malformed' : self::status_class( $res['code'] );
		$data  = array(
			'status_code'  => (int) $res['code'],
			'status_class' => $class,
			'final_url'    => $res['final_url'],
			'final_code'   => (int) $res['final_code'],
			'chain'        => wp_json_encode( $res['chain'] ),
			'check_source' => $res['source'],
			'check_note'   => substr( (string) $res['note'], 0, 250 ),
			'checked_at'   => current_time( 'mysql' ),
			'checked_scan' => (int) $scan_id,
		);
		if ( 'broken' !== $class ) {
			$data['notified'] = 0;
		}
		$wpdb->update( VLM_DB::links(), $data, array( 'id' => (int) $link->id ) );
		return $data;
	}

	/**
	 * @return array{code:int, final_url:string, final_code:int, chain:array, source:string, note:string}
	 */
	public static function check( $url ) {
		if ( isset( self::$memo[ $url ] ) ) {
			return self::$memo[ $url ];
		}
		$res = self::resolve_chain( $url );
		self::$memo[ $url ] = $res;
		return $res;
	}

	public static function reset_memo() {
		self::$memo = array();
	}

	/** Follow redirects hop by hop. */
	private static function resolve_chain( $url ) {
		$chain  = array();
		$first  = null;
		$source = '';
		$note   = '';
		$cur    = $url;
		$seen   = array();

		for ( $i = 0; $i < self::MAX_HOPS; $i++ ) {
			if ( isset( $seen[ $cur ] ) ) {
				$note = 'Vòng lặp redirect';
				$chain[] = array( 'url' => $cur, 'code' => 0 );
				break;
			}
			$seen[ $cur ] = true;
			$hop          = self::check_single( $cur );
			$chain[]      = array( 'url' => $cur, 'code' => $hop['code'], 'source' => $hop['source'] );
			if ( null === $first ) {
				$first  = $hop;
				$source = $hop['source'];
				$note   = $hop['note'];
			} elseif ( $hop['note'] && ! $note ) {
				$note = $hop['note'];
			}
			if ( $hop['code'] >= 300 && $hop['code'] < 400 && ! empty( $hop['location'] ) ) {
				$next = $hop['location'];
				$p    = wp_parse_url( $next );
				if ( ! empty( $p['host'] ) && ! VLM_URL::is_internal_host( $p['host'] ) ) {
					$chain[] = array( 'url' => $next, 'code' => 0, 'source' => 'external' );
					$note    = $note ? $note : 'Redirect ra ngoài site';
					break;
				}
				$cur = $next;
				continue;
			}
			break;
		}

		$last = end( $chain );
		return array(
			'code'       => (int) $first['code'],
			'final_url'  => count( $chain ) > 1 ? $last['url'] : '',
			'final_code' => (int) $last['code'],
			'chain'      => $chain,
			'source'     => $source,
			'note'       => $note,
		);
	}

	/**
	 * Status of a single URL without following redirects.
	 *
	 * @return array{code:int, location:string, source:string, note:string}
	 */
	public static function check_single( $url ) {
		// 1. Static file.
		$file = self::check_file( $url );
		if ( $file ) {
			return $file;
		}
		// 2. Redirect plugins.
		$redir = self::check_redirect_plugins( $url );
		if ( $redir ) {
			return $redir;
		}
		// 3. HTTP.
		if ( 'internal' !== VLM_Settings::get( 'check_mode' ) ) {
			$http = self::check_http( $url );
			if ( empty( $http['blocked'] ) ) {
				return $http;
			}
			$internal         = self::check_internal( $url );
			$internal['note'] = $http['note'] . ' → dùng kết quả dò nội bộ';
			return $internal;
		}
		// 4. Internal resolver.
		return self::check_internal( $url );
	}

	/* ---------------------------------------------------------------- */

	private static function check_file( $url ) {
		$path = wp_parse_url( $url, PHP_URL_PATH );
		if ( ! $path || ! preg_match( '/\.[a-z0-9]{2,5}$/i', $path ) || preg_match( '/\.php$/i', $path ) ) {
			return null;
		}
		$path = rawurldecode( $path );
		$maps = array();
		$up   = wp_get_upload_dir();
		if ( ! empty( $up['baseurl'] ) ) {
			$maps[ (string) wp_parse_url( $up['baseurl'], PHP_URL_PATH ) ] = $up['basedir'];
		}
		$maps[ (string) wp_parse_url( content_url(), PHP_URL_PATH ) ]  = WP_CONTENT_DIR;
		$maps[ (string) wp_parse_url( includes_url(), PHP_URL_PATH ) ] = ABSPATH . WPINC;
		foreach ( $maps as $prefix => $dir ) {
			$prefix = untrailingslashit( $prefix );
			if ( '' !== $prefix && strpos( $path, $prefix . '/' ) === 0 ) {
				$rel = substr( $path, strlen( $prefix ) );
				if ( strpos( $rel, '..' ) !== false ) {
					return null;
				}
				$exists = file_exists( untrailingslashit( $dir ) . $rel );
				return array(
					'code'     => $exists ? 200 : 404,
					'location' => '',
					'source'   => 'file',
					'note'     => $exists ? '' : 'Không tìm thấy file trên server',
				);
			}
		}
		return null;
	}

	/** Rank Math and Redirection plugin rules. */
	private static function check_redirect_plugins( $url ) {
		global $wpdb;
		$home = VLM_URL::home();
		$p    = wp_parse_url( $url );
		$path = isset( $p['path'] ) ? $p['path'] : '/';
		if ( $home['path'] && strpos( $path, $home['path'] ) === 0 ) {
			$path = substr( $path, strlen( $home['path'] ) );
		}
		$req   = ltrim( $path, '/' ) . ( isset( $p['query'] ) ? '?' . $p['query'] : '' );
		$req_d = rawurldecode( $req );

		// Rank Math.
		$rm = $wpdb->prefix . 'rank_math_redirections';
		if ( self::table_exists( $rm ) ) {
			static $rm_rows = null;
			if ( null === $rm_rows ) {
				$rm_rows = $wpdb->get_results( "SELECT id, sources, url_to, header_code FROM {$rm} WHERE status = 'active'" ); // phpcs:ignore
			}
			foreach ( $rm_rows as $row ) {
				$sources = maybe_unserialize( $row->sources );
				if ( ! is_array( $sources ) ) {
					continue;
				}
				foreach ( $sources as $src ) {
					if ( empty( $src['pattern'] ) ) {
						continue;
					}
					$cmp = isset( $src['comparison'] ) ? $src['comparison'] : 'exact';
					$ci  = ! empty( $src['ignore'] ) && 'case' === $src['ignore'];
					if ( self::match_rule( $req_d, rawurldecode( $src['pattern'] ), $cmp, $ci ) ) {
						$code = (int) $row->header_code;
						$to   = (string) $row->url_to;
						if ( in_array( $code, array( 410, 451 ), true ) ) {
							return array( 'code' => $code, 'location' => '', 'source' => 'rankmath', 'note' => 'Rank Math redirect #' . $row->id );
						}
						if ( 'regex' === $cmp ) {
							$to = @preg_replace( self::regex_delim( $src['pattern'], $ci ), $to, $req_d ); // phpcs:ignore
						}
						return array( 'code' => $code ? $code : 301, 'location' => self::abs( $to ), 'source' => 'rankmath', 'note' => 'Rank Math redirect #' . $row->id );
					}
				}
			}
		}

		// Redirection (John Godley).
		$ri = $wpdb->prefix . 'redirection_items';
		if ( self::table_exists( $ri ) ) {
			static $ri_rows = null;
			if ( null === $ri_rows ) {
				$ri_rows = $wpdb->get_results( "SELECT id, url, regex, action_type, action_code, action_data FROM {$ri} WHERE status = 'enabled' AND match_type = 'url'" ); // phpcs:ignore
			}
			$req_slash = '/' . $req_d;
			foreach ( $ri_rows as $row ) {
				$hit = $row->regex ? (bool) @preg_match( self::regex_delim( $row->url, true ), $req_slash ) : ( untrailingslashit( strtolower( $row->url ) ) === untrailingslashit( strtolower( $req_slash ) ) ); // phpcs:ignore
				if ( ! $hit ) {
					continue;
				}
				$code = (int) $row->action_code;
				if ( 'error' === $row->action_type ) {
					return array( 'code' => $code ? $code : 404, 'location' => '', 'source' => 'redirection', 'note' => 'Redirection #' . $row->id );
				}
				if ( 'url' === $row->action_type ) {
					$to = (string) $row->action_data;
					if ( $row->regex ) {
						$to = @preg_replace( self::regex_delim( $row->url, true ), $to, $req_slash ); // phpcs:ignore
					}
					return array( 'code' => $code ? $code : 301, 'location' => self::abs( $to ), 'source' => 'redirection', 'note' => 'Redirection #' . $row->id );
				}
			}
		}
		return null;
	}

	private static function match_rule( $req, $pattern, $cmp, $ci ) {
		$a = trim( $req, '/' );
		$b = trim( $pattern, '/' );
		if ( $ci ) {
			$a = strtolower( $a );
			$b = strtolower( $b );
		}
		switch ( $cmp ) {
			case 'exact':
				return $a === $b;
			case 'contains':
				return '' !== $b && strpos( $a, $b ) !== false;
			case 'start':
				return '' !== $b && strpos( $a, $b ) === 0;
			case 'end':
				return '' !== $b && substr( $a, -strlen( $b ) ) === $b;
			case 'regex':
				return (bool) @preg_match( self::regex_delim( $pattern, $ci ), $req ); // phpcs:ignore
		}
		return false;
	}

	private static function regex_delim( $pattern, $ci ) {
		return '@' . str_replace( '@', '\\@', $pattern ) . '@' . ( $ci ? 'i' : '' );
	}

	private static function abs( $to ) {
		$to = trim( (string) $to );
		if ( preg_match( '#^https?://#i', $to ) ) {
			return $to;
		}
		return VLM_URL::home()['base'] . VLM_URL::home()['path'] . '/' . ltrim( $to, '/' );
	}

	private static function table_exists( $table ) {
		global $wpdb;
		static $cache = array();
		if ( ! isset( $cache[ $table ] ) ) {
			$cache[ $table ] = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table );
		}
		return $cache[ $table ];
	}

	/** Real HTTP request, no redirect following. */
	private static function check_http( $url ) {
		$args = array(
			'timeout'     => (int) VLM_Settings::get( 'timeout' ),
			'redirection' => 0,
			'user-agent'  => 'Mozilla/5.0 (compatible; VGT-Link-Checker/' . VLM_VERSION . '; +' . home_url( '/' ) . ')',
			'sslverify'   => VLM_Settings::get( 'loopback_ip' ) ? false : apply_filters( 'https_local_ssl_verify', true ),
			'headers'     => array( 'Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8' ),
		);
		self::$in_request = true;
		$r                = wp_remote_head( $url, $args );
		$code             = is_wp_error( $r ) ? 0 : (int) wp_remote_retrieve_response_code( $r );
		if ( is_wp_error( $r ) || in_array( $code, array( 403, 405, 501 ), true ) ) {
			$args['limit_response_size'] = 32768;
			$r                           = wp_remote_get( $url, $args );
			$code                        = is_wp_error( $r ) ? 0 : (int) wp_remote_retrieve_response_code( $r );
		}
		self::$in_request = false;

		if ( is_wp_error( $r ) ) {
			return array( 'code' => 0, 'location' => '', 'source' => 'http', 'note' => 'Lỗi kết nối: ' . $r->get_error_message(), 'blocked' => true );
		}

		$location = (string) wp_remote_retrieve_header( $r, 'location' );
		if ( $location && ! preg_match( '#^https?://#i', $location ) ) {
			$location = WP_Http::make_absolute_url( $location, $url );
		}

		// Firewall / anti-bot detection.
		$blocked = false;
		$note    = '';
		if ( in_array( $code, array( 403, 429, 503 ), true ) || wp_remote_retrieve_header( $r, 'cf-mitigated' ) ) {
			$blocked = true;
			$note    = 'HTTP ' . $code . ' — có thể bị tường lửa/anti-bot chặn';
		} elseif ( $location && preg_match( '#captcha|challenge|cpg|firewall#i', $location ) ) {
			$host = (string) wp_parse_url( $location, PHP_URL_HOST );
			if ( ! VLM_URL::is_internal_host( $host ) ) {
				$blocked = true;
				$note    = 'Bị chuyển tới trang chống bot (' . $host . ')';
			}
		}

		return array(
			'code'     => $code,
			'location' => $location,
			'source'   => 'http',
			'note'     => $note,
			'blocked'  => $blocked,
		);
	}

	/**
	 * Resolve a URL with WordPress itself (no HTTP). Used when HTTP is blocked or in "internal" mode.
	 */
	public static function check_internal( $url ) {
		global $wpdb;
		$home = VLM_URL::home();
		$p    = wp_parse_url( $url );
		$path = isset( $p['path'] ) ? $p['path'] : '/';
		$ok   = array( 'code' => 200, 'location' => '', 'source' => 'internal', 'note' => '' );

		if ( untrailingslashit( $path ) === $home['path'] ) {
			return $ok;
		}
		if ( ! empty( $p['query'] ) ) {
			parse_str( $p['query'], $q );
			if ( isset( $q['s'] ) || isset( $q['p'] ) || isset( $q['page_id'] ) ) {
				return $ok;
			}
		}

		$clean = $home['base'] . preg_replace( '#/page/\d+/?$#', '/', $path );

		$pid = url_to_postid( $url );
		if ( $pid ) {
			$post = get_post( $pid );
			if ( $post && 'publish' === $post->post_status ) {
				return self::compare_canonical( $clean, get_permalink( $pid ) );
			}
			if ( $post && 'private' === $post->post_status ) {
				return array( 'code' => 404, 'location' => '', 'source' => 'internal', 'note' => 'Bài ở trạng thái riêng tư' );
			}
		}

		$segments = array_values( array_filter( explode( '/', trim( preg_replace( '#/page/\d+/?$#', '/', $path ), '/' ) ) ) );
		$slug     = $segments ? sanitize_title( rawurldecode( end( $segments ) ) ) : '';

		if ( $slug ) {
			foreach ( VLM_Sources::taxonomies() as $tax ) {
				$term = get_term_by( 'slug', $slug, $tax );
				if ( $term ) {
					$link = get_term_link( $term );
					if ( ! is_wp_error( $link ) && untrailingslashit( strtolower( wp_parse_url( $link, PHP_URL_PATH ) ) ) === untrailingslashit( strtolower( wp_parse_url( $clean, PHP_URL_PATH ) ) ) ) {
						return self::compare_canonical( $clean, $link );
					}
				}
			}
			foreach ( get_post_types( array( 'public' => true ) ) as $pt ) {
				$arch = get_post_type_archive_link( $pt );
				if ( $arch && untrailingslashit( $arch ) === untrailingslashit( $clean ) ) {
					return self::compare_canonical( $clean, $arch );
				}
			}
			$old = (int) $wpdb->get_var( $wpdb->prepare( "SELECT m.post_id FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = '_wp_old_slug' AND m.meta_value = %s AND p.post_status = 'publish' LIMIT 1", $slug ) );
			if ( $old ) {
				return array( 'code' => 301, 'location' => get_permalink( $old ), 'source' => 'internal', 'note' => 'Slug cũ — WordPress tự chuyển hướng' );
			}
			if ( 'author' === ( isset( $segments[0] ) ? $segments[0] : '' ) && get_user_by( 'slug', $slug ) ) {
				return $ok;
			}
		}

		return array( 'code' => 404, 'location' => '', 'source' => 'internal', 'note' => 'Không khớp bài/trang/danh mục nào (dò nội bộ)' );
	}

	private static function compare_canonical( $url, $canonical ) {
		if ( $url === $canonical ) {
			return array( 'code' => 200, 'location' => '', 'source' => 'internal', 'note' => '' );
		}
		return array( 'code' => 301, 'location' => $canonical, 'source' => 'internal', 'note' => 'Khác URL chuẩn (canonical)' );
	}
}
