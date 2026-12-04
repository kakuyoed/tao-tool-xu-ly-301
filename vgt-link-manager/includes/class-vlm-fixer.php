<?php
/**
 * Applies fixes (replace / unlink / remove image / replace image / fix malformed),
 * logs every change with the full previous value, and supports undo.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VLM_Fixer {

	const REMOVE = "\0__VLM_REMOVE__\0";

	const OPS = array( 'replace', 'replace_final', 'fix_malformed', 'unlink', 'remove_image', 'replace_image' );

	/** Current batch ("lượt"): every change made by one click / one bulk action shares an id. */
	private static $batch = '';

	public static function begin_batch() {
		self::$batch = 'b' . gmdate( 'YmdHis' ) . strtolower( wp_generate_password( 6, false, false ) );
		return self::$batch;
	}

	public static function end_batch() {
		self::$batch = '';
	}

	public static function op_label( $op ) {
		$map = array(
			'replace'       => 'Thay URL',
			'replace_final' => 'Thay bằng URL đích (3xx)',
			'fix_malformed' => 'Sửa link dị dạng',
			'unlink'        => 'Gỡ link, giữ chữ',
			'remove_image'  => 'Gỡ ảnh',
			'replace_image' => 'Thay ảnh',
			'undo'          => 'Hoàn tác',
		);
		return isset( $map[ $op ] ) ? $map[ $op ] : $op;
	}

	/**
	 * @param int    $link_id
	 * @param string $op
	 * @param array  $args        new_url | attachment_id.
	 * @param int    $instance_id Limit to the source of one instance (0 = every source).
	 * @return array{ok:bool, sources:int, occurrences:int, messages:string[]}
	 */
	public static function apply( $link_id, $op, array $args = array(), $instance_id = 0 ) {
		$res  = array( 'ok' => false, 'sources' => 0, 'occurrences' => 0, 'messages' => array(), 'batch' => '' );
		$link = VLM_DB::get_link( $link_id );
		if ( ! $link ) {
			$res['messages'][] = 'Không tìm thấy link (có thể đã được xử lý).';
			return $res;
		}
		if ( ! in_array( $op, self::OPS, true ) ) {
			$res['messages'][] = 'Thao tác không hợp lệ.';
			return $res;
		}

		$ctx = array( 'new_url' => '', 'attachment_id' => 0, 'width' => 0, 'height' => 0 );
		switch ( $op ) {
			case 'replace':
				$ctx['new_url'] = esc_url_raw( VLM_URL::absolutize( isset( $args['new_url'] ) ? $args['new_url'] : '' ) );
				if ( ! $ctx['new_url'] ) {
					$res['messages'][] = 'URL mới không hợp lệ.';
					return $res;
				}
				break;
			case 'replace_final':
				if ( 'redirect' !== $link->status_class || ! $link->final_url ) {
					$res['messages'][] = 'Link này không có URL đích để thay.';
					return $res;
				}
				$ctx['new_url'] = $link->final_url;
				break;
			case 'fix_malformed':
				if ( 'malformed' !== $link->kind || ! $link->fix_url ) {
					$res['messages'][] = 'Link này không phải link dị dạng.';
					return $res;
				}
				$ctx['new_url'] = $link->fix_url;
				break;
			case 'replace_image':
				$att = isset( $args['attachment_id'] ) ? (int) $args['attachment_id'] : 0;
				$src = $att ? wp_get_attachment_image_src( $att, 'full' ) : false;
				if ( ! $src ) {
					$res['messages'][] = 'Ảnh được chọn không hợp lệ.';
					return $res;
				}
				$ctx['new_url']       = $src[0];
				$ctx['attachment_id'] = $att;
				$ctx['width']         = (int) $src[1];
				$ctx['height']        = (int) $src[2];
				break;
		}

		if ( $instance_id ) {
			$one       = VLM_DB::get_instance( $instance_id );
			$instances = ( $one && (int) $one->link_id === (int) $link->id ) ? array( $one ) : array();
		} else {
			$instances = VLM_DB::get_instances( $link->id );
		}
		if ( ! $instances ) {
			$res['messages'][] = 'Không còn vị trí nào chứa link này.';
			return $res;
		}

		$groups = array();
		foreach ( $instances as $in ) {
			$groups[ $in->source_type . '|' . $in->source_id . '|' . $in->field ] = $in;
		}

		$own_batch = ( '' === self::$batch );
		if ( $own_batch ) {
			self::begin_batch();
		}
		$res['batch'] = self::$batch;

		foreach ( $groups as $in ) {
			$desc = VLM_Sources::describe( $in );
			$name = $desc['type_label'] . ': ' . $desc['label'];

			if ( 'autolinks' === $in->source_type && in_array( $op, array( 'unlink', 'remove_image' ), true ) ) {
				$res['messages'][] = $name . ' — link do Autolinks Manager tự chèn, hãy tắt/xoá rule trong Autolinks Manager (hoặc dùng "Thay URL").';
				continue;
			}
			$raw = VLM_Sources::read( $in->source_type, $in->source_id, $in->field );
			if ( null === $raw ) {
				$res['messages'][] = $name . ' — không đọc được dữ liệu (có thể đã bị xoá).';
				continue;
			}
			if ( VLM_Sources::is_unsafe_raw( $in->source_type, $raw ) ) {
				$res['messages'][] = $name . ' — dữ liệu chứa object PHP, bỏ qua để tránh hỏng dữ liệu. Hãy sửa tay.';
				continue;
			}

			$ctx['type']  = $in->source_type;
			$ctx['field'] = $in->field;
			$count        = 0;
			$value        = VLM_Sources::decode( $in->source_type, $raw );
			$new_value    = self::transform( $value, $link->url, $op, $ctx, $count );
			if ( self::REMOVE === $new_value ) {
				$new_value = '';
			}
			if ( ! $count ) {
				$res['messages'][] = $name . ' — không tìm thấy link trong dữ liệu hiện tại (hãy quét lại).';
				continue;
			}
			$new_raw = VLM_Sources::encode( $in->source_type, $new_value, $raw );
			if ( $new_raw === $raw ) {
				continue;
			}
			if ( ! VLM_Sources::write( $in->source_type, $in->source_id, $in->field, $new_raw ) ) {
				$res['messages'][] = $name . ' — ghi dữ liệu thất bại.';
				continue;
			}
			self::log( $op, $link->url, $ctx['new_url'], $in, $name, $count, $raw, $new_raw );
			VLM_Scanner::rescan_source( $in->source_type, (int) $in->source_id, $in->field, (int) $in->object_id );
			$res['sources']++;
			$res['occurrences'] += $count;
		}

		if ( $own_batch ) {
			self::end_batch();
		}
		$res['ok'] = $res['sources'] > 0;
		if ( ! $res['ok'] ) {
			$res['batch'] = '';
		}
		do_action( 'vlm_after_fix', $link, $op, $ctx, $res );
		return $res;
	}

	private static function log( $op, $old_url, $new_url, $in, $label, $count, $old_raw, $new_raw ) {
		global $wpdb;
		$wpdb->insert(
			VLM_DB::log(),
			array(
				'created_at'   => current_time( 'mysql' ),
				'user_id'      => get_current_user_id(),
				'batch_id'     => self::$batch,
				'action'       => $op,
				'link_url'     => $old_url,
				'new_url'      => $new_url,
				'source_type'  => $in->source_type,
				'source_id'    => (int) $in->source_id,
				'object_id'    => (int) $in->object_id,
				'field'        => $in->field,
				'source_label' => substr( $label, 0, 250 ),
				'occurrences'  => (int) $count,
				'old_value'    => $old_raw,
				'new_value'    => $new_raw,
			)
		);
	}

	/**
	 * Undo a logged change (only when the data was not edited afterwards).
	 *
	 * @return array{ok:bool, message:string}
	 */
	public static function undo( $log_id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . VLM_DB::log() . ' WHERE id = %d', $log_id ) ); // phpcs:ignore
		if ( ! $row ) {
			return array( 'ok' => false, 'message' => 'Không tìm thấy bản ghi.' );
		}
		if ( $row->undone ) {
			return array( 'ok' => false, 'message' => 'Thay đổi này đã được hoàn tác trước đó.' );
		}
		$current = VLM_Sources::read( $row->source_type, $row->source_id, $row->field );
		if ( null === $current ) {
			return array( 'ok' => false, 'message' => 'Nguồn dữ liệu không còn tồn tại.' );
		}
		if ( (string) $current !== (string) $row->new_value ) {
			return array( 'ok' => false, 'message' => 'Dữ liệu đã bị sửa sau lần thay đổi này (bởi bạn hoặc thao tác khác), không thể hoàn tác an toàn. Hãy hoàn tác các thay đổi mới hơn trước, hoặc sửa tay.' );
		}
		if ( ! VLM_Sources::write( $row->source_type, $row->source_id, $row->field, $row->old_value ) ) {
			return array( 'ok' => false, 'message' => 'Ghi dữ liệu thất bại.' );
		}
		$wpdb->update( VLM_DB::log(), array( 'undone' => 1 ), array( 'id' => (int) $row->id ) );
		VLM_Scanner::rescan_source( $row->source_type, (int) $row->source_id, $row->field, (int) $row->object_id );
		return array( 'ok' => true, 'message' => 'Đã hoàn tác.' );
	}

	/**
	 * Undo every change of one batch ("lượt"). All-or-nothing: if any source was edited
	 * after the batch, nothing is restored.
	 *
	 * @return array{ok:bool, message:string, undone:int, sources:int}
	 */
	public static function undo_batch( $batch_id ) {
		global $wpdb;
		$batch_id = (string) $batch_id;
		$out      = array( 'ok' => false, 'message' => '', 'undone' => 0, 'sources' => 0 );
		if ( '' === $batch_id ) {
			$out['message'] = 'Thiếu mã lượt.';
			return $out;
		}
		if ( 0 === strpos( $batch_id, 'r' ) && ctype_digit( substr( $batch_id, 1 ) ) ) {
			// Old log rows (before batches existed) are their own batch.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . VLM_DB::log() . " WHERE id = %d AND batch_id = '' AND undone = 0", (int) substr( $batch_id, 1 ) ) ); // phpcs:ignore
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . VLM_DB::log() . ' WHERE batch_id = %s AND undone = 0 ORDER BY id DESC', $batch_id ) ); // phpcs:ignore
		}
		if ( ! $rows ) {
			$out['message'] = 'Lượt này đã được hoàn tác hoặc không tồn tại.';
			return $out;
		}

		// Pre-check: the newest change of each source in this batch must still be the current data.
		$latest = array();
		foreach ( $rows as $r ) {
			$k = $r->source_type . '|' . $r->source_id . '|' . $r->field;
			if ( ! isset( $latest[ $k ] ) ) {
				$latest[ $k ] = $r;
			}
		}
		$bad = array();
		foreach ( $latest as $r ) {
			$cur = VLM_Sources::read( $r->source_type, $r->source_id, $r->field );
			if ( null === $cur || (string) $cur !== (string) $r->new_value ) {
				$bad[] = $r->source_label;
			}
		}
		if ( $bad ) {
			$out['message'] = 'Không hoàn tác được vì các nguồn sau đã bị sửa tiếp sau lượt này: ' . implode( '; ', array_unique( $bad ) ) . '. Hãy hoàn tác các lượt mới hơn trước, hoặc sửa tay.';
			return $out;
		}

		$fails = array();
		foreach ( $rows as $r ) {
			$u = self::undo( $r->id );
			if ( $u['ok'] ) {
				$out['undone']++;
			} else {
				$fails[] = $r->source_label . ': ' . $u['message'];
			}
		}
		$out['sources'] = count( $latest );
		$out['ok']      = $out['undone'] > 0 && ! $fails;
		$out['message'] = $fails
			? 'Hoàn tác được ' . $out['undone'] . ' thay đổi, lỗi: ' . implode( '; ', $fails )
			: sprintf( 'Đã hoàn tác cả lượt: khôi phục %d nguồn dữ liệu.', $out['sources'] );
		return $out;
	}

	/* ------------------------------------------------------------------ *
	 * Transformations
	 * ------------------------------------------------------------------ */

	private static function matches( $raw, $key ) {
		$p = VLM_URL::parse( $raw, true );
		return $p && $p['key'] === $key;
	}

	private static function transform( $node, $key, $op, array $ctx, &$count ) {
		if ( is_array( $node ) ) {
			// Bricks link / image setting arrays: {type, url, ...} / {id, filename, url, full, size}.
			if ( isset( $node['url'] ) && is_string( $node['url'] ) && self::matches( $node['url'], $key ) ) {
				$is_link  = isset( $node['type'] );
				$is_image = isset( $node['id'] ) || isset( $node['filename'] );
				if ( 'unlink' === $op && $is_link ) {
					$count++;
					return self::REMOVE;
				}
				if ( 'remove_image' === $op && $is_image ) {
					$count++;
					return self::REMOVE;
				}
				if ( 'replace_image' === $op && $is_image ) {
					$count++;
					$node['url'] = $ctx['new_url'];
					if ( isset( $node['full'] ) ) {
						$node['full'] = $ctx['new_url'];
					}
					if ( isset( $node['id'] ) ) {
						$node['id'] = $ctx['attachment_id'];
					}
					if ( isset( $node['filename'] ) ) {
						$node['filename'] = wp_basename( $ctx['new_url'] );
					}
					return $node;
				}
			}
			foreach ( $node as $k => $v ) {
				if ( VLM_Extractor::skip_key( $k ) ) {
					continue;
				}
				$r = self::transform( $v, $key, $op, $ctx, $count );
				if ( self::REMOVE === $r ) {
					unset( $node[ $k ] );
				} else {
					$node[ $k ] = $r;
				}
			}
			return $node;
		}
		if ( $node instanceof stdClass ) {
			foreach ( get_object_vars( $node ) as $k => $v ) {
				$r = self::transform( $v, $key, $op, $ctx, $count );
				if ( self::REMOVE === $r ) {
					unset( $node->$k );
				} else {
					$node->$k = $r;
				}
			}
			return $node;
		}
		if ( is_string( $node ) && '' !== $node ) {
			return self::transform_string( $node, $key, $op, $ctx, $count );
		}
		return $node;
	}

	private static function transform_string( $s, $key, $op, array $ctx, &$count ) {
		// Plain value (whole string is the URL).
		if ( strpos( $s, '<' ) === false ) {
			$t = trim( $s );
			if ( '' === $t || preg_match( '/\s/', $t ) || ! self::matches( $t, $key ) ) {
				return $s;
			}
			$count++;
			switch ( $op ) {
				case 'unlink':
					return ( 'menu' === $ctx['type'] || '_menu_item_url' === $ctx['field'] ) ? '#' : '';
				case 'remove_image':
					return '';
				case 'replace_image':
					return $ctx['new_url'];
				default:
					$new = VLM_URL::with_fragment( $ctx['new_url'], $t );
					// Keep relative style when the original was relative.
					$base = VLM_URL::home()['base'];
					if ( '/' === $t[0] && strpos( $new, $base . '/' ) === 0 ) {
						$new = substr( $new, strlen( $base ) );
					}
					return $new;
			}
		}

		switch ( $op ) {
			case 'replace':
			case 'replace_final':
			case 'fix_malformed':
				$s = self::replace_in_tags( $s, $key, $ctx['new_url'], $count, false, $ctx );
				$s = self::replace_in_block_comments( $s, $key, $ctx['new_url'], $count );
				return $s;

			case 'replace_image':
				// Update Gutenberg image block id when the block contains the image.
				$s = preg_replace_callback(
					'#(<!--\s+wp:image\b)(.*?)(-->)(.*?)(<!--\s+/wp:image\s+-->)#s',
					function ( $m ) use ( $key, $ctx, &$count ) {
						if ( ! self::html_has_img( $m[4], $key ) ) {
							return $m[0];
						}
						$attrs = preg_replace( '/"id":\s*\d+/', '"id":' . (int) $ctx['attachment_id'], $m[2] );
						return $m[1] . $attrs . $m[3] . $m[4] . $m[5];
					},
					$s
				);
				return self::replace_in_tags( $s, $key, $ctx['new_url'], $count, true, $ctx );

			case 'unlink':
				return preg_replace_callback(
					'#<a\b([^>]*)>(.*?)</a\s*>#is',
					function ( $m ) use ( $key, &$count ) {
						$href = VLM_Extractor::get_attr( $m[1], 'href' );
						if ( null !== $href && self::matches( $href, $key ) ) {
							$count++;
							return $m[2];
						}
						return $m[0];
					},
					$s
				);

			case 'remove_image':
				// 1. Whole Gutenberg image block.
				$s = preg_replace_callback(
					'#<!--\s+wp:image\b.*?<!--\s+/wp:image\s+-->\s*#s',
					function ( $m ) use ( $key, &$count ) {
						if ( self::html_has_img( $m[0], $key ) ) {
							$count++;
							return '';
						}
						return $m[0];
					},
					$s
				);
				// 2. <figure> that only wraps this image.
				$s = preg_replace_callback(
					'#<figure\b[^>]*>(?:(?!</figure>).)*?</figure>\s*#is',
					function ( $m ) use ( $key, &$count ) {
						if ( preg_match_all( '#<img\b#i', $m[0] ) === 1 && self::html_has_img( $m[0], $key ) ) {
							$count++;
							return '';
						}
						return $m[0];
					},
					$s
				);
				// 3. Bare <img> (and a link that wraps only it).
				return preg_replace_callback(
					'#(<a\b[^>]*>\s*)?(<img\b[^>]*>)(\s*</a\s*>)?#i',
					function ( $m ) use ( $key, &$count ) {
						$src = VLM_Extractor::get_attr( $m[2], 'src' );
						if ( null === $src || ! self::matches( $src, $key ) ) {
							return $m[0];
						}
						$count++;
						$open  = isset( $m[1] ) ? $m[1] : '';
						$close = isset( $m[3] ) ? $m[3] : '';
						if ( '' !== $open && '' !== $close ) {
							return '';
						}
						return $open . $close;
					},
					$s
				);
		}
		return $s;
	}

	private static function html_has_img( $html, $key ) {
		if ( preg_match_all( '#<img\b[^>]*>#i', $html, $mm ) ) {
			foreach ( $mm[0] as $tag ) {
				$src = VLM_Extractor::get_attr( $tag, 'src' );
				if ( null !== $src && self::matches( $src, $key ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** Replace href/src attribute values that point to $key inside HTML tags. */
	private static function replace_in_tags( $s, $key, $new_url, &$count, $image_mode, array $ctx ) {
		return preg_replace_callback(
			'#<(a|img|source|video|audio|iframe)\b[^>]*>#i',
			function ( $m ) use ( $key, $new_url, &$count, $image_mode, $ctx ) {
				$tag     = $m[0];
				$name    = strtolower( $m[1] );
				$changed = 0;
				$tag     = preg_replace_callback(
					'/(\s(?:href|src)\s*=\s*)(["\'])(.*?)\2/is',
					function ( $a ) use ( $key, $new_url, &$changed ) {
						if ( ! self::matches( $a[3], $key ) ) {
							return $a[0];
						}
						$changed++;
						$nu = VLM_URL::with_fragment( $new_url, $a[3] );
						return $a[1] . $a[2] . esc_url( $nu ) . $a[2];
					},
					$tag
				);
				if ( $changed && 'img' === $name ) {
					// Old responsive sources point to the old file.
					$tag = preg_replace( '/\s(?:srcset|sizes)\s*=\s*(["\']).*?\1/is', '', $tag );
					if ( $image_mode && $ctx['attachment_id'] ) {
						$tag = preg_replace( '/\bwp-image-\d+\b/', 'wp-image-' . (int) $ctx['attachment_id'], $tag );
						if ( $ctx['width'] ) {
							$tag = preg_replace( '/(\swidth\s*=\s*)(["\'])\d+\2/i', '${1}${2}' . (int) $ctx['width'] . '${2}', $tag );
						}
						if ( $ctx['height'] ) {
							$tag = preg_replace( '/(\sheight\s*=\s*)(["\'])\d+\2/i', '${1}${2}' . (int) $ctx['height'] . '${2}', $tag );
						}
					}
				}
				$count += $changed;
				return $tag;
			},
			$s
		);
	}

	/** Replace URL strings inside Gutenberg block comment attributes (e.g. "url":"..."). */
	private static function replace_in_block_comments( $s, $key, $new_url, &$count ) {
		if ( strpos( $s, '<!-- wp:' ) === false ) {
			return $s;
		}
		return preg_replace_callback(
			'#<!--\s+wp:[^>]*?-->#s',
			function ( $m ) use ( $key, $new_url, &$count ) {
				return preg_replace_callback(
					'/"((?:[^"\\\\]|\\\\.)*)"/',
					function ( $q ) use ( $key, $new_url, &$count ) {
						$val = json_decode( '"' . $q[1] . '"' );
						if ( ! is_string( $val ) || strlen( $val ) < 2 || ! self::matches( $val, $key ) ) {
							return $q[0];
						}
						$count++;
						return wp_json_encode( VLM_URL::with_fragment( $new_url, $val ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
					},
					$m[0]
				);
			},
			$s
		);
	}
}
