<?php
/**
 * Purges page caches after fixes.
 *
 * @package Strata
 */

namespace Strata\Fixes;

defined( 'ABSPATH' ) || exit;

/**
 * After a fix or an undo changed the site, visitors behind a page cache would keep seeing the old pages.
 * Strata purges every page cache it knows once, at the end of the request, however many fixes ran in it.
 * Each cache is called only when present and on its own, so one failing cache never stops the others.
 * The object cache is never flushed: that would empty it for every visitor.
 */
final class CachePurge {
	/** @var bool */
	private static $scheduled = false;

	/**
	 * Schedules one purge for the end of this request. Does nothing when the strata_purge_caches_after_fix
	 * filter returns false.
	 */
	public static function schedule(): void {
		/**
		 * Whether Strata purges page caches after a fix or an undo.
		 *
		 * @param bool $purge Default true.
		 */
		if ( self::$scheduled || ! apply_filters( 'strata_purge_caches_after_fix', true ) ) {
			return;
		}
		self::$scheduled = true;
		add_action( 'shutdown', array( self::class, 'run' ) );
	}

	/**
	 * Runs the scheduled purge, if one is scheduled.
	 */
	public static function run(): void {
		if ( ! self::$scheduled ) {
			return;
		}
		self::$scheduled = false;
		remove_action( 'shutdown', array( self::class, 'run' ) );
		// The purge runs at shutdown, after the response body was written: anything a cache plugin prints would corrupt it.
		$level = ob_get_level();
		ob_start();
		try {
			foreach ( self::purgers() as $purge ) {
				try {
					$purge();
				} catch ( \Throwable $e ) {
					continue; // A broken cache plugin never stops the others.
				}
			}
			try {
				/**
				 * Fires after Strata purged the page caches it knows, so other caches can purge too.
				 */
				do_action( 'strata_purge_caches' );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
		}
	}

	/**
	 * The page caches present on this site, as name => purge callable.
	 *
	 * @return array<string,callable>
	 */
	public static function purgers(): array {
		$list = array();
		if ( function_exists( 'rocket_clean_domain' ) ) {
			$list['wp-rocket'] = static function () {
				rocket_clean_domain();
			};
		}
		if ( has_action( 'litespeed_purge_all' ) ) {
			$list['litespeed'] = static function () {
				do_action( 'litespeed_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed's hook.
			};
		}
		if ( function_exists( 'w3tc_flush_all' ) ) {
			$list['w3-total-cache'] = static function () {
				w3tc_flush_all();
			};
		}
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			$list['wp-super-cache'] = static function () {
				wp_cache_clear_cache();
			};
		}
		if ( has_action( 'wpfc_clear_all_cache' ) ) {
			$list['wp-fastest-cache'] = static function () {
				do_action( 'wpfc_clear_all_cache' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WP Fastest Cache's hook.
			};
		}
		if ( function_exists( 'nitropack_purge' ) ) {
			$list['nitropack'] = static function () {
				nitropack_purge( null, null, 'Strata fix' );
			};
		}
		$wpe = array_filter( array( array( 'WpeCommon', 'purge_memcached' ), array( 'WpeCommon', 'purge_varnish_cache' ) ), 'is_callable' );
		if ( array() !== $wpe ) {
			$list['wp-engine'] = static function () use ( $wpe ) {
				foreach ( $wpe as $call ) {
					call_user_func( $call );
				}
			};
		}
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			$list['siteground'] = static function () {
				sg_cachepress_purge_cache();
			};
		}
		$kinsta = $GLOBALS['kinsta_cache'] ?? null;
		if ( is_object( $kinsta ) && isset( $kinsta->kinsta_cache_purge ) && is_object( $kinsta->kinsta_cache_purge ) && method_exists( $kinsta->kinsta_cache_purge, 'purge_complete_caches' ) ) {
			$list['kinsta'] = static function () use ( $kinsta ) {
				$kinsta->kinsta_cache_purge->purge_complete_caches();
			};
		}
		if ( has_action( 'breeze_clear_all_cache' ) ) {
			$list['breeze'] = static function () {
				do_action( 'breeze_clear_all_cache' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Breeze's hook.
			};
		}
		if ( has_action( 'wphb_clear_page_cache' ) ) {
			$list['hummingbird'] = static function () {
				do_action( 'wphb_clear_page_cache' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Hummingbird's hook.
			};
		}
		if ( is_callable( array( 'autoptimizeCache', 'clearall' ) ) ) {
			$list['autoptimize'] = static function () {
				call_user_func( array( 'autoptimizeCache', 'clearall' ) );
			};
		}
		/**
		 * The page caches Strata purges after a fix, as name => callable.
		 *
		 * @param array<string,callable> $list Purgers present on this site.
		 */
		return (array) apply_filters( 'strata_cache_purgers', $list );
	}
}
