<?php
/**
 * Remove plugin tables and options on uninstall.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-vlm-db.php';
VLM_DB::uninstall();
wp_clear_scheduled_hook( 'vlm_weekly_scan' );
wp_clear_scheduled_hook( 'vlm_scan_step' );
