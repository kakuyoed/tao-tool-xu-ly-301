<?php
/**
 * Plugin Name:       VGT Internal Link Manager
 * Description:       Quản lý toàn bộ internal link trong site (bài viết, trang, tour, cruise, Bricks, Meta Box, danh mục, menu, Autolinks Manager): kiểm tra trạng thái 200/3xx/4xx, thay link, gỡ link, sửa link dị dạng, có nhật ký và hoàn tác.
 * Version:           1.2.2
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            VietGo Travels
 * License:           GPL-2.0-or-later
 * Text Domain:       vgt-link-manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'VLM_VERSION', '1.2.2' );
define( 'VLM_DB_VERSION', '3' );
define( 'VLM_FILE', __FILE__ );
define( 'VLM_DIR', plugin_dir_path( __FILE__ ) );
define( 'VLM_URL', plugin_dir_url( __FILE__ ) );

require_once VLM_DIR . 'includes/class-vlm-db.php';
require_once VLM_DIR . 'includes/class-vlm-settings.php';
require_once VLM_DIR . 'includes/class-vlm-url.php';
require_once VLM_DIR . 'includes/class-vlm-extractor.php';
require_once VLM_DIR . 'includes/class-vlm-sources.php';
require_once VLM_DIR . 'includes/class-vlm-checker.php';
require_once VLM_DIR . 'includes/class-vlm-scanner.php';
require_once VLM_DIR . 'includes/class-vlm-fixer.php';
require_once VLM_DIR . 'includes/class-vlm-cache.php';
require_once VLM_DIR . 'includes/class-vlm-cron.php';

register_activation_hook( __FILE__, array( 'VLM_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'VLM_Plugin', 'deactivate' ) );

class VLM_Plugin {

	public static function activate() {
		VLM_DB::install();
		VLM_Cron::reschedule();
	}

	public static function deactivate() {
		VLM_Cron::unschedule_all();
	}

	public static function init() {
		if ( get_option( 'vlm_db_version' ) !== VLM_DB_VERSION ) {
			VLM_DB::install();
		}
		VLM_Checker::register_hooks();
		VLM_Cron::register_hooks();

		if ( is_admin() ) {
			require_once VLM_DIR . 'includes/class-vlm-admin.php';
			VLM_Admin::register_hooks();
		}
	}
}

add_action( 'plugins_loaded', array( 'VLM_Plugin', 'init' ) );
