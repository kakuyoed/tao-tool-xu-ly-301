<?php
/**
 * Plugin settings.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VLM_Settings {

	const OPTION = 'vlm_settings';

	public static function defaults() {
		return array(
			'post_types'        => array(), // empty = all public types + bricks_template + wp_block.
			'post_statuses'     => array( 'publish', 'private' ),
			'scan_menus'        => 1,
			'scan_terms'        => 1,
			'scan_meta'         => 1,
			'scan_autolinks'    => 1,
			'scan_images'       => 1,
			'include_hidden'    => 0,
			'auto_purge'        => 1,
			'check_mode'        => 'hybrid', // hybrid | internal.
			'timeout'           => 10,
			'loopback_ip'       => '',
			'extra_hosts'       => '',
			'exclude_meta_keys' => "_wp_attached_file\n_wp_attachment_metadata\n_wp_old_slug\n_wp_old_date\n_wp_desired_post_slug\n_edit_lock\n_edit_last\n_wp_page_template\n_thumbnail_id\n_oembed_*\n_menu_item_type\n_menu_item_object\n_menu_item_object_id\n_menu_item_target\n_menu_item_classes\n_menu_item_xfn\n_menu_item_menu_item_parent\nrank_math_*\n_daextam_*\nsaswp_*\n_jetpack*\njetpack_*\n_publicize*\npost_views_count\n_bricks_editor_mode\n_bricks_page_settings\n_bricks_template_settings\n_bricks_template_type\n_wp_trash_*",
			'cron_enabled'      => 1,
			'notify_enabled'    => 1,
			'notify_email'      => '',
			'batch_size'        => 15,
		);
	}

	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
	}

	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	public static function save( array $input ) {
		$d   = self::defaults();
		$out = array();

		$out['post_types']     = isset( $input['post_types'] ) ? array_values( array_map( 'sanitize_key', (array) $input['post_types'] ) ) : array();
		$out['post_statuses']  = isset( $input['post_statuses'] ) ? array_values( array_intersect( (array) $input['post_statuses'], array( 'publish', 'private', 'future', 'draft', 'pending' ) ) ) : $d['post_statuses'];
		if ( ! $out['post_statuses'] ) {
			$out['post_statuses'] = array( 'publish' );
		}
		foreach ( array( 'scan_menus', 'scan_terms', 'scan_meta', 'scan_autolinks', 'scan_images', 'include_hidden', 'auto_purge', 'cron_enabled', 'notify_enabled' ) as $k ) {
			$out[ $k ] = empty( $input[ $k ] ) ? 0 : 1;
		}
		$out['check_mode']        = ( isset( $input['check_mode'] ) && 'internal' === $input['check_mode'] ) ? 'internal' : 'hybrid';
		$out['timeout']           = isset( $input['timeout'] ) ? max( 3, min( 60, (int) $input['timeout'] ) ) : $d['timeout'];
		$out['batch_size']        = isset( $input['batch_size'] ) ? max( 1, min( 100, (int) $input['batch_size'] ) ) : $d['batch_size'];
		$ip                       = isset( $input['loopback_ip'] ) ? trim( $input['loopback_ip'] ) : '';
		$out['loopback_ip']       = ( $ip && filter_var( $ip, FILTER_VALIDATE_IP ) ) ? $ip : '';
		$out['extra_hosts']       = isset( $input['extra_hosts'] ) ? sanitize_textarea_field( $input['extra_hosts'] ) : '';
		$out['exclude_meta_keys'] = isset( $input['exclude_meta_keys'] ) ? sanitize_textarea_field( $input['exclude_meta_keys'] ) : $d['exclude_meta_keys'];
		$email                    = isset( $input['notify_email'] ) ? sanitize_email( $input['notify_email'] ) : '';
		$out['notify_email']      = is_email( $email ) ? $email : '';

		update_option( self::OPTION, $out );
		VLM_Cron::reschedule();
		return $out;
	}

	/** Post types that will be scanned. */
	public static function post_types() {
		$chosen = self::get( 'post_types' );
		if ( ! empty( $chosen ) ) {
			return $chosen;
		}
		return self::default_post_types();
	}

	public static function default_post_types() {
		$types = get_post_types( array( 'public' => true ), 'names' );
		unset( $types['attachment'] );
		foreach ( array( 'bricks_template', 'wp_block' ) as $extra ) {
			if ( post_type_exists( $extra ) ) {
				$types[ $extra ] = $extra;
			}
		}
		return array_values( $types );
	}

	/** List of excluded meta key patterns (supports trailing * wildcard). */
	public static function excluded_meta_patterns() {
		$lines = preg_split( '/[\r\n,]+/', (string) self::get( 'exclude_meta_keys' ) );
		return array_values( array_filter( array_map( 'trim', $lines ) ) );
	}

	public static function is_meta_key_excluded( $key ) {
		foreach ( self::excluded_meta_patterns() as $p ) {
			if ( substr( $p, -1 ) === '*' ) {
				if ( strpos( $key, substr( $p, 0, -1 ) ) === 0 ) {
					return true;
				}
			} elseif ( $key === $p ) {
				return true;
			}
		}
		return false;
	}

	public static function notify_email() {
		$e = self::get( 'notify_email' );
		return $e ? $e : get_option( 'admin_email' );
	}
}
