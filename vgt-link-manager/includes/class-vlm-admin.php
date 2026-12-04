<?php
/**
 * Admin screens and AJAX endpoints.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once VLM_DIR . 'includes/class-vlm-list-table.php';

class VLM_Admin {

	const CAP = 'manage_options';

	public static function register_hooks() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'set-screen-option', array( __CLASS__, 'set_screen_option' ), 10, 3 );
		add_action( 'admin_post_vlm_save_settings', array( __CLASS__, 'save_settings' ) );
		add_action( 'admin_post_vlm_export', array( __CLASS__, 'export_csv' ) );

		foreach ( array( 'scan_start', 'scan_step', 'scan_cancel', 'fix', 'recheck', 'ignore', 'instances', 'search', 'undo', 'undo_batch' ) as $a ) {
			add_action( 'wp_ajax_vlm_' . $a, array( __CLASS__, 'ajax_' . $a ) );
		}
	}

	public static function menu() {
		$hook = add_menu_page( 'Internal Links', 'Internal Links', self::CAP, 'vlm-links', array( __CLASS__, 'page_links' ), 'dashicons-admin-links', 58 );
		add_submenu_page( 'vlm-links', 'Danh sách link', 'Danh sách link', self::CAP, 'vlm-links', array( __CLASS__, 'page_links' ) );
		add_submenu_page( 'vlm-links', 'Nhật ký thay đổi', 'Nhật ký thay đổi', self::CAP, 'vlm-log', array( __CLASS__, 'page_log' ) );
		add_submenu_page( 'vlm-links', 'Cài đặt', 'Cài đặt', self::CAP, 'vlm-settings', array( __CLASS__, 'page_settings' ) );
		add_action( 'load-' . $hook, array( __CLASS__, 'load_links_page' ) );
	}

	public static function set_screen_option( $status, $option, $value ) {
		return 'vlm_per_page' === $option ? (int) $value : $status;
	}

	public static function assets( $hook ) {
		if ( false === strpos( $hook, 'vlm-' ) ) {
			return;
		}
		wp_enqueue_style( 'vlm-admin', VLM_URL . 'assets/admin.css', array(), VLM_VERSION );
		wp_enqueue_media();
		wp_enqueue_script( 'vlm-admin', VLM_URL . 'assets/admin.js', array( 'jquery' ), VLM_VERSION, true );
		wp_localize_script(
			'vlm-admin',
			'VLM',
			array(
				'ajax'    => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'vlm' ),
				'running' => VLM_Scanner::is_running(),
				'home'    => home_url( '/' ),
			)
		);
	}

	private static function guard() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => 'Không đủ quyền.' ), 403 );
		}
		check_ajax_referer( 'vlm', 'nonce' );
	}

	/* ------------------------------------------------------------------ *
	 * Links page
	 * ------------------------------------------------------------------ */

	public static function load_links_page() {
		add_screen_option( 'per_page', array( 'label' => 'Số link mỗi trang', 'default' => 30, 'option' => 'vlm_per_page' ) );
		self::handle_bulk();
	}

	private static function handle_bulk() {
		if ( empty( $_REQUEST['link_ids'] ) ) { // phpcs:ignore
			return;
		}
		$action = isset( $_REQUEST['action'] ) && '-1' !== $_REQUEST['action'] ? sanitize_key( $_REQUEST['action'] ) : ( isset( $_REQUEST['action2'] ) ? sanitize_key( $_REQUEST['action2'] ) : '' ); // phpcs:ignore
		if ( ! $action || '-1' === $action ) {
			return;
		}
		check_admin_referer( 'bulk-vlm_links' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Không đủ quyền.' );
		}
		@set_time_limit( 300 ); // phpcs:ignore
		$ids     = array_map( 'intval', (array) $_REQUEST['link_ids'] ); // phpcs:ignore
		$batch   = VLM_Fixer::begin_batch();
		$done    = 0;
		$sources = 0;
		$msgs    = array();
		foreach ( $ids as $id ) {
			$link = VLM_DB::get_link( $id );
			if ( ! $link ) {
				continue;
			}
			switch ( $action ) {
				case 'recheck':
					VLM_Checker::check_and_save( $link, VLM_Scanner::current_scan_id() );
					$done++;
					break;
				case 'ignore':
				case 'unignore':
					global $wpdb;
					$wpdb->update( VLM_DB::links(), array( 'ignored' => 'ignore' === $action ? 1 : 0 ), array( 'id' => $id ) );
					$done++;
					break;
				case 'replace_final':
					if ( 'redirect' !== $link->status_class || $link->final_code < 200 || $link->final_code >= 300 ) {
						$msgs[] = $link->url . ' — bỏ qua (không phải 3xx có đích 200).';
						break;
					}
					// Fall through.
				case 'fix_malformed':
					if ( 'fix_malformed' === $action && 'malformed' !== $link->kind ) {
						$msgs[] = $link->url . ' — bỏ qua (không phải link dị dạng).';
						break;
					}
					// Fall through.
				case 'unlink':
					if ( 'unlink' === $action && ! in_array( $link->status_class, array( 'broken', 'server_error', 'error', 'malformed' ), true ) ) {
						$msgs[] = $link->url . ' — bỏ qua (chỉ gỡ link hỏng/dị dạng hàng loạt).';
						break;
					}
					$r        = VLM_Fixer::apply( $id, $action );
					$sources += $r['sources'];
					if ( $r['ok'] ) {
						$done++;
					}
					$msgs = array_merge( $msgs, $r['messages'] );
					break;
			}
		}
		VLM_Fixer::end_batch();
		$notice = sprintf( '%s: đã xử lý %d link', VLM_Fixer::op_label( $action ), $done );
		if ( $sources ) {
			$notice .= sprintf( ', sửa %d nguồn dữ liệu', $sources );
		}
		set_transient(
			'vlm_notice_' . get_current_user_id(),
			array(
				'text'    => $notice . '.',
				'details' => array_slice( $msgs, 0, 30 ),
				'batch'   => $sources ? $batch : '',
			),
			60
		);
		wp_safe_redirect( remove_query_arg( array( 'action', 'action2', 'link_ids', '_wpnonce', '_wp_http_referer' ), wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=vlm-links' ) ) );
		exit;
	}

	public static function page_links() {
		$counts = VLM_DB::counts();
		$last   = get_option( 'vlm_last_scan' );
		$job    = VLM_Scanner::get_job();
		$notice = get_transient( 'vlm_notice_' . get_current_user_id() );
		if ( $notice ) {
			delete_transient( 'vlm_notice_' . get_current_user_id() );
		}
		$table = new VLM_List_Table();
		$table->prepare_items();
		$base = admin_url( 'admin.php?page=vlm-links' );
		?>
		<div class="wrap vlm-wrap">
			<h1 class="wp-heading-inline">Internal Links</h1>
			<a class="page-title-action" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=vlm_export&status=' . ( isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : 'all' ) ), 'vlm_export' ) ); // phpcs:ignore ?>">Xuất CSV</a>
			<hr class="wp-header-end">

			<?php if ( $notice ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $notice['text'] ); ?>
					<?php if ( ! empty( $notice['batch'] ) ) : ?>
						<button type="button" class="button button-small vlm-undo-batch" data-batch="<?php echo esc_attr( $notice['batch'] ); ?>">Hoàn tác lượt này</button>
					<?php endif; ?>
				</p>
				<?php if ( ! empty( $notice['details'] ) ) : ?>
					<ul class="vlm-details"><?php foreach ( $notice['details'] as $d ) { echo '<li>' . esc_html( $d ) . '</li>'; } ?></ul>
				<?php endif; ?>
				</div>
			<?php endif; ?>
			<div id="vlm-msg"></div>

			<div class="vlm-cards">
				<?php
				$cards = array(
					'all'       => array( 'Tổng URL nội bộ', '' ),
					'ok'        => array( '200 OK', 'ok' ),
					'redirect'  => array( '3xx Chuyển hướng', 'redirect' ),
					'broken'    => array( '4xx Hỏng', 'broken' ),
					'malformed' => array( 'Dị dạng', 'malformed' ),
				);
				if ( $counts['server_error'] || $counts['error'] ) {
					$cards['server_error'] = array( '5xx / lỗi', 'server_error' );
				}
				foreach ( $cards as $k => $c ) {
					$n = 'server_error' === $k ? $counts['server_error'] + $counts['error'] : $counts[ $k ];
					printf(
						'<a class="vlm-card vlm-card-%s" href="%s"><span class="vlm-card-n">%s</span><span class="vlm-card-l">%s</span></a>',
						esc_attr( $c[1] ? $c[1] : 'all' ),
						esc_url( add_query_arg( 'status', $k, $base ) ),
						esc_html( number_format_i18n( $n ) ),
						esc_html( $c[0] )
					);
				}
				?>
				<div class="vlm-card vlm-card-info">
					<span class="vlm-card-l">Tổng số lần xuất hiện: <strong><?php echo esc_html( number_format_i18n( $counts['occurrences'] ) ); ?></strong></span>
					<span class="vlm-card-l">Lần quét gần nhất:
						<strong><?php echo $last ? esc_html( wp_date( 'd/m/Y H:i', $last['time'] ) . ( 'cron' === $last['context'] ? ' (tự động)' : '' ) ) : 'chưa quét'; ?></strong></span>
					<?php $next = wp_next_scheduled( VLM_Cron::WEEKLY ); ?>
					<span class="vlm-card-l">Quét tự động kế tiếp: <strong><?php echo $next ? esc_html( wp_date( 'd/m/Y H:i', $next ) ) : 'tắt'; ?></strong></span>
				</div>
			</div>

			<div class="vlm-scanbar">
				<button type="button" class="button button-primary" id="vlm-scan-full">Quét toàn bộ site</button>
				<button type="button" class="button" id="vlm-scan-recheck">Chỉ kiểm tra lại trạng thái</button>
				<button type="button" class="button" id="vlm-scan-cancel" style="display:none">Dừng</button>
				<div class="vlm-progress" style="display:none"><div class="vlm-progress-bar"></div></div>
				<span id="vlm-scan-status"><?php echo $job && in_array( $job['phase'], array( 'collect', 'check' ), true ) ? esc_html( $job['message'] ) : ''; ?></span>
			</div>

			<?php self::firewall_hint(); ?>

			<form method="get" id="vlm-links-form">
				<input type="hidden" name="page" value="vlm-links">
				<?php if ( isset( $_GET['status'] ) ) : // phpcs:ignore ?>
					<input type="hidden" name="status" value="<?php echo esc_attr( sanitize_key( $_GET['status'] ) ); // phpcs:ignore ?>">
				<?php endif; ?>
				<?php
				$table->views();
				$table->search_box( 'Tìm URL / anchor', 'vlm-search' );
				$table->display();
				?>
			</form>
		</div>

		<div id="vlm-modal" class="vlm-modal" style="display:none">
			<div class="vlm-modal-box">
				<h2>Thay URL</h2>
				<p class="vlm-sub">URL hiện tại: <code id="vlm-modal-old"></code></p>
				<p class="vlm-sub" id="vlm-modal-scope"></p>
				<label for="vlm-modal-input"><strong>URL mới</strong> — dán URL hoặc gõ tên bài / tour / danh mục để tìm:</label>
				<input type="text" id="vlm-modal-input" class="widefat" autocomplete="off" placeholder="https://… hoặc tên bài viết">
				<ul id="vlm-modal-results"></ul>
				<p>
					<button type="button" class="button button-primary" id="vlm-modal-ok">Thay</button>
					<button type="button" class="button" id="vlm-modal-cancel">Huỷ</button>
				</p>
			</div>
		</div>
		<?php
	}

	private static function firewall_hint() {
		global $wpdb;
		$n = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . VLM_DB::links() . " WHERE occurrences > 0 AND (check_note LIKE '%chặn%' OR check_note LIKE '%chống bot%' OR check_note LIKE '%Lỗi kết nối%')" ); // phpcs:ignore
		if ( ! $n ) {
			return;
		}
		echo '<div class="notice notice-warning inline"><p>';
		printf(
			'%d link không kiểm tra được bằng HTTP (bị tường lửa/anti-bot chặn hoặc lỗi kết nối) nên đã dùng kết quả <strong>dò nội bộ</strong>. Để có mã trạng thái chính xác hơn: whitelist IP máy chủ trong tường lửa, hoặc nhập IP máy chủ vào <a href="%s">Cài đặt → IP kết nối nội bộ</a>.',
			(int) $n,
			esc_url( admin_url( 'admin.php?page=vlm-settings' ) )
		);
		echo '</p></div>';
	}

	/* ------------------------------------------------------------------ *
	 * Log page
	 * ------------------------------------------------------------------ */

	public static function page_log() {
		global $wpdb;
		$table  = VLM_DB::log();
		$per    = 20;
		$paged  = max( 1, isset( $_GET['paged'] ) ? (int) $_GET['paged'] : 1 ); // phpcs:ignore
		$bkey   = "IF(batch_id = '', CONCAT('r', id), batch_id)";
		$total  = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT {$bkey}) FROM {$table}" ); // phpcs:ignore
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$batches = $wpdb->get_results( $wpdb->prepare( "SELECT {$bkey} AS bk, MAX(id) AS last_id, MIN(created_at) AS created_at, MAX(user_id) AS user_id, MAX(action) AS action, COUNT(*) AS n, SUM(undone) AS undone, SUM(occurrences) AS occ, COUNT(DISTINCT link_url) AS nlinks, MAX(link_url) AS link_url, MAX(new_url) AS new_url FROM {$table} GROUP BY bk ORDER BY last_id DESC LIMIT %d, %d", ( $paged - 1 ) * $per, $per ) );
		$notice  = get_transient( 'vlm_notice_' . get_current_user_id() );
		if ( $notice ) {
			delete_transient( 'vlm_notice_' . get_current_user_id() );
		}
		?>
		<div class="wrap vlm-wrap">
			<h1>Nhật ký thay đổi</h1>
			<p>Mỗi <strong>lượt</strong> là một lần bấm sửa (hoặc một lần thao tác hàng loạt). Plugin lưu lại toàn bộ dữ liệu cũ, nên bấm <strong>Hoàn tác lượt này</strong> là mọi nguồn trong lượt trở về như trước. Có thể mở lượt ra để hoàn tác riêng từng nguồn.<br>
			Nếu một nguồn đã bị sửa tiếp sau lượt đó, plugin sẽ không cho hoàn tác (để tránh mất phần sửa sau) — hãy hoàn tác từ lượt mới nhất trở về.</p>
			<?php if ( $notice ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $notice['text'] ); ?></p></div>
			<?php endif; ?>
			<div id="vlm-msg"></div>
			<table class="widefat vlm-log">
				<thead><tr><th>Thời gian</th><th>Người sửa</th><th>Thao tác</th><th>Link cũ → link mới</th><th>Phạm vi</th><th></th></tr></thead>
				<tbody>
				<?php if ( ! $batches ) : ?>
					<tr><td colspan="6">Chưa có thay đổi nào.</td></tr>
				<?php endif; ?>
				<?php
				foreach ( $batches as $b ) :
					$u         = get_userdata( (int) $b->user_id );
					$all_done  = (int) $b->undone >= (int) $b->n;
					$some_done = (int) $b->undone > 0 && ! $all_done;
					if ( 0 === strpos( $b->bk, 'r' ) && ctype_digit( substr( $b->bk, 1 ) ) ) {
						$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, action, link_url, new_url, source_type, source_id, object_id, field, source_label, occurrences, undone FROM {$table} WHERE id = %d", (int) substr( $b->bk, 1 ) ) ); // phpcs:ignore
					} else {
						$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, action, link_url, new_url, source_type, source_id, object_id, field, source_label, occurrences, undone FROM {$table} WHERE batch_id = %s ORDER BY id ASC", $b->bk ) ); // phpcs:ignore
					}
					?>
					<tr class="vlm-batch<?php echo $all_done ? ' vlm-batch-undone' : ''; ?>" data-batch="<?php echo esc_attr( $b->bk ); ?>">
						<td><?php echo esc_html( mysql2date( 'd/m/Y H:i', $b->created_at ) ); ?></td>
						<td><?php echo esc_html( $u ? $u->display_name : '—' ); ?></td>
						<td><strong><?php echo esc_html( VLM_Fixer::op_label( $b->action ) ); ?></strong></td>
						<td>
							<?php if ( 1 === (int) $b->nlinks ) : ?>
								<code><?php echo esc_html( $b->link_url ); ?></code><br>→ <?php echo $b->new_url ? '<code>' . esc_html( $b->new_url ) . '</code>' : '<span class="vlm-sub">(gỡ bỏ)</span>'; ?>
							<?php else : ?>
								<?php echo esc_html( (int) $b->nlinks ); ?> link khác nhau
							<?php endif; ?>
						</td>
						<td>
							<button type="button" class="button-link vlm-batch-toggle"><?php echo esc_html( sprintf( '%d nguồn · %d chỗ', count( $rows ), (int) $b->occ ) ); ?> ▾</button>
						</td>
						<td>
							<?php if ( $all_done ) : ?>
								<span class="vlm-sub">Đã hoàn tác</span>
							<?php else : ?>
								<button type="button" class="button vlm-undo-batch" data-batch="<?php echo esc_attr( $b->bk ); ?>">Hoàn tác lượt này</button>
								<?php if ( $some_done ) : ?>
									<div class="vlm-sub">Đã hoàn tác <?php echo (int) $b->undone; ?>/<?php echo (int) $b->n; ?></div>
								<?php endif; ?>
							<?php endif; ?>
						</td>
					</tr>
					<?php foreach ( $rows as $r ) : ?>
						<?php $desc = VLM_Sources::describe( $r ); ?>
						<tr class="vlm-batch-item" data-parent="<?php echo esc_attr( $b->bk ); ?>" id="vlm-log-<?php echo (int) $r->id; ?>" style="display:none">
							<td></td>
							<td colspan="2"><?php echo $desc['edit'] ? '<a href="' . esc_url( $desc['edit'] ) . '" target="_blank">' . esc_html( $r->source_label ) . '</a>' : esc_html( $r->source_label ); ?><?php echo VLM_List_Table::source_url_html( $desc ); // phpcs:ignore ?><div class="vlm-sub"><?php echo esc_html( $desc['field_label'] ); ?></div></td>
							<td><code><?php echo esc_html( $r->link_url ); ?></code><br>→ <?php echo $r->new_url ? '<code>' . esc_html( $r->new_url ) . '</code>' : '<span class="vlm-sub">(gỡ bỏ)</span>'; ?></td>
							<td><?php echo (int) $r->occurrences; ?> chỗ</td>
							<td>
								<?php if ( $r->undone ) : ?>
									<span class="vlm-sub">Đã hoàn tác</span>
								<?php else : ?>
									<button type="button" class="button button-small vlm-undo" data-log="<?php echo (int) $r->id; ?>">Hoàn tác nguồn này</button>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php
			$pages = (int) ceil( $total / $per );
			if ( $pages > 1 ) {
				echo '<div class="tablenav"><div class="tablenav-pages">';
				echo paginate_links( array( 'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'current' => $paged, 'total' => $pages ) ); // phpcs:ignore
				echo '</div></div>';
			}
			?>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ *
	 * Settings page
	 * ------------------------------------------------------------------ */

	public static function page_settings() {
		$s     = VLM_Settings::all();
		$types = get_post_types( array(), 'objects' );
		$def   = VLM_Settings::default_post_types();
		$chk   = $s['post_types'] ? $s['post_types'] : $def;
		?>
		<div class="wrap vlm-wrap">
			<h1>Cài đặt — Internal Links</h1>
			<?php if ( isset( $_GET['saved'] ) ) : // phpcs:ignore ?>
				<div class="notice notice-success is-dismissible"><p>Đã lưu cài đặt.</p></div>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="vlm_save_settings">
				<?php wp_nonce_field( 'vlm_settings' ); ?>
				<table class="form-table" role="presentation">
					<tr><th>Loại nội dung cần quét</th><td>
						<?php foreach ( $types as $name => $o ) : ?>
							<?php
							if ( ! $o->public && ! in_array( $name, array( 'bricks_template', 'wp_block' ), true ) ) {
								continue;
							}
							if ( 'attachment' === $name ) {
								continue;
							}
							?>
							<label class="vlm-inline"><input type="checkbox" name="vlm[post_types][]" value="<?php echo esc_attr( $name ); ?>" <?php checked( in_array( $name, $chk, true ) ); ?>> <?php echo esc_html( $o->labels->name ); ?> <code><?php echo esc_html( $name ); ?></code></label>
						<?php endforeach; ?>
						<p class="description">Bỏ chọn hết = quét mọi loại nội dung công khai + Bricks template + block tái sử dụng.</p>
					</td></tr>
					<tr><th>Trạng thái bài</th><td>
						<?php foreach ( array( 'publish' => 'Đã xuất bản', 'private' => 'Riêng tư', 'future' => 'Lên lịch', 'draft' => 'Nháp', 'pending' => 'Chờ duyệt' ) as $k => $l ) : ?>
							<label class="vlm-inline"><input type="checkbox" name="vlm[post_statuses][]" value="<?php echo esc_attr( $k ); ?>" <?php checked( in_array( $k, (array) $s['post_statuses'], true ) ); ?>> <?php echo esc_html( $l ); ?></label>
						<?php endforeach; ?>
					</td></tr>
					<tr><th>Phạm vi quét</th><td>
						<label class="vlm-block"><input type="checkbox" name="vlm[scan_meta]" value="1" <?php checked( $s['scan_meta'] ); ?>> Custom fields: Bricks Builder, Meta Box…</label>
						<label class="vlm-block"><input type="checkbox" name="vlm[scan_menus]" value="1" <?php checked( $s['scan_menus'] ); ?>> Menu</label>
						<label class="vlm-block"><input type="checkbox" name="vlm[scan_terms]" value="1" <?php checked( $s['scan_terms'] ); ?>> Mô tả danh mục / taxonomy (tour-category, cruise-category…)</label>
						<label class="vlm-block"><input type="checkbox" name="vlm[scan_autolinks]" value="1" <?php checked( $s['scan_autolinks'] ); ?>> Rule của Autolinks Manager <?php echo VLM_Sources::autolinks_table() ? '' : '<span class="vlm-sub">(không phát hiện bảng dữ liệu)</span>'; ?></label>
						<label class="vlm-block"><input type="checkbox" name="vlm[scan_images]" value="1" <?php checked( $s['scan_images'] ); ?>> Ảnh nội bộ (thẻ &lt;img src&gt;)</label>
						<label class="vlm-block"><input type="checkbox" name="vlm[include_hidden]" value="1" <?php checked( $s['include_hidden'] ); ?>> Quét cả nội dung WordPress cũ của bài đã dựng bằng Bricks <span class="vlm-sub">(phần này bị Bricks giấu, khách không thấy — mặc định bỏ qua)</span></label>
					</td></tr>
					<tr><th>Cách kiểm tra trạng thái</th><td>
						<label class="vlm-block"><input type="radio" name="vlm[check_mode]" value="hybrid" <?php checked( $s['check_mode'], 'hybrid' ); ?>> <strong>Kết hợp</strong> — gửi request HTTP thật; nếu bị tường lửa chặn thì tự dò nội bộ (khuyên dùng)</label>
						<label class="vlm-block"><input type="radio" name="vlm[check_mode]" value="internal" <?php checked( $s['check_mode'], 'internal' ); ?>> <strong>Chỉ dò nội bộ</strong> — không gửi HTTP, suy ra trạng thái từ dữ liệu WordPress + Rank Math (nhanh, nhưng kém chính xác hơn)</label>
					</td></tr>
					<tr><th><label for="vlm-ip">IP kết nối nội bộ</label></th><td>
						<input id="vlm-ip" type="text" name="vlm[loopback_ip]" value="<?php echo esc_attr( $s['loopback_ip'] ); ?>" class="regular-text" placeholder="vd. 127.0.0.1">
						<p class="description">Nếu tường lửa/anti-bot chặn request từ chính server, nhập IP của server (hoặc 127.0.0.1) để request đi thẳng vào web server, không qua tường lửa bên ngoài.</p>
					</td></tr>
					<tr><th><label for="vlm-timeout">Timeout (giây)</label></th><td><input id="vlm-timeout" type="number" min="3" max="60" name="vlm[timeout]" value="<?php echo esc_attr( $s['timeout'] ); ?>" class="small-text">
						&nbsp; <label>Số link kiểm tra mỗi lượt <input type="number" min="1" max="100" name="vlm[batch_size]" value="<?php echo esc_attr( $s['batch_size'] ); ?>" class="small-text"></label></td></tr>
					<tr><th><label for="vlm-hosts">Tên miền nội bộ khác</label></th><td>
						<textarea id="vlm-hosts" name="vlm[extra_hosts]" rows="2" class="large-text code" placeholder="staging.vietgotravels.com"><?php echo esc_textarea( $s['extra_hosts'] ); ?></textarea>
						<p class="description">Mặc định đã gồm <code><?php echo esc_html( implode( ', ', array_slice( VLM_URL::hosts(), 0, 2 ) ) ); ?></code>. Link tới các domain thêm ở đây sẽ được đánh dấu "dị dạng" và gợi ý đổi về domain chính.</p>
					</td></tr>
					<tr><th><label for="vlm-excl">Bỏ qua custom field</label></th><td>
						<textarea id="vlm-excl" name="vlm[exclude_meta_keys]" rows="6" class="large-text code"><?php echo esc_textarea( $s['exclude_meta_keys'] ); ?></textarea>
						<p class="description">Mỗi dòng một meta key, hỗ trợ dấu * ở cuối.</p>
					</td></tr>
					<tr><th>Cache trang</th><td>
						<label class="vlm-block"><input type="checkbox" name="vlm[auto_purge]" value="1" <?php checked( $s['auto_purge'] ); ?>> Tự xoá cache sau khi sửa / hoàn tác (Jetpack Boost, LiteSpeed, WP Rocket, W3 Total Cache, WP Super Cache, SiteGround, WP Fastest Cache, Hummingbird)</label>
						<p class="description">Sửa trong bài → xoá cache bài đó. Sửa menu, header/footer Bricks, mô tả danh mục, rule Autolinks → xoá cache toàn site. Cache của CDN / hosting (Cloudflare, cache máy chủ) phải xoá tay.</p>
					</td></tr>
					<tr><th>Quét tự động</th><td>
						<label class="vlm-block"><input type="checkbox" name="vlm[cron_enabled]" value="1" <?php checked( $s['cron_enabled'] ); ?>> Quét toàn bộ site mỗi tuần (WP-Cron)</label>
						<label class="vlm-block"><input type="checkbox" name="vlm[notify_enabled]" value="1" <?php checked( $s['notify_enabled'] ); ?>> Gửi email khi phát hiện link 4xx/5xx mới</label>
						<input type="email" name="vlm[notify_email]" value="<?php echo esc_attr( $s['notify_email'] ); ?>" class="regular-text" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>">
						<p class="description">Để trống = gửi tới email quản trị. WP-Cron chỉ chạy khi site có lượt truy cập; nên cấu hình cron thật trên hosting nếu có thể.</p>
					</td></tr>
				</table>
				<?php submit_button( 'Lưu cài đặt' ); ?>
			</form>
		</div>
		<?php
	}

	public static function save_settings() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Không đủ quyền.' );
		}
		check_admin_referer( 'vlm_settings' );
		VLM_Settings::save( isset( $_POST['vlm'] ) ? wp_unslash( (array) $_POST['vlm'] ) : array() ); // phpcs:ignore
		wp_safe_redirect( admin_url( 'admin.php?page=vlm-settings&saved=1' ) );
		exit;
	}

	public static function export_csv() {
		global $wpdb;
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Không đủ quyền.' );
		}
		check_admin_referer( 'vlm_export' );
		$status = isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : 'all';
		$where  = 'ignored = 0 AND occurrences > 0';
		if ( 'ignored' === $status ) {
			$where = 'ignored = 1 AND occurrences > 0';
		} elseif ( 'all' !== $status ) {
			$where .= $wpdb->prepare( ' AND status_class = %s', $status );
		}
		$rows = $wpdb->get_results( 'SELECT * FROM ' . VLM_DB::links() . " WHERE {$where} ORDER BY occurrences DESC" ); // phpcs:ignore

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=internal-links-' . gmdate( 'Ymd-His' ) . '.csv' );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore — UTF-8 BOM for Excel.
		fputcsv( $out, array( 'URL', 'Trạng thái', 'Mã', 'URL đích / sửa thành', 'Mã đích', 'Số lần xuất hiện', 'Nguồn', 'Đường dẫn nguồn', 'Vị trí', 'Anchor', 'Ghi chú', 'Kiểm tra lúc' ) );
		foreach ( $rows as $r ) {
			foreach ( VLM_DB::get_instances( $r->id ) as $in ) {
				$d = VLM_Sources::describe( $in );
				fputcsv(
					$out,
					array(
						$r->url,
						$r->status_class,
						$r->status_code,
						'malformed' === $r->kind ? $r->fix_url : $r->final_url,
						$r->final_code,
						$r->occurrences,
						$d['type_label'] . ': ' . $d['label'],
						$d['view'] ? rawurldecode( $d['view'] ) : '',
						$d['field_label'],
						$in->anchor,
						$r->check_note,
						$r->checked_at,
					)
				);
			}
		}
		fclose( $out ); // phpcs:ignore
		exit;
	}

	/* ------------------------------------------------------------------ *
	 * AJAX
	 * ------------------------------------------------------------------ */

	private static function job_payload( $job ) {
		$p = array(
			'job'    => $job,
			'counts' => VLM_DB::counts(),
		);
		if ( $job ) {
			if ( 'collect' === $job['phase'] ) {
				$p['percent'] = min( 30, (int) round( ( $job['stage'] / count( VLM_Sources::STAGES ) ) * 30 ) );
				$p['text']    = sprintf( '%s — đã đọc %d nguồn, tìm thấy %d link…', $job['message'], $job['sources'], $job['found'] );
			} elseif ( 'check' === $job['phase'] ) {
				$p['percent'] = 30 + ( $job['to_check'] ? (int) round( min( 1, $job['checked'] / $job['to_check'] ) * 70 ) : 0 );
				$p['text']    = sprintf( 'Đang kiểm tra trạng thái: %d / %d URL…', $job['checked'], $job['to_check'] );
			} else {
				$p['percent'] = 100;
				$p['text']    = $job['message'];
			}
		}
		return $p;
	}

	public static function ajax_scan_start() {
		self::guard();
		$mode = isset( $_POST['mode'] ) && 'recheck' === $_POST['mode'] ? 'recheck' : 'full';
		VLM_Scanner::start( $mode, 'manual' );
		wp_send_json_success( self::job_payload( VLM_Scanner::step( 5 ) ) );
	}

	public static function ajax_scan_step() {
		self::guard();
		wp_send_json_success( self::job_payload( VLM_Scanner::step( 8 ) ) );
	}

	public static function ajax_scan_cancel() {
		self::guard();
		VLM_Scanner::cancel();
		wp_send_json_success( self::job_payload( VLM_Scanner::get_job() ) );
	}

	private static function row_payload( $link_id, $extra = array() ) {
		$link = VLM_DB::get_link( $link_id );
		$out  = array_merge( $extra, array( 'counts' => VLM_DB::counts() ) );
		if ( ! $link || ! $link->occurrences ) {
			$out['removed'] = true;
			return $out;
		}
		$table = new VLM_List_Table();
		$table->_column_headers = array( $table->get_columns(), array(), array(), 'url' );
		ob_start();
		$table->single_row( $link );
		$out['row'] = ob_get_clean();
		return $out;
	}

	public static function ajax_fix() {
		self::guard();
		@set_time_limit( 300 ); // phpcs:ignore
		$link_id = isset( $_POST['link'] ) ? (int) $_POST['link'] : 0;
		$op      = isset( $_POST['op'] ) ? sanitize_key( $_POST['op'] ) : '';
		$inst    = isset( $_POST['instance'] ) ? (int) $_POST['instance'] : 0;
		$args    = array(
			'new_url'       => isset( $_POST['new_url'] ) ? trim( wp_unslash( $_POST['new_url'] ) ) : '', // phpcs:ignore
			'attachment_id' => isset( $_POST['attachment_id'] ) ? (int) $_POST['attachment_id'] : 0,
		);
		$r = VLM_Fixer::apply( $link_id, $op, $args, $inst );
		$msg = $r['ok']
			? sprintf( '%s: đã sửa %d chỗ trong %d nguồn dữ liệu.', VLM_Fixer::op_label( $op ), $r['occurrences'], $r['sources'] ) . ( VLM_Settings::get( 'auto_purge' ) ? ' Đã xoá cache trang.' : '' )
			: VLM_Fixer::op_label( $op ) . ': không có thay đổi nào.';
		$payload = self::row_payload( $link_id, array( 'ok' => $r['ok'], 'message' => $msg, 'details' => $r['messages'], 'batch' => $r['batch'] ) );
		wp_send_json_success( $payload );
	}

	public static function ajax_recheck() {
		self::guard();
		$link_id = isset( $_POST['link'] ) ? (int) $_POST['link'] : 0;
		$link    = VLM_DB::get_link( $link_id );
		if ( ! $link ) {
			wp_send_json_error( array( 'message' => 'Không tìm thấy link.' ) );
		}
		VLM_Checker::check_and_save( $link, VLM_Scanner::current_scan_id() );
		wp_send_json_success( self::row_payload( $link_id, array( 'ok' => true, 'message' => 'Đã kiểm tra lại.' ) ) );
	}

	public static function ajax_ignore() {
		global $wpdb;
		self::guard();
		$link_id = isset( $_POST['link'] ) ? (int) $_POST['link'] : 0;
		$val     = ! empty( $_POST['value'] ) ? 1 : 0;
		$wpdb->update( VLM_DB::links(), array( 'ignored' => $val ), array( 'id' => $link_id ) );
		wp_send_json_success( array( 'ok' => true, 'removed' => true, 'message' => $val ? 'Đã bỏ qua link (xem ở tab "Đã bỏ qua").' : 'Đã bỏ "bỏ qua".', 'counts' => VLM_DB::counts() ) );
	}

	public static function ajax_instances() {
		self::guard();
		$link = VLM_DB::get_link( isset( $_POST['link'] ) ? (int) $_POST['link'] : 0 );
		if ( ! $link ) {
			wp_send_json_error( array( 'message' => 'Không tìm thấy link.' ) );
		}
		wp_send_json_success( array( 'html' => VLM_List_Table::instances_html( $link ) ) );
	}

	public static function ajax_search() {
		self::guard();
		$q   = isset( $_POST['q'] ) ? sanitize_text_field( wp_unslash( $_POST['q'] ) ) : '';
		$out = array();
		if ( strlen( $q ) < 2 ) {
			wp_send_json_success( $out );
		}
		$posts = get_posts(
			array(
				's'                => $q,
				'post_type'        => array_values( array_diff( VLM_Settings::post_types(), array( 'bricks_template', 'wp_block' ) ) ),
				'post_status'      => 'publish',
				'posts_per_page'   => 12,
				'suppress_filters' => false,
			)
		);
		foreach ( $posts as $p ) {
			$pto   = get_post_type_object( $p->post_type );
			$out[] = array( 'title' => $p->post_title, 'url' => get_permalink( $p ), 'type' => $pto ? $pto->labels->singular_name : $p->post_type );
		}
		$terms = get_terms( array( 'taxonomy' => VLM_Sources::taxonomies(), 'search' => $q, 'number' => 8, 'hide_empty' => false ) );
		if ( ! is_wp_error( $terms ) ) {
			foreach ( $terms as $t ) {
				$tax   = get_taxonomy( $t->taxonomy );
				$link  = get_term_link( $t );
				if ( ! is_wp_error( $link ) ) {
					$out[] = array( 'title' => $t->name, 'url' => $link, 'type' => $tax ? $tax->labels->singular_name : $t->taxonomy );
				}
			}
		}
		wp_send_json_success( $out );
	}

	public static function ajax_undo_batch() {
		self::guard();
		@set_time_limit( 300 ); // phpcs:ignore
		$batch = isset( $_POST['batch'] ) ? sanitize_key( wp_unslash( $_POST['batch'] ) ) : '';
		$r     = VLM_Fixer::undo_batch( $batch );
		if ( $r['ok'] ) {
			// Shown after the page reloads.
			set_transient( 'vlm_notice_' . get_current_user_id(), array( 'text' => $r['message'], 'details' => array() ), 60 );
			wp_send_json_success( $r );
		}
		wp_send_json_error( $r );
	}

	public static function ajax_undo() {
		self::guard();
		@set_time_limit( 300 ); // phpcs:ignore
		$r = VLM_Fixer::undo( isset( $_POST['log'] ) ? (int) $_POST['log'] : 0 );
		if ( $r['ok'] ) {
			wp_send_json_success( $r );
		}
		wp_send_json_error( $r );
	}
}
