<?php
/**
 * URL parsing: decides whether a raw href/src is an internal link, normalises it,
 * and detects malformed internal links (typo scheme, Google redirect wrappers, http://, wrong host).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VLM_URL {

	private static $home = null;

	/** @return array{scheme:string,host:string,base:string,path:string} */
	public static function home() {
		if ( null === self::$home ) {
			$home       = home_url( '/' );
			$p          = wp_parse_url( $home );
			self::$home = array(
				'scheme' => isset( $p['scheme'] ) ? strtolower( $p['scheme'] ) : 'https',
				'host'   => isset( $p['host'] ) ? strtolower( $p['host'] ) : '',
				'path'   => isset( $p['path'] ) ? rtrim( $p['path'], '/' ) : '',
			);
			self::$home['base'] = self::$home['scheme'] . '://' . self::$home['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
		}
		return self::$home;
	}

	/** Hosts considered internal (canonical host, its www/non-www twin, extra hosts from settings). */
	public static function hosts() {
		static $hosts = null;
		if ( null === $hosts ) {
			$h     = self::home()['host'];
			$hosts = array( $h );
			$hosts[] = ( strpos( $h, 'www.' ) === 0 ) ? substr( $h, 4 ) : 'www.' . $h;
			$extra   = preg_split( '/[\s,]+/', (string) VLM_Settings::get( 'extra_hosts' ) );
			foreach ( $extra as $e ) {
				$e = strtolower( trim( $e ) );
				$e = preg_replace( '#^https?://#', '', $e );
				$e = rtrim( $e, '/' );
				if ( $e ) {
					$hosts[] = $e;
				}
			}
			$hosts = array_values( array_unique( $hosts ) );
		}
		return $hosts;
	}

	public static function reset_cache() {
		self::$home = null;
	}

	public static function is_internal_host( $host ) {
		$host = strtolower( preg_replace( '/:\d+$/', '', $host ) );
		$host = preg_replace( '/^[^@]*@/', '', $host );
		return in_array( $host, self::hosts(), true );
	}

	public static function is_image_path( $url ) {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		return (bool) preg_match( '/\.(jpe?g|png|gif|webp|avif|svg|bmp|ico|tiff?)$/i', $path );
	}

	/**
	 * Parse a raw URL (as found in content).
	 *
	 * @param string $raw            Raw attribute / field value.
	 * @param bool   $allow_relative Whether "/path" values count as internal links.
	 * @return array|null {key, kind (internal|malformed), fixed, fragment, check_url, is_image}
	 */
	public static function parse( $raw, $allow_relative = true ) {
		$s = trim( html_entity_decode( (string) $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( '' === $s || strlen( $s ) > 2000 || '#' === $s[0] ) {
			return null;
		}
		if ( preg_match( '#^(mailto|tel|sms|javascript|data|whatsapp|skype|viber|geo|callto|zalo|fb-messenger|intent):#i', $s ) ) {
			return null;
		}
		// Dynamic tokens (Bricks {post_url}, shortcodes, template vars).
		if ( strpos( $s, '{' ) !== false || strpos( $s, '[' ) === 0 || strpos( $s, '<' ) !== false ) {
			return null;
		}
		$home = self::home();

		// 1. Google redirect wrapper: https://www.google.com/url?q=<internal>...
		if ( preg_match( '#^(?:https?:)?//(?:www\.)?google\.[a-z.]+/url\?(.*)$#i', $s, $m ) ) {
			parse_str( $m[1], $q );
			$target = '';
			if ( ! empty( $q['q'] ) ) {
				$target = $q['q'];
			} elseif ( ! empty( $q['url'] ) ) {
				$target = $q['url'];
			}
			if ( $target ) {
				$inner = self::parse( $target, false );
				if ( $inner ) {
					$fixed = 'malformed' === $inner['kind'] ? $inner['fixed'] : $inner['key'] . ( '' !== $inner['fragment'] ? '#' . $inner['fragment'] : '' );
					return self::malformed( $s, $fixed, 'Link bọc qua Google redirect (copy từ Google Docs)' );
				}
			}
			return null;
		}

		// 2. Jetpack Photon CDN (i0.wp.com/www.site.com/...) — internal image served via CDN.
		if ( preg_match( '#^(?:https?:)?//i[0-3]\.wp\.com/([^?\#]+)#i', $s, $m ) ) {
			$inner = self::parse( 'https://' . $m[1], false );
			if ( $inner && 'internal' === $inner['kind'] ) {
				return $inner;
			}
			return null;
		}

		// 3. Well-formed absolute or protocol-relative URL.
		if ( preg_match( '#^(https?:)?//([^/?\#]+)(.*)$#is', $s, $m ) ) {
			if ( ! self::is_internal_host( $m[2] ) ) {
				return null;
			}
			list( $url, $frag ) = self::canonical( $m[3] );
			$scheme             = strtolower( rtrim( $m[1], ':' ) );
			$host               = strtolower( preg_replace( '/:\d+$/', '', preg_replace( '/^[^@]*@/', '', $m[2] ) ) );
			if ( $host !== $home['host'] ) {
				return self::malformed( $s, $url . ( '' !== $frag ? '#' . $frag : '' ), 'Sai tên miền (www / không www / domain cũ)' );
			}
			if ( 'http' === $scheme && 'https' === $home['scheme'] ) {
				return self::malformed( $s, $url . ( '' !== $frag ? '#' . $frag : '' ), 'Dùng http:// thay vì https://' );
			}
			return self::internal( $url, $frag );
		}

		// 4. Broken scheme in front of our domain: "ttps://", "https//", "htps:/", "www.site.com/..." (no scheme).
		$domains = implode( '|', array_map( 'preg_quote', self::hosts() ) );
		if ( preg_match( '#^([a-z:/\\\\]{0,12})(' . $domains . ')(?=[/?\#:]|$)(.*)$#is', $s, $m ) ) {
			list( $url, $frag ) = self::canonical( $m[3] );
			return self::malformed( $s, $url . ( '' !== $frag ? '#' . $frag : '' ), 'Sai cú pháp giao thức (vd. thiếu "h" trong https)' );
		}

		// 5. Root-relative path.
		if ( $allow_relative && '/' === $s[0] && ( ! isset( $s[1] ) || '/' !== $s[1] ) ) {
			list( $url, $frag ) = self::canonical( $s );
			return self::internal( $url, $frag );
		}

		return null;
	}

	/**
	 * Build canonical absolute URL from the part after the host. Returns [url_without_fragment, fragment].
	 */
	private static function canonical( $rest ) {
		$home = self::home();
		$frag = '';
		$pos  = strpos( $rest, '#' );
		if ( false !== $pos ) {
			$frag = substr( $rest, $pos + 1 );
			$rest = substr( $rest, 0, $pos );
		}
		$rest = preg_replace( '#^:\d+#', '', $rest ); // Drop port.
		if ( '' === $rest || ( '/' !== $rest[0] && '?' !== $rest[0] ) ) {
			$rest = '/' . ltrim( $rest, '/' );
		}
		if ( '?' === $rest[0] ) {
			$rest = '/' . $rest;
		}
		$rest = str_replace( ' ', '%20', $rest );
		return array( $home['base'] . $rest, $frag );
	}

	private static function internal( $url, $frag ) {
		// Admin / login / API URLs are not content links.
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$base = self::home()['path'];
		if ( preg_match( '#^' . preg_quote( $base, '#' ) . '/(wp-admin|wp-login\.php|wp-json|xmlrpc\.php)(/|$|\?)#', $path ) ) {
			return null;
		}
		return array(
			'key'       => $url,
			'kind'      => 'internal',
			'fixed'     => '',
			'fragment'  => $frag,
			'check_url' => $url,
			'is_image'  => self::is_image_path( $url ),
			'reason'    => '',
		);
	}

	private static function malformed( $raw, $fixed, $reason ) {
		$check = $fixed;
		$pos   = strpos( $check, '#' );
		if ( false !== $pos ) {
			$check = substr( $check, 0, $pos );
		}
		return array(
			'key'       => $raw,
			'kind'      => 'malformed',
			'fixed'     => $fixed,
			'fragment'  => '',
			'check_url' => $check,
			'is_image'  => self::is_image_path( $check ),
			'reason'    => $reason,
		);
	}

	/** Re-attach the fragment of an original raw URL to a new URL (when the new URL has none). */
	public static function with_fragment( $new_url, $raw ) {
		if ( strpos( $new_url, '#' ) !== false ) {
			return $new_url;
		}
		$raw = html_entity_decode( (string) $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$pos = strpos( $raw, '#' );
		if ( false === $pos ) {
			return $new_url;
		}
		$frag = substr( $raw, $pos + 1 );
		return '' === $frag ? $new_url : $new_url . '#' . $frag;
	}

	/** Make a user-entered URL absolute (relative "/x" → home base). */
	public static function absolutize( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return '';
		}
		if ( '/' === $url[0] && ( ! isset( $url[1] ) || '/' !== $url[1] ) ) {
			return self::home()['base'] . $url;
		}
		return $url;
	}

	/** Reason text for a malformed raw URL. */
	public static function malformed_reason( $raw ) {
		$p = self::parse( $raw );
		return $p ? $p['reason'] : '';
	}
}
