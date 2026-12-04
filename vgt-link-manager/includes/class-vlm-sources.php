<?php
/**
 * Places where links live: enumeration (for scanning), raw read/write (for fixing) and labels.
 *
 * Source types:
 *  - post      : posts.post_content            (source_id = post ID)
 *  - postmeta  : postmeta.meta_value           (source_id = meta_id, object_id = post ID) — Bricks, Meta Box, menu custom URL…
 *  - menu      : nav menu item linked to a post/term (source_id = menu item ID)
 *  - term      : term_taxonomy.description     (source_id = term_taxonomy_id, object_id = term_id)
 *  - termmeta  : termmeta.meta_value           (source_id = meta_id, object_id = term_id)
 *  - autolinks : Autolinks Manager rule URL    (source_id = rule id)
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VLM_Sources {

	const STAGES = array( 'posts', 'postmeta', 'menus', 'terms', 'termmeta', 'autolinks' );

	/* ------------------------------------------------------------------ *
	 * Enumeration
	 * ------------------------------------------------------------------ */

	public static function stage_enabled( $stage ) {
		switch ( $stage ) {
			case 'postmeta':
				return VLM_Settings::get( 'scan_meta' ) || VLM_Settings::get( 'scan_menus' );
			case 'menus':
				return (bool) VLM_Settings::get( 'scan_menus' );
			case 'terms':
				return (bool) VLM_Settings::get( 'scan_terms' );
			case 'termmeta':
				return VLM_Settings::get( 'scan_terms' ) && VLM_Settings::get( 'scan_meta' );
			case 'autolinks':
				return VLM_Settings::get( 'scan_autolinks' ) && self::autolinks_table();
		}
		return true;
	}

	/**
	 * Fetch one batch of sources for a stage.
	 *
	 * @return array{items: array[], cursor: int, done: bool}
	 */
	public static function fetch( $stage, $cursor, $limit ) {
		global $wpdb;
		$cursor = (int) $cursor;
		$limit  = (int) $limit;
		$items  = array();

		switch ( $stage ) {
			case 'posts':
				$types    = self::in_list( VLM_Settings::post_types() );
				$statuses = self::in_list( VLM_Settings::get( 'post_statuses' ) );
				$rows     = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_content FROM {$wpdb->posts} WHERE ID > %d AND post_type IN ({$types}) AND post_status IN ({$statuses}) ORDER BY ID ASC LIMIT %d", $cursor, $limit ) ); // phpcs:ignore
				foreach ( $rows as $r ) {
					$cursor  = (int) $r->ID;
					$items[] = array( 'post', (int) $r->ID, (int) $r->ID, 'post_content', $r->post_content );
				}
				return array( 'items' => $items, 'cursor' => $cursor, 'done' => count( $rows ) < $limit );

			case 'postmeta':
				$types = array();
				if ( VLM_Settings::get( 'scan_meta' ) ) {
					$types = VLM_Settings::post_types();
				}
				if ( VLM_Settings::get( 'scan_menus' ) ) {
					$types[] = 'nav_menu_item';
				}
				$types    = self::in_list( $types );
				$statuses = self::in_list( array_unique( array_merge( (array) VLM_Settings::get( 'post_statuses' ), array( 'publish' ) ) ) );
				$like     = self::like_clause( 'm.meta_value' );
				$rows     = $wpdb->get_results( $wpdb->prepare( "SELECT m.meta_id, m.post_id, m.meta_key, m.meta_value, p.post_type FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_id > %d AND p.post_type IN ({$types}) AND p.post_status IN ({$statuses}) AND ({$like}) ORDER BY m.meta_id ASC LIMIT %d", $cursor, $limit ) ); // phpcs:ignore
				foreach ( $rows as $r ) {
					$cursor = (int) $r->meta_id;
					if ( 'nav_menu_item' === $r->post_type && '_menu_item_url' !== $r->meta_key ) {
						continue;
					}
					if ( 'nav_menu_item' !== $r->post_type && VLM_Settings::is_meta_key_excluded( $r->meta_key ) ) {
						continue;
					}
					$items[] = array( 'postmeta', (int) $r->meta_id, (int) $r->post_id, $r->meta_key, $r->meta_value );
				}
				return array( 'items' => $items, 'cursor' => $cursor, 'done' => count( $rows ) < $limit );

			case 'menus':
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} t ON t.post_id = p.ID AND t.meta_key = '_menu_item_type' WHERE p.post_type = 'nav_menu_item' AND p.post_status = 'publish' AND t.meta_value <> 'custom' AND p.ID > %d ORDER BY p.ID ASC LIMIT %d", $cursor, $limit ) ); // phpcs:ignore
				foreach ( $rows as $r ) {
					$cursor = (int) $r->ID;
					$raw    = self::read( 'menu', (int) $r->ID, 'object' );
					if ( null !== $raw ) {
						$items[] = array( 'menu', (int) $r->ID, (int) $r->ID, 'object', $raw );
					}
				}
				return array( 'items' => $items, 'cursor' => $cursor, 'done' => count( $rows ) < $limit );

			case 'terms':
				$tax  = self::in_list( self::taxonomies() );
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT term_taxonomy_id, term_id, description FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id > %d AND taxonomy IN ({$tax}) AND description <> '' ORDER BY term_taxonomy_id ASC LIMIT %d", $cursor, $limit ) ); // phpcs:ignore
				foreach ( $rows as $r ) {
					$cursor  = (int) $r->term_taxonomy_id;
					$items[] = array( 'term', (int) $r->term_taxonomy_id, (int) $r->term_id, 'description', $r->description );
				}
				return array( 'items' => $items, 'cursor' => $cursor, 'done' => count( $rows ) < $limit );

			case 'termmeta':
				$tax  = self::in_list( self::taxonomies() );
				$like = self::like_clause( 'm.meta_value' );
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT m.meta_id, m.term_id, m.meta_key, m.meta_value FROM {$wpdb->termmeta} m INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = m.term_id WHERE m.meta_id > %d AND tt.taxonomy IN ({$tax}) AND ({$like}) GROUP BY m.meta_id ORDER BY m.meta_id ASC LIMIT %d", $cursor, $limit ) ); // phpcs:ignore
				foreach ( $rows as $r ) {
					$cursor = (int) $r->meta_id;
					if ( VLM_Settings::is_meta_key_excluded( $r->meta_key ) ) {
						continue;
					}
					$items[] = array( 'termmeta', (int) $r->meta_id, (int) $r->term_id, $r->meta_key, $r->meta_value );
				}
				return array( 'items' => $items, 'cursor' => $cursor, 'done' => count( $rows ) < $limit );

			case 'autolinks':
				$al = self::autolinks_table();
				if ( ! $al ) {
					return array( 'items' => array(), 'cursor' => $cursor, 'done' => true );
				}
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT `{$al['pk']}` AS id, `{$al['url']}` AS url FROM `{$al['table']}` WHERE `{$al['pk']}` > %d ORDER BY `{$al['pk']}` ASC LIMIT %d", $cursor, $limit ) ); // phpcs:ignore
				foreach ( $rows as $r ) {
					$cursor  = (int) $r->id;
					$items[] = array( 'autolinks', (int) $r->id, (int) $r->id, 'url', (string) $r->url );
				}
				return array( 'items' => $items, 'cursor' => $cursor, 'done' => count( $rows ) < $limit );
		}

		return array( 'items' => array(), 'cursor' => $cursor, 'done' => true );
	}

	private static function in_list( $values ) {
		global $wpdb;
		$values = array_values( array_filter( (array) $values ) );
		if ( ! $values ) {
			return "''";
		}
		return implode( ',', array_map( function ( $v ) use ( $wpdb ) {
			return $wpdb->prepare( '%s', $v );
		}, $values ) );
	}

	/** SQL condition that pre-filters meta values that may contain an internal link. */
	private static function like_clause( $col ) {
		global $wpdb;
		$parts = array();
		$bare  = array();
		foreach ( VLM_URL::hosts() as $h ) {
			$bare[] = preg_replace( '/^www\./', '', $h );
		}
		foreach ( array_unique( $bare ) as $b ) {
			$parts[] = $wpdb->prepare( "{$col} LIKE %s", '%' . $wpdb->esc_like( $b ) . '%' ); // phpcs:ignore
		}
		$parts[] = $wpdb->prepare( "{$col} LIKE %s", '%' . $wpdb->esc_like( '="/' ) . '%' ); // phpcs:ignore
		$parts[] = $wpdb->prepare( "{$col} LIKE %s", '%' . $wpdb->esc_like( ':"/' ) . '%' ); // phpcs:ignore
		$parts[] = $wpdb->prepare( "{$col} LIKE %s", $wpdb->esc_like( '/' ) . '%' ); // phpcs:ignore
		return implode( ' OR ', $parts );
	}

	public static function taxonomies() {
		$tax = get_taxonomies( array( 'public' => true ), 'names' );
		unset( $tax['post_format'] );
		return array_values( $tax );
	}

	/**
	 * Detect the Autolinks Manager (DAEXT) rules table.
	 *
	 * @return array|false {table, pk, url, label}
	 */
	public static function autolinks_table() {
		global $wpdb;
		static $info = null;
		if ( null !== $info ) {
			return $info;
		}
		$info  = false;
		$table = $wpdb->prefix . 'daextam_autolink';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
			return $info;
		}
		$cols = $wpdb->get_results( "SHOW COLUMNS FROM `{$table}`" ); // phpcs:ignore
		$names = array();
		$pk    = '';
		foreach ( $cols as $c ) {
			$names[] = $c->Field;
			if ( 'PRI' === $c->Key && ! $pk ) {
				$pk = $c->Field;
			}
		}
		if ( ! in_array( 'url', $names, true ) || ! $pk ) {
			return $info;
		}
		$label = '';
		foreach ( array( 'keyword', 'name', 'title' ) as $l ) {
			if ( in_array( $l, $names, true ) ) {
				$label = $l;
				break;
			}
		}
		$info = array( 'table' => $table, 'pk' => $pk, 'url' => 'url', 'label' => $label );
		return $info;
	}

	/* ------------------------------------------------------------------ *
	 * Raw read / write
	 * ------------------------------------------------------------------ */

	/** Read the raw stored string of a source field. Null when missing. */
	public static function read( $type, $source_id, $field ) {
		global $wpdb;
		$source_id = (int) $source_id;
		switch ( $type ) {
			case 'post':
				if ( 'post_content' !== $field ) {
					return null;
				}
				return $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $source_id ) );
			case 'postmeta':
				return $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_id = %d", $source_id ) );
			case 'term':
				return $wpdb->get_var( $wpdb->prepare( "SELECT description FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id = %d", $source_id ) );
			case 'termmeta':
				return $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->termmeta} WHERE meta_id = %d", $source_id ) );
			case 'autolinks':
				$al = self::autolinks_table();
				if ( ! $al ) {
					return null;
				}
				return $wpdb->get_var( $wpdb->prepare( "SELECT `{$al['url']}` FROM `{$al['table']}` WHERE `{$al['pk']}` = %d", $source_id ) ); // phpcs:ignore
			case 'menu':
				$post = get_post( $source_id );
				if ( ! $post || 'nav_menu_item' !== $post->post_type ) {
					return null;
				}
				$item_type = get_post_meta( $source_id, '_menu_item_type', true );
				$computed  = '';
				if ( 'custom' !== $item_type ) {
					$item = wp_setup_nav_menu_item( $post );
					if ( ! empty( $item->_invalid ) ) {
						return null;
					}
					$computed = (string) $item->url;
				}
				return wp_json_encode(
					array(
						'type'      => $item_type,
						'object'    => get_post_meta( $source_id, '_menu_item_object', true ),
						'object_id' => get_post_meta( $source_id, '_menu_item_object_id', true ),
						'url'       => get_post_meta( $source_id, '_menu_item_url', true ),
						'computed'  => $computed,
					)
				);
		}
		return null;
	}

	/** Write a raw string back, then purge the page cache of what changed. */
	public static function write( $type, $source_id, $field, $raw ) {
		global $wpdb;
		$ok = self::write_raw( $type, $source_id, $field, $raw );
		if ( $ok ) {
			$post_id = 0;
			if ( 'postmeta' === $type ) {
				$post_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_id = %d", (int) $source_id ) );
			}
			VLM_Cache::after_write( $type, (int) $source_id, $post_id );
		}
		return $ok;
	}

	private static function write_raw( $type, $source_id, $field, $raw ) {
		global $wpdb;
		$source_id = (int) $source_id;
		switch ( $type ) {
			case 'post':
				$ok = false !== $wpdb->update( $wpdb->posts, array( 'post_content' => $raw ), array( 'ID' => $source_id ) );
				clean_post_cache( $source_id );
				return $ok;
			case 'postmeta':
				$post_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_id = %d", $source_id ) );
				$ok      = false !== $wpdb->update( $wpdb->postmeta, array( 'meta_value' => $raw ), array( 'meta_id' => $source_id ) );
				wp_cache_delete( $post_id, 'post_meta' );
				clean_post_cache( $post_id );
				return $ok;
			case 'term':
				$row = $wpdb->get_row( $wpdb->prepare( "SELECT term_id, taxonomy FROM {$wpdb->term_taxonomy} WHERE term_taxonomy_id = %d", $source_id ) );
				$ok  = false !== $wpdb->update( $wpdb->term_taxonomy, array( 'description' => $raw ), array( 'term_taxonomy_id' => $source_id ) );
				if ( $row ) {
					clean_term_cache( (int) $row->term_id, $row->taxonomy );
				}
				return $ok;
			case 'termmeta':
				$term_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT term_id FROM {$wpdb->termmeta} WHERE meta_id = %d", $source_id ) );
				$ok      = false !== $wpdb->update( $wpdb->termmeta, array( 'meta_value' => $raw ), array( 'meta_id' => $source_id ) );
				wp_cache_delete( $term_id, 'term_meta' );
				return $ok;
			case 'autolinks':
				$al = self::autolinks_table();
				if ( ! $al ) {
					return false;
				}
				return false !== $wpdb->update( $al['table'], array( $al['url'] => $raw ), array( $al['pk'] => $source_id ) );
			case 'menu':
				$d = json_decode( $raw, true );
				if ( ! is_array( $d ) ) {
					return false;
				}
				update_post_meta( $source_id, '_menu_item_type', $d['type'] );
				update_post_meta( $source_id, '_menu_item_object', $d['object'] );
				update_post_meta( $source_id, '_menu_item_object_id', $d['object_id'] );
				update_post_meta( $source_id, '_menu_item_url', wp_slash( $d['url'] ) );
				clean_post_cache( $source_id );
				return true;
		}
		return false;
	}

	/** Raw string → workable value (string or array). */
	public static function decode( $type, $raw ) {
		switch ( $type ) {
			case 'postmeta':
			case 'termmeta':
				return maybe_unserialize( $raw );
			case 'menu':
				$d = json_decode( (string) $raw, true );
				if ( ! is_array( $d ) ) {
					return '';
				}
				return 'custom' === $d['type'] ? (string) $d['url'] : (string) $d['computed'];
			case 'autolinks':
				$raw = trim( (string) $raw );
				if ( '' !== $raw && ! preg_match( '#^([a-z]+:)?//#i', $raw ) && '/' !== $raw[0] ) {
					return '/' . $raw;
				}
				return $raw;
		}
		return (string) $raw;
	}

	/** Workable value → raw string, given the original raw string. */
	public static function encode( $type, $value, $orig_raw ) {
		switch ( $type ) {
			case 'postmeta':
			case 'termmeta':
				return maybe_serialize( $value );
			case 'menu':
				$d = json_decode( (string) $orig_raw, true );
				if ( ! is_array( $d ) ) {
					$d = array();
				}
				$d['type']      = 'custom';
				$d['object']    = 'custom';
				$d['url']       = (string) $value;
				$d['computed']  = '';
				return wp_json_encode( $d );
			case 'autolinks':
				$orig = trim( (string) $orig_raw );
				$v    = (string) $value;
				if ( '' !== $orig && ! preg_match( '#^([a-z]+:)?//#i', $orig ) && '/' !== $orig[0] ) {
					return ltrim( $v, '/' );
				}
				return $v;
		}
		return (string) $value;
	}

	/**
	 * True when the WordPress content of a post is not shown on the site: the post is built
	 * with Bricks, and Bricks renders its own data instead of post_content.
	 */
	public static function is_hidden_content( $type, $field, $post_id ) {
		$hidden = false;
		if ( 'post' === $type && 'post_content' === $field && $post_id ) {
			$data   = get_post_meta( $post_id, '_bricks_page_content_2', true );
			$hidden = 'bricks' === get_post_meta( $post_id, '_bricks_editor_mode', true ) && ! empty( $data );
		}
		return (bool) apply_filters( 'vlm_is_hidden_content', $hidden, $type, $field, $post_id );
	}

	/** True when a value cannot be safely rewritten (serialized PHP objects of unknown classes). */
	public static function is_unsafe_raw( $type, $raw ) {
		if ( ! in_array( $type, array( 'postmeta', 'termmeta' ), true ) ) {
			return false;
		}
		return (bool) preg_match( '/(^|[;{}])[OC]:\d+:"(?!stdClass")/', (string) $raw );
	}

	/** For menu objects the workable value must be reconverted on undo — menus use field "object" or meta "_menu_item_url". */
	public static function field_label( $type, $field ) {
		$map = array(
			'post_content'            => 'Nội dung',
			'description'             => 'Mô tả',
			'object'                  => 'Mục menu',
			'url'                     => 'URL rule',
			'_bricks_page_content_2'  => 'Bricks · nội dung',
			'_bricks_page_header_2'   => 'Bricks · header',
			'_bricks_page_footer_2'   => 'Bricks · footer',
			'_menu_item_url'          => 'Mục menu (link tuỳ chỉnh)',
		);
		if ( isset( $map[ $field ] ) ) {
			return $map[ $field ];
		}
		return ( 'postmeta' === $type || 'termmeta' === $type ) ? 'Trường: ' . $field : $field;
	}

	/**
	 * Human label + links for an instance-like object (needs source_type, source_id, object_id, field).
	 *
	 * @return array{label:string, type_label:string, field_label:string, edit:string, view:string, builder:string}
	 */
	public static function describe( $inst ) {
		$out = array(
			'label'       => '',
			'type_label'  => '',
			'field_label' => self::field_label( $inst->source_type, $inst->field ),
			'edit'        => '',
			'view'        => '',
			'builder'     => '',
			'status_note' => '',
		);
		$oid = (int) $inst->object_id;

		switch ( $inst->source_type ) {
			case 'post':
			case 'postmeta':
			case 'menu':
				$post = get_post( $oid );
				if ( ! $post ) {
					$out['label'] = '#' . $oid . ' (đã xoá)';
					break;
				}
				if ( 'nav_menu_item' === $post->post_type ) {
					$menus             = wp_get_object_terms( $oid, 'nav_menu' );
					$menu              = ( $menus && ! is_wp_error( $menus ) ) ? $menus[0] : null;
					$item              = wp_setup_nav_menu_item( $post );
					$out['type_label'] = 'Menu';
					$out['label']      = ( $menu ? $menu->name : 'Menu' ) . ' → ' . ( $item->title ? $item->title : '#' . $oid );
					$out['edit']       = $menu ? admin_url( 'nav-menus.php?action=edit&menu=' . $menu->term_id ) : admin_url( 'nav-menus.php' );
					break;
				}
				$pto               = get_post_type_object( $post->post_type );
				$out['type_label'] = $pto ? $pto->labels->singular_name : $post->post_type;
				$out['label']      = $post->post_title ? $post->post_title : '(không tiêu đề) #' . $oid;
				$out['edit']       = (string) get_edit_post_link( $oid, 'raw' );
				if ( 'publish' === $post->post_status && is_post_type_viewable( $post->post_type ) ) {
					$out['view'] = (string) get_permalink( $oid );
				} elseif ( 'bricks_template' === $post->post_type ) {
					$out['status_note'] = '(Bricks template — dùng chung cho nhiều trang)';
				} elseif ( 'publish' !== $post->post_status ) {
					$status             = get_post_status_object( $post->post_status );
					$out['status_note'] = '(chưa có đường dẫn công khai — trạng thái: ' . ( $status ? $status->label : $post->post_status ) . ')';
				}
				if ( 0 === strpos( $inst->field, '_bricks_' ) || get_post_meta( $oid, '_bricks_editor_mode', true ) === 'bricks' ) {
					$link = 'bricks_template' === $post->post_type ? get_permalink( $oid ) : $out['view'];
					if ( $link ) {
						$out['builder'] = add_query_arg( 'bricks', 'run', $link );
					}
				}
				break;

			case 'term':
			case 'termmeta':
				$term = get_term( $oid );
				if ( ! $term || is_wp_error( $term ) ) {
					$out['label'] = 'Term #' . $oid . ' (đã xoá)';
					break;
				}
				$tax               = get_taxonomy( $term->taxonomy );
				$out['type_label'] = $tax ? $tax->labels->singular_name : $term->taxonomy;
				$out['label']      = $term->name;
				$out['edit']       = (string) get_edit_term_link( $term->term_id, $term->taxonomy );
				$link              = get_term_link( $term );
				$out['view']       = is_wp_error( $link ) ? '' : $link;
				break;

			case 'autolinks':
				global $wpdb;
				$al                = self::autolinks_table();
				$name              = '';
				if ( $al && $al['label'] ) {
					$name = (string) $wpdb->get_var( $wpdb->prepare( "SELECT `{$al['label']}` FROM `{$al['table']}` WHERE `{$al['pk']}` = %d", $oid ) ); // phpcs:ignore
				}
				$out['type_label'] = 'Autolinks Manager';
				$out['label']      = 'Rule #' . $oid . ( $name ? ' — ' . $name : '' );
				$out['edit']       = admin_url( 'admin.php?page=daextam-autolinks' );
				break;
		}
		return $out;
	}
}
