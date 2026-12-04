<?php
/**
 * Page-cache purge after the plugin writes to the database.
 *
 * Fixes are written directly to the database, so cache plugins are not told that a page
 * changed. This class tells them: for a post it fires the same "post updated" signal a
 * normal save fires (Jetpack Boost listens to transition_post_status) and calls the purge
 * API of common cache plugins; for site-wide sources (menu, Bricks header/footer template,
 * category description, Autolinks rule) it clears the whole page cache.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VLM_Cache {

	private static $purged_posts = array();
	private static $purged_all   = false;

	/**
	 * @param string $type      Source type.
	 * @param int    $source_id Source id.
	 * @param int    $post_id   Post id for post / postmeta sources (0 otherwise).
	 */
	public static function after_write( $type, $source_id, $post_id = 0 ) {
		if ( ! VLM_Settings::get( 'auto_purge' ) ) {
			return;
		}
		if ( 'post' === $type ) {
			$post_id = (int) $source_id;
		}
		if ( 'menu' === $type ) {
			$post_id = (int) $source_id;
		}

		if ( in_array( $type, array( 'term', 'termmeta', 'autolinks' ), true ) ) {
			self::purge_all();
			return;
		}

		$post = $post_id ? get_post( $post_id ) : null;
		if ( ! $post ) {
			return;
		}
		// Menus and Bricks templates (header/footer) appear on every page.
		if ( in_array( $post->post_type, array( 'nav_menu_item', 'bricks_template', 'wp_block', 'wp_template', 'wp_template_part' ), true ) ) {
			self::purge_all();
			return;
		}
		self::purge_post( $post );
	}

	public static function purge_post( WP_Post $post ) {
		$id = (int) $post->ID;
		if ( isset( self::$purged_posts[ $id ] ) ) {
			return;
		}
		self::$purged_posts[ $id ] = true;

		// Mark the post as updated, like a normal save does (sitemaps, "last modified").
		global $wpdb;
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_modified'     => current_time( 'mysql' ),
				'post_modified_gmt' => current_time( 'mysql', true ),
			),
			array( 'ID' => $id )
		);
		clean_post_cache( $id );
		$post = get_post( $id );

		if ( 'publish' === $post->post_status ) {
			// Same signal wp_update_post() sends for an update of a published post.
			// Jetpack Boost, and many cache plugins, purge the post (and front page, its terms) on it.
			do_action( 'transition_post_status', 'publish', 'publish', $post ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		}

		// Direct purge APIs of common cache plugins.
		do_action( 'litespeed_purge_post', $id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		do_action( 'wphb_clear_page_cache', $id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		if ( function_exists( 'rocket_clean_post' ) ) {
			rocket_clean_post( $id );
		}
		if ( function_exists( 'w3tc_flush_post' ) ) {
			w3tc_flush_post( $id );
		}
		if ( function_exists( 'wp_cache_post_change' ) ) {
			wp_cache_post_change( $id );
		}
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache( get_permalink( $id ) );
		}
		if ( isset( $GLOBALS['wp_fastest_cache'] ) && method_exists( $GLOBALS['wp_fastest_cache'], 'singleDeleteCache' ) ) {
			$GLOBALS['wp_fastest_cache']->singleDeleteCache( false, $id );
		}
		do_action( 'vlm_purge_post', $id );
	}

	public static function purge_all() {
		if ( self::$purged_all ) {
			return;
		}
		self::$purged_all = true;

		$boost = 'Automattic\\Jetpack_Boost\\Modules\\Optimizations\\Page_Cache\\Pre_WordPress\\Boost_Cache';
		if ( class_exists( $boost ) ) {
			try {
				$cache = new $boost();
				if ( method_exists( $cache, 'rebuild_all' ) ) {
					$cache->rebuild_all();
				}
			} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
				// Boost internals changed — ignore, the manual "clear cache" note still applies.
			}
		}
		do_action( 'litespeed_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		do_action( 'wphb_clear_page_cache' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
		}
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
		}
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache();
		}
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache();
		}
		if ( isset( $GLOBALS['wp_fastest_cache'] ) && method_exists( $GLOBALS['wp_fastest_cache'], 'deleteCache' ) ) {
			$GLOBALS['wp_fastest_cache']->deleteCache( true );
		}
		do_action( 'vlm_purge_all' );
	}
}
