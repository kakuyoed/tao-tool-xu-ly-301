<?php
/**
 * Weekly automatic scan (WP-Cron) and e-mail notification of new broken links.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VLM_Cron {

	const WEEKLY = 'vlm_weekly_scan';
	const STEP   = 'vlm_scan_step';

	public static function register_hooks() {
		add_action( self::WEEKLY, array( __CLASS__, 'run_weekly' ) );
		add_action( self::STEP, array( __CLASS__, 'run_step' ) );
	}

	public static function reschedule() {
		$enabled = (bool) VLM_Settings::get( 'cron_enabled' );
		$next    = wp_next_scheduled( self::WEEKLY );
		if ( $enabled && ! $next ) {
			// First run next night at ~02:00 site time.
			$ts = strtotime( 'tomorrow 02:00', current_time( 'timestamp' ) ) - ( (int) get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ); // phpcs:ignore
			wp_schedule_event( $ts, 'weekly', self::WEEKLY );
		} elseif ( ! $enabled && $next ) {
			wp_clear_scheduled_hook( self::WEEKLY );
		}
	}

	public static function unschedule_all() {
		wp_clear_scheduled_hook( self::WEEKLY );
		wp_clear_scheduled_hook( self::STEP );
	}

	public static function run_weekly() {
		if ( ! VLM_Scanner::is_running() ) {
			VLM_Scanner::start( 'full', 'cron' );
		}
		self::run_step();
	}

	public static function run_step() {
		$job = VLM_Scanner::step( 20 );
		if ( $job && in_array( $job['phase'], array( 'collect', 'check' ), true ) && ! wp_next_scheduled( self::STEP ) ) {
			wp_schedule_single_event( time() + 30, self::STEP );
		}
	}

	/** E-mail the admin about broken links that were not reported before. */
	public static function notify_new_broken() {
		global $wpdb;
		if ( ! VLM_Settings::get( 'notify_enabled' ) ) {
			return;
		}
		$links = VLM_DB::links();
		$rows  = $wpdb->get_results( "SELECT * FROM {$links} WHERE status_class IN ('broken','server_error') AND ignored = 0 AND occurrences > 0 AND notified = 0 ORDER BY occurrences DESC" ); // phpcs:ignore
		if ( ! $rows ) {
			return;
		}
		$site  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$lines = array();
		foreach ( array_slice( $rows, 0, 100 ) as $r ) {
			$lines[] = sprintf( '- [%d] %s (xuất hiện %d lần)', $r->status_code, $r->url, $r->occurrences );
			foreach ( array_slice( VLM_DB::get_instances( $r->id ), 0, 3 ) as $in ) {
				$d       = VLM_Sources::describe( $in );
				$lines[] = '    · ' . $d['type_label'] . ': ' . $d['label'] . ' (' . $d['field_label'] . ')';
			}
		}
		if ( count( $rows ) > 100 ) {
			$lines[] = sprintf( '… và %d link khác.', count( $rows ) - 100 );
		}
		$body  = sprintf( "Lần quét tự động hàng tuần phát hiện %d link nội bộ hỏng mới trên %s:\n\n", count( $rows ), home_url() );
		$body .= implode( "\n", $lines );
		$body .= "\n\nXử lý tại: " . admin_url( 'admin.php?page=vlm-links&status=broken' );

		wp_mail( VLM_Settings::notify_email(), sprintf( '[%s] Phát hiện %d link nội bộ hỏng mới', $site, count( $rows ) ), $body );

		$ids = implode( ',', array_map( 'intval', wp_list_pluck( $rows, 'id' ) ) );
		$wpdb->query( "UPDATE {$links} SET notified = 1 WHERE id IN ({$ids})" ); // phpcs:ignore
	}
}
