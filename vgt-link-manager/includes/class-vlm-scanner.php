<?php
/**
 * Scan job: collect links from every source, then check each unique URL.
 * Runs in small time-boxed steps (AJAX from the admin screen or WP-Cron).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VLM_Scanner {

	const OPTION = 'vlm_job';
	const LOCK   = 'vlm_lock';

	public static function get_job() {
		$job = get_option( self::OPTION );
		return is_array( $job ) ? $job : null;
	}

	public static function is_running() {
		$job = self::get_job();
		return $job && in_array( $job['phase'], array( 'collect', 'check' ), true );
	}

	public static function current_scan_id() {
		$job = self::get_job();
		return $job ? (int) $job['id'] : 0;
	}

	/**
	 * @param string $mode    full (collect + check) | recheck (check only).
	 * @param string $context manual | cron.
	 */
	public static function start( $mode = 'full', $context = 'manual' ) {
		global $wpdb;
		$id = (int) get_option( 'vlm_scan_counter', 0 ) + 1;
		update_option( 'vlm_scan_counter', $id, false );

		$job = array(
			'id'        => $id,
			'mode'      => 'recheck' === $mode ? 'recheck' : 'full',
			'context'   => $context,
			'phase'     => 'recheck' === $mode ? 'check' : 'collect',
			'stage'     => 0,
			'cursor'    => 0,
			'sources'   => 0,
			'found'     => 0,
			'checked'   => 0,
			'to_check'  => 0,
			'started'   => time(),
			'updated'   => time(),
			'message'   => '',
		);
		if ( 'check' === $job['phase'] ) {
			$job['to_check'] = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . VLM_DB::links() . ' WHERE ignored = 0 AND occurrences > 0' ); // phpcs:ignore
		}
		update_option( self::OPTION, $job, false );
		delete_option( self::LOCK );
		VLM_Checker::reset_memo();
		return $job;
	}

	public static function cancel() {
		$job = self::get_job();
		if ( $job ) {
			$job['phase']   = 'cancelled';
			$job['message'] = 'Đã dừng quét.';
			update_option( self::OPTION, $job, false );
		}
		delete_option( self::LOCK );
	}

	private static function lock() {
		$until = (int) get_option( self::LOCK, 0 );
		if ( $until && $until > time() ) {
			return false;
		}
		update_option( self::LOCK, time() + 90, false );
		return true;
	}

	private static function unlock() {
		delete_option( self::LOCK );
	}

	/**
	 * Run the job for at most $budget seconds.
	 *
	 * @return array|null Job state.
	 */
	public static function step( $budget = 8 ) {
		global $wpdb;
		$job = self::get_job();
		if ( ! $job || ! in_array( $job['phase'], array( 'collect', 'check' ), true ) ) {
			return $job;
		}
		if ( ! self::lock() ) {
			$job['busy'] = true;
			return $job;
		}
		@set_time_limit( max( 60, $budget * 3 ) ); // phpcs:ignore
		$t0 = microtime( true );

		try {
			while ( microtime( true ) - $t0 < $budget ) {
				if ( 'collect' === $job['phase'] ) {
					$stages = VLM_Sources::STAGES;
					if ( $job['stage'] >= count( $stages ) ) {
						self::finalize_collect( $job );
						continue;
					}
					$stage = $stages[ $job['stage'] ];
					if ( ! VLM_Sources::stage_enabled( $stage ) ) {
						$job['stage']++;
						$job['cursor'] = 0;
						continue;
					}
					$job['message'] = 'Đang thu thập link: ' . self::stage_label( $stage );
					$r              = VLM_Sources::fetch( $stage, $job['cursor'], 100 );
					foreach ( $r['items'] as $it ) {
						$job['found'] += self::index_source( $it[0], $it[1], $it[2], $it[3], $it[4], $job['id'] );
						$job['sources']++;
					}
					$job['cursor'] = $r['cursor'];
					if ( $r['done'] ) {
						$job['stage']++;
						$job['cursor'] = 0;
					}
				} elseif ( 'check' === $job['phase'] ) {
					$job['message'] = 'Đang kiểm tra trạng thái link';
					$batch          = (int) VLM_Settings::get( 'batch_size' );
					$links          = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . VLM_DB::links() . ' WHERE checked_scan <> %d AND ignored = 0 AND occurrences > 0 ORDER BY id ASC LIMIT %d', $job['id'], $batch ) ); // phpcs:ignore
					if ( ! $links ) {
						self::finish( $job );
						break;
					}
					foreach ( $links as $link ) {
						VLM_Checker::check_and_save( $link, $job['id'] );
						$job['checked']++;
						if ( microtime( true ) - $t0 >= $budget ) {
							break;
						}
					}
				} else {
					break;
				}
			}
		} catch ( Throwable $e ) {
			$job['message'] = 'Lỗi: ' . $e->getMessage();
		}

		$job['updated'] = time();
		// Do not overwrite a cancel that happened during this step.
		$latest = self::get_job();
		if ( $latest && 'cancelled' === $latest['phase'] && (int) $latest['id'] === (int) $job['id'] ) {
			$job = $latest;
		} else {
			update_option( self::OPTION, $job, false );
		}
		self::unlock();
		return $job;
	}

	public static function stage_label( $stage ) {
		$map = array(
			'posts'     => 'nội dung bài viết / trang / tour / cruise',
			'postmeta'  => 'Bricks, Meta Box, menu tuỳ chỉnh',
			'menus'     => 'menu',
			'terms'     => 'mô tả danh mục',
			'termmeta'  => 'trường của danh mục',
			'autolinks' => 'Autolinks Manager',
		);
		return isset( $map[ $stage ] ) ? $map[ $stage ] : $stage;
	}

	/**
	 * Extract links of one source field and store instances. Returns number of links found.
	 */
	public static function index_source( $type, $source_id, $object_id, $field, $raw, $scan_id ) {
		global $wpdb;
		if ( null === $raw || '' === $raw ) {
			return 0;
		}
		$hidden = VLM_Sources::is_hidden_content( $type, $field, (int) $object_id );
		if ( $hidden && ! VLM_Settings::get( 'include_hidden' ) ) {
			return 0;
		}
		$value = VLM_Sources::decode( $type, $raw );
		$items = VLM_Extractor::from_value( $value, $field );
		foreach ( $items as $it ) {
			$link_id = VLM_DB::get_or_create_link( $it['parsed'] );
			$wpdb->insert(
				VLM_DB::instances(),
				array(
					'link_id'     => $link_id,
					'source_type' => $type,
					'source_id'   => (int) $source_id,
					'object_id'   => (int) $object_id,
					'field'       => substr( (string) $field, 0, 191 ),
					'raw_url'     => $it['raw'],
					'tag'         => $it['tag'],
					'anchor'      => $it['anchor'],
					'hidden'      => $hidden ? 1 : 0,
					'scan_id'     => (int) $scan_id,
				)
			);
		}
		return count( $items );
	}

	private static function finalize_collect( array &$job ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . VLM_DB::instances() . ' WHERE scan_id <> %d', $job['id'] ) ); // phpcs:ignore
		VLM_DB::refresh_link_counts();
		VLM_DB::delete_orphan_links();
		$job['phase']    = 'check';
		$job['to_check'] = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . VLM_DB::links() . ' WHERE ignored = 0 AND occurrences > 0' ); // phpcs:ignore
	}

	private static function finish( array &$job ) {
		$job['phase']   = 'done';
		$job['message'] = 'Hoàn tất.';
		update_option(
			'vlm_last_scan',
			array(
				'time'    => time(),
				'id'      => $job['id'],
				'mode'    => $job['mode'],
				'context' => $job['context'],
				'counts'  => VLM_DB::counts(),
			),
			false
		);
		if ( 'cron' === $job['context'] ) {
			VLM_Cron::notify_new_broken();
		} else {
			// Broken links seen on a manual scan are not "new" for the next weekly e-mail.
			global $wpdb;
			$wpdb->query( 'UPDATE ' . VLM_DB::links() . " SET notified = 1 WHERE status_class IN ('broken','server_error')" ); // phpcs:ignore
		}
	}

	/**
	 * Re-index a single source field (after a fix) and check any new URLs it now contains.
	 */
	public static function rescan_source( $type, $source_id, $field, $object_id = 0 ) {
		global $wpdb;
		$inst    = VLM_DB::instances();
		$old_ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT link_id FROM {$inst} WHERE source_type = %s AND source_id = %d AND field = %s", $type, $source_id, $field ) ); // phpcs:ignore
		if ( ! $object_id ) {
			$object_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT object_id FROM {$inst} WHERE source_type = %s AND source_id = %d AND field = %s LIMIT 1", $type, $source_id, $field ) ); // phpcs:ignore
		}
		$wpdb->delete( $inst, array( 'source_type' => $type, 'source_id' => (int) $source_id, 'field' => $field ) );

		$scan_id = self::current_scan_id();
		$raw     = VLM_Sources::read( $type, $source_id, $field );
		// Menu items: when converted to a custom link the URL lives in postmeta _menu_item_url.
		if ( 'menu' === $type ) {
			$mid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_menu_item_url' LIMIT 1", $source_id ) );
			if ( $mid ) {
				$old_ids = array_merge( $old_ids, $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT link_id FROM {$inst} WHERE source_type = 'postmeta' AND source_id = %d", $mid ) ) ); // phpcs:ignore
				$wpdb->delete( $inst, array( 'source_type' => 'postmeta', 'source_id' => $mid ) );
			}
			$d = json_decode( (string) $raw, true );
			if ( $mid && is_array( $d ) && 'custom' === $d['type'] ) {
				self::index_source( 'postmeta', $mid, $source_id, '_menu_item_url', $d['url'], $scan_id );
				$new_ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT link_id FROM {$inst} WHERE source_type = 'postmeta' AND source_id = %d", $mid ) ); // phpcs:ignore
				return self::after_rescan( $old_ids, $new_ids );
			}
		}
		self::index_source( $type, $source_id, $object_id ? $object_id : $source_id, $field, $raw, $scan_id );
		$new_ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT link_id FROM {$inst} WHERE source_type = %s AND source_id = %d AND field = %s", $type, $source_id, $field ) ); // phpcs:ignore
		return self::after_rescan( $old_ids, $new_ids );
	}

	private static function after_rescan( $old_ids, $new_ids ) {
		global $wpdb;
		$all = array_unique( array_map( 'intval', array_merge( (array) $old_ids, (array) $new_ids ) ) );
		if ( $all ) {
			// Links that no longer appear anywhere are kept (hidden, occurrences = 0) with their
			// status, so an undo brings them back instantly. A full scan purges them.
			VLM_DB::refresh_link_counts( $all );
		}
		$stale = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - DAY_IN_SECONDS ); // phpcs:ignore
		foreach ( array_diff( array_map( 'intval', (array) $new_ids ), array_map( 'intval', (array) $old_ids ) ) as $id ) {
			$link = VLM_DB::get_link( $id );
			if ( $link && ( 'pending' === $link->status_class || ! $link->checked_at || $link->checked_at < $stale ) ) {
				VLM_Checker::check_and_save( $link, self::current_scan_id() );
			}
		}
		return $new_ids;
	}
}
