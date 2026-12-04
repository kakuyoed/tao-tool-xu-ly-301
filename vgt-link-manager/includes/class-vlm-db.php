<?php
/**
 * Database tables and low-level helpers.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VLM_DB {

	public static function links() {
		global $wpdb;
		return $wpdb->prefix . 'vlm_links';
	}

	public static function instances() {
		global $wpdb;
		return $wpdb->prefix . 'vlm_instances';
	}

	public static function log() {
		global $wpdb;
		return $wpdb->prefix . 'vlm_log';
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$links   = self::links();
		$inst    = self::instances();
		$log     = self::log();

		dbDelta(
			"CREATE TABLE {$links} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  url_hash char(32) NOT NULL,
  url text NOT NULL,
  kind varchar(20) NOT NULL DEFAULT 'internal',
  fix_url text NULL,
  status_code smallint(6) NOT NULL DEFAULT 0,
  status_class varchar(20) NOT NULL DEFAULT 'pending',
  final_url text NULL,
  final_code smallint(6) NOT NULL DEFAULT 0,
  chain text NULL,
  check_source varchar(20) NOT NULL DEFAULT '',
  check_note varchar(255) NOT NULL DEFAULT '',
  checked_at datetime NULL,
  checked_scan int(11) NOT NULL DEFAULT 0,
  has_a tinyint(1) NOT NULL DEFAULT 0,
  has_img tinyint(1) NOT NULL DEFAULT 0,
  occurrences int(11) NOT NULL DEFAULT 0,
  ignored tinyint(1) NOT NULL DEFAULT 0,
  notified tinyint(1) NOT NULL DEFAULT 0,
  first_seen datetime NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY url_hash (url_hash),
  KEY status_class (status_class)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$inst} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  link_id bigint(20) unsigned NOT NULL,
  source_type varchar(20) NOT NULL,
  source_id bigint(20) unsigned NOT NULL,
  object_id bigint(20) unsigned NOT NULL DEFAULT 0,
  field varchar(191) NOT NULL DEFAULT '',
  raw_url text NOT NULL,
  tag varchar(10) NOT NULL DEFAULT 'a',
  anchor varchar(255) NOT NULL DEFAULT '',
  hidden tinyint(1) NOT NULL DEFAULT 0,
  scan_id int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY link_id (link_id),
  KEY source (source_type,source_id),
  KEY scan_id (scan_id)
) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$log} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created_at datetime NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  batch_id varchar(40) NOT NULL DEFAULT '',
  action varchar(30) NOT NULL,
  link_url text NULL,
  new_url text NULL,
  source_type varchar(20) NOT NULL,
  source_id bigint(20) unsigned NOT NULL,
  object_id bigint(20) unsigned NOT NULL DEFAULT 0,
  field varchar(191) NOT NULL DEFAULT '',
  source_label varchar(255) NOT NULL DEFAULT '',
  occurrences int(11) NOT NULL DEFAULT 0,
  old_value longtext NULL,
  new_value longtext NULL,
  undone tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY created_at (created_at),
  KEY batch_id (batch_id)
) {$charset};"
		);

		update_option( 'vlm_db_version', VLM_DB_VERSION );
	}

	public static function uninstall() {
		global $wpdb;
		foreach ( array( self::links(), self::instances(), self::log() ) as $t ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$t}" ); // phpcs:ignore
		}
		foreach ( array( 'vlm_db_version', 'vlm_settings', 'vlm_job', 'vlm_last_scan', 'vlm_scan_counter' ) as $o ) {
			delete_option( $o );
		}
	}

	/**
	 * Get or create a link row for a parsed URL. Returns link id.
	 *
	 * @param array $parsed Result of VLM_URL::parse().
	 */
	public static function get_or_create_link( array $parsed ) {
		global $wpdb;
		$hash  = md5( $parsed['key'] );
		$table = self::links();
		$id    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE url_hash = %s", $hash ) ); // phpcs:ignore
		if ( ! $id ) {
			$wpdb->insert(
				$table,
				array(
					'url_hash'     => $hash,
					'url'          => $parsed['key'],
					'kind'         => $parsed['kind'],
					'fix_url'      => $parsed['fixed'],
					'status_class' => 'malformed' === $parsed['kind'] ? 'malformed' : 'pending',
					'first_seen'   => current_time( 'mysql' ),
				)
			);
			$id = (int) $wpdb->insert_id;
		}
		return $id;
	}

	public static function get_link( $id ) {
		global $wpdb;
		$table = self::links();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore
	}

	public static function get_instances( $link_id ) {
		global $wpdb;
		$table = self::instances();
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE link_id = %d ORDER BY source_type, object_id, id", $link_id ) ); // phpcs:ignore
	}

	public static function get_instance( $id ) {
		global $wpdb;
		$table = self::instances();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore
	}

	/**
	 * Recompute occurrences / has_a / has_img for given links (or all when empty).
	 */
	public static function refresh_link_counts( array $link_ids = array() ) {
		global $wpdb;
		$links = self::links();
		$inst  = self::instances();
		$where = '';
		if ( $link_ids ) {
			$where = ' WHERE l.id IN (' . implode( ',', array_map( 'intval', $link_ids ) ) . ')';
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			"UPDATE {$links} l LEFT JOIN (
				SELECT link_id, COUNT(*) c, MAX(tag <> 'img') a, MAX(tag = 'img') i
				FROM {$inst} GROUP BY link_id
			) x ON x.link_id = l.id
			SET l.occurrences = COALESCE(x.c, 0), l.has_a = COALESCE(x.a, 0), l.has_img = COALESCE(x.i, 0){$where}"
		);
	}

	/**
	 * Delete links that no longer appear anywhere — except those a not-yet-undone change
	 * replaced, so an undo shows them again instantly with their known status.
	 */
	public static function delete_orphan_links() {
		global $wpdb;
		$links = self::links();
		$log   = self::log();
		$wpdb->query( "DELETE l FROM {$links} l WHERE l.occurrences = 0 AND NOT EXISTS (SELECT 1 FROM {$log} g WHERE g.undone = 0 AND g.link_url = l.url)" ); // phpcs:ignore
	}

	public static function counts() {
		global $wpdb;
		$links = self::links();
		$rows  = $wpdb->get_results( "SELECT status_class, COUNT(*) c, SUM(occurrences) o FROM {$links} WHERE ignored = 0 AND occurrences > 0 GROUP BY status_class" ); // phpcs:ignore
		$out   = array(
			'all'          => 0,
			'ok'           => 0,
			'redirect'     => 0,
			'broken'       => 0,
			'server_error' => 0,
			'error'        => 0,
			'malformed'    => 0,
			'pending'      => 0,
			'ignored'      => 0,
			'occurrences'  => 0,
		);
		foreach ( $rows as $r ) {
			$out[ $r->status_class ] = (int) $r->c;
			$out['all']             += (int) $r->c;
			$out['occurrences']     += (int) $r->o;
		}
		$out['ignored'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$links} WHERE ignored = 1 AND occurrences > 0" ); // phpcs:ignore
		return $out;
	}
}
