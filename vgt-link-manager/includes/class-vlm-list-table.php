<?php
/**
 * Links list table.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class VLM_List_Table extends WP_List_Table {

	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'vlm_link',
				'plural'   => 'vlm_links',
				'ajax'     => false,
				'screen'   => 'toplevel_page_vlm-links',
			)
		);
	}

	public static function status_labels() {
		return array(
			'all'          => 'Tất cả',
			'broken'       => '4xx Hỏng',
			'redirect'     => '3xx Chuyển hướng',
			'malformed'    => 'Dị dạng',
			'server_error' => '5xx Lỗi server',
			'error'        => 'Không kiểm tra được',
			'ok'           => '200 OK',
			'pending'      => 'Chưa kiểm tra',
			'ignored'      => 'Đã bỏ qua',
		);
	}

	public function get_columns() {
		return array(
			'cb'          => '<input type="checkbox" />',
			'url'         => 'URL',
			'status'      => 'Trạng thái',
			'target'      => 'Đích / Gợi ý',
			'occurrences' => 'Vị trí',
			'actions'     => 'Xử lý',
		);
	}

	protected function get_sortable_columns() {
		return array(
			'url'         => array( 'url', false ),
			'status'      => array( 'status_code', false ),
			'occurrences' => array( 'occurrences', true ),
		);
	}

	protected function get_bulk_actions() {
		return array(
			'replace_final' => 'Thay bằng URL đích (3xx)',
			'fix_malformed' => 'Sửa link dị dạng',
			'unlink'        => 'Gỡ link, giữ chữ',
			'recheck'       => 'Kiểm tra lại',
			'ignore'        => 'Bỏ qua',
			'unignore'      => 'Bỏ "bỏ qua"',
		);
	}

	protected function get_views() {
		$counts  = VLM_DB::counts();
		$current = isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : 'all'; // phpcs:ignore
		$views   = array();
		foreach ( self::status_labels() as $k => $label ) {
			$n = isset( $counts[ $k ] ) ? $counts[ $k ] : 0;
			if ( ! $n && ! in_array( $k, array( 'all', 'broken', 'redirect' ), true ) && $k !== $current ) {
				continue;
			}
			$url         = add_query_arg( array( 'page' => 'vlm-links', 'status' => $k ), admin_url( 'admin.php' ) );
			$views[ $k ] = sprintf( '<a href="%s" class="%s">%s <span class="count">(%d)</span></a>', esc_url( $url ), $k === $current ? 'current' : '', esc_html( $label ), $n );
		}
		return $views;
	}

	protected function extra_tablenav( $which ) {
		if ( 'top' !== $which ) {
			return;
		}
		$type   = isset( $_GET['ltype'] ) ? sanitize_key( $_GET['ltype'] ) : ''; // phpcs:ignore
		$source = isset( $_GET['source'] ) ? sanitize_key( $_GET['source'] ) : ''; // phpcs:ignore
		echo '<div class="alignleft actions">';
		echo '<select name="ltype"><option value="">Link + ảnh</option>';
		printf( '<option value="link" %s>Chỉ link</option>', selected( $type, 'link', false ) );
		printf( '<option value="image" %s>Chỉ ảnh</option>', selected( $type, 'image', false ) );
		echo '</select>';
		echo '<select name="source"><option value="">Mọi nguồn</option>';
		foreach ( self::source_options() as $k => $label ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( $source, $k, false ), esc_html( $label ) );
		}
		echo '</select>';
		submit_button( 'Lọc', '', 'filter_action', false );
		echo '</div>';
	}

	public static function source_options() {
		$opts = array();
		foreach ( VLM_Settings::post_types() as $pt ) {
			$o                     = get_post_type_object( $pt );
			$opts[ 'pt_' . $pt ] = $o ? $o->labels->name : $pt;
		}
		$opts['menu']      = 'Menu';
		$opts['term']      = 'Danh mục / taxonomy';
		$opts['autolinks'] = 'Autolinks Manager';
		return $opts;
	}

	public function prepare_items() {
		global $wpdb;
		$links    = VLM_DB::links();
		$inst     = VLM_DB::instances();
		$per_page = $this->get_items_per_page( 'vlm_per_page', 30 );
		$paged    = $this->get_pagenum();

		$where  = array( 'l.occurrences > 0' );
		$status = isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : 'all'; // phpcs:ignore
		if ( 'ignored' === $status ) {
			$where[] = 'l.ignored = 1';
		} else {
			$where[] = 'l.ignored = 0';
			if ( 'all' !== $status && isset( self::status_labels()[ $status ] ) ) {
				$where[] = $wpdb->prepare( 'l.status_class = %s', $status );
			}
		}
		$type = isset( $_GET['ltype'] ) ? sanitize_key( $_GET['ltype'] ) : ''; // phpcs:ignore
		if ( 'image' === $type ) {
			$where[] = 'l.has_img = 1';
		} elseif ( 'link' === $type ) {
			$where[] = 'l.has_a = 1';
		}
		$source = isset( $_GET['source'] ) ? sanitize_key( $_GET['source'] ) : ''; // phpcs:ignore
		if ( $source ) {
			if ( 0 === strpos( $source, 'pt_' ) ) {
				$pt      = substr( $source, 3 );
				$where[] = $wpdb->prepare( "EXISTS (SELECT 1 FROM {$inst} i INNER JOIN {$wpdb->posts} p ON p.ID = i.object_id WHERE i.link_id = l.id AND i.source_type IN ('post','postmeta') AND p.post_type = %s)", $pt ); // phpcs:ignore
			} elseif ( 'menu' === $source ) {
				$where[] = "EXISTS (SELECT 1 FROM {$inst} i WHERE i.link_id = l.id AND (i.source_type = 'menu' OR i.field = '_menu_item_url'))";
			} elseif ( 'term' === $source ) {
				$where[] = "EXISTS (SELECT 1 FROM {$inst} i WHERE i.link_id = l.id AND i.source_type IN ('term','termmeta'))";
			} elseif ( 'autolinks' === $source ) {
				$where[] = "EXISTS (SELECT 1 FROM {$inst} i WHERE i.link_id = l.id AND i.source_type = 'autolinks')";
			}
		}
		$s = isset( $_REQUEST['s'] ) ? trim( wp_unslash( $_REQUEST['s'] ) ) : ''; // phpcs:ignore
		if ( '' !== $s ) {
			$like    = '%' . $wpdb->esc_like( $s ) . '%';
			$where[] = $wpdb->prepare( "(l.url LIKE %s OR l.final_url LIKE %s OR EXISTS (SELECT 1 FROM {$inst} i WHERE i.link_id = l.id AND i.anchor LIKE %s))", $like, $like, $like ); // phpcs:ignore
		}

		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( $_GET['orderby'] ) : 'occurrences'; // phpcs:ignore
		if ( ! in_array( $orderby, array( 'url', 'status_code', 'occurrences' ), true ) ) {
			$orderby = 'occurrences';
		}
		$order = ( isset( $_GET['order'] ) && 'asc' === strtolower( $_GET['order'] ) ) ? 'ASC' : 'DESC'; // phpcs:ignore

		$where_sql = implode( ' AND ', $where );
		$total     = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$links} l WHERE {$where_sql}" ); // phpcs:ignore
		$offset    = ( $paged - 1 ) * $per_page;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->items = $wpdb->get_results( "SELECT l.* FROM {$links} l WHERE {$where_sql} ORDER BY l.{$orderby} {$order}, l.id ASC LIMIT {$offset}, {$per_page}" );

		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'url' );
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $total / $per_page ),
			)
		);
	}

	public function no_items() {
		echo 'Chưa có dữ liệu. Bấm "Quét toàn bộ site" để bắt đầu.';
	}

	public function single_row( $item ) {
		printf( '<tr id="vlm-row-%d" data-link="%d" class="vlm-row vlm-status-%s">', (int) $item->id, (int) $item->id, esc_attr( $item->status_class ) );
		$this->single_row_columns( $item );
		echo '</tr>';
	}

	protected function column_cb( $item ) {
		return sprintf( '<input type="checkbox" name="link_ids[]" value="%d" />', (int) $item->id );
	}

	protected function column_url( $item ) {
		$out = sprintf( '<a class="vlm-url" href="%s" target="_blank" rel="noopener">%s</a>', esc_url( 'malformed' === $item->kind ? $item->fix_url : $item->url ), esc_html( $item->url ) );
		$b   = array();
		if ( $item->has_img ) {
			$b[] = '<span class="vlm-tag vlm-tag-img">Ảnh</span>';
		}
		if ( $item->has_a ) {
			$b[] = '<span class="vlm-tag">Link</span>';
		}
		if ( 'malformed' === $item->kind ) {
			$b[] = '<span class="vlm-tag vlm-tag-mal">' . esc_html( VLM_URL::malformed_reason( $item->url ) ) . '</span>';
		}
		if ( $item->ignored ) {
			$b[] = '<span class="vlm-tag">Đã bỏ qua</span>';
		}
		return $out . '<div class="vlm-tags">' . implode( ' ', $b ) . '</div>';
	}

	public static function status_badge( $class, $code ) {
		$labels = array(
			'ok'           => 'OK',
			'redirect'     => 'Chuyển hướng',
			'broken'       => 'Hỏng',
			'server_error' => 'Lỗi server',
			'error'        => 'Lỗi',
			'malformed'    => 'Dị dạng',
			'pending'      => 'Chưa kiểm tra',
		);
		$text = isset( $labels[ $class ] ) ? $labels[ $class ] : $class;
		if ( $code && 'malformed' !== $class ) {
			$text = $code . ' ' . $text;
		}
		return sprintf( '<span class="vlm-badge vlm-badge-%s">%s</span>', esc_attr( $class ), esc_html( $text ) );
	}

	public static function source_name( $s ) {
		$map = array(
			'http'        => 'HTTP',
			'internal'    => 'dò nội bộ',
			'rankmath'    => 'Rank Math',
			'redirection' => 'Redirection',
			'file'        => 'file trên server',
		);
		return isset( $map[ $s ] ) ? $map[ $s ] : $s;
	}

	protected function column_status( $item ) {
		$out = self::status_badge( $item->status_class, $item->status_code );
		$sub = array();
		if ( $item->check_source ) {
			$sub[] = 'qua ' . self::source_name( $item->check_source );
		}
		if ( $item->checked_at ) {
			$sub[] = mysql2date( 'd/m H:i', $item->checked_at );
		}
		if ( $sub ) {
			$out .= '<div class="vlm-sub">' . esc_html( implode( ' · ', $sub ) ) . '</div>';
		}
		if ( $item->check_note ) {
			$out .= '<div class="vlm-note">' . esc_html( $item->check_note ) . '</div>';
		}
		return $out;
	}

	protected function column_target( $item ) {
		if ( 'malformed' === $item->kind ) {
			$out = '<div class="vlm-sub">Sửa thành:</div><code class="vlm-fix">' . esc_html( $item->fix_url ) . '</code>';
			if ( $item->checked_at ) {
				$code  = $item->final_code ? $item->final_code : $item->status_code;
				$out  .= ' ' . self::status_badge( VLM_Checker::status_class( $code ), $code );
				if ( $item->final_url && $item->status_code >= 300 && $item->status_code < 400 ) {
					$out .= '<div class="vlm-note">URL đúng vẫn chuyển hướng tới ' . esc_html( $item->final_url ) . '</div>';
				}
			}
			return $out;
		}
		if ( 'redirect' === $item->status_class && $item->final_url ) {
			$chain = json_decode( (string) $item->chain, true );
			$title = '';
			if ( is_array( $chain ) ) {
				$title = implode( "\n→ ", array_map( function ( $h ) {
					return $h['code'] . ' ' . $h['url'];
				}, $chain ) );
			}
			$out = sprintf( '<a href="%s" target="_blank" rel="noopener" title="%s">%s</a> ', esc_url( $item->final_url ), esc_attr( $title ), esc_html( $item->final_url ) );
			$out .= self::status_badge( VLM_Checker::status_class( $item->final_code ), $item->final_code );
			if ( is_array( $chain ) && count( $chain ) > 2 ) {
				$out .= '<div class="vlm-note">Chuỗi ' . ( count( $chain ) - 1 ) . ' lần chuyển hướng</div>';
			}
			return $out;
		}
		return '<span class="vlm-sub">—</span>';
	}

	protected function column_occurrences( $item ) {
		return sprintf( '<button type="button" class="button-link vlm-toggle" data-link="%d">%d vị trí ▾</button>', (int) $item->id, (int) $item->occurrences );
	}

	protected function column_actions( $item ) {
		return self::action_buttons( $item, 0 );
	}

	/** Buttons for a link (instance_id = 0) or a single instance. */
	public static function action_buttons( $item, $instance_id = 0, $tag = '' ) {
		$b    = array();
		$id   = (int) $item->id;
		$btn  = function ( $op, $label, $primary = false, $extra = '' ) use ( $id, $instance_id ) {
			return sprintf( '<button type="button" class="button %s vlm-act" data-op="%s" data-link="%d" data-instance="%d" %s>%s</button>', $primary ? 'button-primary' : '', esc_attr( $op ), $id, (int) $instance_id, $extra, esc_html( $label ) );
		};
		$has_a   = $instance_id ? ( 'img' !== $tag ) : (bool) $item->has_a;
		$has_img = $instance_id ? ( 'img' === $tag ) : (bool) $item->has_img;
		$class   = $item->status_class;

		if ( 'malformed' === $class ) {
			$b[] = $btn( 'fix_malformed', 'Sửa link', true );
		}
		if ( 'redirect' === $class && $item->final_url ) {
			$ok  = $item->final_code >= 200 && $item->final_code < 300;
			$b[] = $btn( 'replace_final', $ok ? 'Thay bằng URL đích' : 'Thay bằng URL đích (đích lỗi!)', $ok, 'data-final="' . esc_attr( $item->final_url ) . '"' );
		}
		$b[] = $btn( 'replace', 'Thay URL…', 'broken' === $class && $has_a && ! $has_img );
		if ( in_array( $class, array( 'broken', 'server_error', 'error', 'malformed' ), true ) ) {
			if ( $has_a ) {
				$b[] = $btn( 'unlink', 'Gỡ link, giữ chữ' );
			}
			if ( $has_img ) {
				$b[] = $btn( 'replace_image', 'Chọn ảnh khác', 'broken' === $class );
				$b[] = $btn( 'remove_image', 'Gỡ ảnh' );
			}
		}
		if ( ! $instance_id ) {
			$b[] = $btn( 'recheck', 'Kiểm tra lại' );
			$b[] = $item->ignored ? $btn( 'unignore', 'Bỏ "bỏ qua"' ) : $btn( 'ignore', 'Bỏ qua' );
		}
		return '<div class="vlm-actions">' . implode( '', $b ) . '</div>';
	}

	/** The page address of a source (post / tour / term), shown under its title. */
	public static function source_url_html( array $d ) {
		if ( ! empty( $d['view'] ) ) {
			return '<div class="vlm-src-url"><a href="' . esc_url( $d['view'] ) . '" target="_blank" rel="noopener">' . esc_html( rawurldecode( $d['view'] ) ) . '</a></div>';
		}
		if ( ! empty( $d['status_note'] ) ) {
			return '<div class="vlm-sub">' . esc_html( $d['status_note'] ) . '</div>';
		}
		return '';
	}

	/** Plain text of an HTML fragment, whitespace collapsed. */
	private static function plain( $html ) {
		$t = wp_strip_all_tags( str_replace( array( '\\n', '\\r', '\\t' ), ' ', (string) $html ) );
		$t = html_entity_decode( $t, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( preg_replace( '/\s+/u', ' ', $t ) );
	}

	/**
	 * Where a link sits in its source: nearest heading above it and the words around it.
	 *
	 * @return array{heading:string,before:string,after:string}
	 */
	public static function context( $in, array &$raw_cache, $nth = 0 ) {
		$out = array( 'heading' => '', 'before' => '', 'after' => '' );
		if ( ! in_array( $in->source_type, array( 'post', 'postmeta', 'term', 'termmeta' ), true ) || '' === (string) $in->raw_url ) {
			return $out;
		}
		$ck = $in->source_type . '|' . $in->source_id . '|' . $in->field;
		if ( ! isset( $raw_cache[ $ck ] ) ) {
			$raw_cache[ $ck ] = (string) VLM_Sources::read( $in->source_type, $in->source_id, $in->field );
		}
		$raw = $raw_cache[ $ck ];
		$pos = -1;
		for ( $i = 0; $i <= $nth; $i++ ) {
			$p = strpos( $raw, $in->raw_url, $pos + 1 );
			if ( false === $p ) {
				break;
			}
			$pos = $p;
		}
		if ( $pos < 0 ) {
			return $out;
		}
		$tag_start = strrpos( substr( $raw, 0, $pos ), '<' . ( 'img' === $in->tag ? 'img' : 'a' ) );
		$cut       = false === $tag_start ? $pos : $tag_start;
		$head      = substr( $raw, 0, $cut );
		if ( preg_match_all( '#<h[1-6][^>]*>(.*?)</h[1-6]>#is', $head, $m ) ) {
			$out['heading'] = wp_html_excerpt( self::plain( end( $m[1] ) ), 120, '…' );
		}
		$before        = self::plain( substr( $head, -800 ) );
		$out['before'] = '' === $before ? '' : self::edge_words( $before, 10, true );
		$end           = 'img' === $in->tag ? strpos( $raw, '>', $pos ) : stripos( $raw, '</a>', $pos );
		if ( false !== $end ) {
			$after        = self::plain( substr( $raw, $end + ( 'img' === $in->tag ? 1 : 4 ), 800 ) );
			$out['after'] = '' === $after ? '' : self::edge_words( $after, 10, false );
		}
		return $out;
	}

	private static function edge_words( $text, $n, $last ) {
		$w = preg_split( '/\s+/u', $text );
		return implode( ' ', $last ? array_slice( $w, -$n ) : array_slice( $w, 0, $n ) );
	}

	/** Chrome/Edge/Safari "text fragment": opens the page scrolled to and highlighting the anchor text. */
	public static function text_fragment( $anchor, $before = '' ) {
		$enc    = function ( $s ) {
			return str_replace( array( '-', ',', '&' ), array( '%2D', '%2C', '%26' ), rawurlencode( $s ) );
		};
		$prefix = $before ? self::edge_words( $before, 3, true ) : '';
		return '#:~:text=' . ( $prefix ? $enc( $prefix ) . '-,' : '' ) . $enc( trim( $anchor ) );
	}

	/** HTML for the list of places where a link appears. */
	public static function instances_html( $link ) {
		$rows = VLM_DB::get_instances( $link->id );
		if ( ! $rows ) {
			return '<p>Không còn vị trí nào.</p>';
		}
		$h  = '<table class="widefat striped vlm-inst"><thead><tr><th>Nguồn</th><th>Vị trí</th><th>Anchor / alt</th><th>URL gốc trong dữ liệu</th><th>Xử lý riêng nguồn này</th></tr></thead><tbody>';
		$raw_cache = array();
		$seen      = array();
		foreach ( $rows as $in ) {
			$key          = $in->source_type . '|' . $in->source_id . '|' . $in->field . '|' . $in->raw_url;
			$nth          = isset( $seen[ $key ] ) ? $seen[ $key ] + 1 : 0;
			$seen[ $key ] = $nth;
			$d     = VLM_Sources::describe( $in );
			$links = array();
			if ( $d['edit'] ) {
				$links[] = '<a href="' . esc_url( $d['edit'] ) . '" target="_blank">Sửa</a>';
			}
			if ( $d['builder'] ) {
				$links[] = '<a href="' . esc_url( $d['builder'] ) . '" target="_blank">Bricks</a>';
			}
			if ( $d['view'] ) {
				$links[] = '<a href="' . esc_url( $d['view'] ) . '" target="_blank">Xem</a>';
			}
			$h .= '<tr>';
			$h .= '<td><span class="vlm-sub">' . esc_html( $d['type_label'] ) . '</span><br><strong>' . esc_html( $d['label'] ) . '</strong>' . self::source_url_html( $d ) . '<div class="vlm-sub">' . implode( ' | ', $links ) . '</div></td>';
			$h .= '<td>' . esc_html( $d['field_label'] ) . ( 'img' === $in->tag ? ' <span class="vlm-tag vlm-tag-img">Ảnh</span>' : '' )
				. ( ! empty( $in->hidden ) ? '<div><span class="vlm-tag vlm-tag-mal" title="Bài này dựng bằng Bricks nên nội dung WordPress cũ không được hiển thị. Link ở đây khách không thấy.">Không hiển thị ngoài trang (bài dùng Bricks)</span></div>' : '' ) . '</td>';
			$ctx = self::context( $in, $raw_cache, $nth );
			$h  .= '<td><strong>' . esc_html( $in->anchor ) . '</strong>';
			if ( $ctx['heading'] ) {
				$h .= '<div class="vlm-sub">Dưới mục: <em>' . esc_html( $ctx['heading'] ) . '</em></div>';
			}
			if ( $ctx['before'] || $ctx['after'] ) {
				$h .= '<div class="vlm-ctx">…' . esc_html( $ctx['before'] ) . ' <mark>' . esc_html( $in->anchor ) . '</mark> ' . esc_html( $ctx['after'] ) . '…</div>';
			}
			if ( $d['view'] && empty( $in->hidden ) && 'a' === $in->tag && '' !== trim( $in->anchor ) ) {
				$h .= '<div class="vlm-sub"><a href="' . esc_url( $d['view'] . self::text_fragment( $in->anchor, $ctx['before'] ) ) . '" target="_blank">Xem đúng chỗ trên trang ↗</a></div>';
			}
			$h .= '</td>';
			$h .= '<td><code>' . esc_html( $in->raw_url ) . '</code></td>';
			$h .= '<td>' . self::action_buttons( $link, (int) $in->id, $in->tag ) . '</td>';
			$h .= '</tr>';
		}
		return $h . '</tbody></table>';
	}
}
