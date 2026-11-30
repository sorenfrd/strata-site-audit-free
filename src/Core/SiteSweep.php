<?php
/**
 * Drops the tables of network sites that were deleted while Strata was not active.
 *
 * @package Strata
 */

namespace Strata\Core;

defined( 'ABSPATH' ) || exit;

/**
 * On a multisite network every site Strata loads on is recorded in the network option
 * strata_sites. At most once a day, recorded sites are checked. A site found missing is only
 * marked (strata_sites_missing keeps when it was first missed); one still missing on a sweep a
 * day or more later has its Strata tables dropped and leaves the list. A sweep that hits a
 * database error changes nothing. WordPress drops them itself through wpmu_drop_tables when
 * Strata is active as a site is deleted; this catches the sites deleted while it was not.
 */
final class SiteSweep {
	const OPTION    = 'strata_sites';
	const TRANSIENT = 'strata_site_sweep';
	const MISSING   = 'strata_sites_missing';

	/** @var callable(): bool */
	private $is_multisite;

	/** @var callable(int): bool */
	private $site_exists;

	/** @var callable(int): void */
	private $drop_tables;

	/**
	 * Constructor. The seams default to WordPress.
	 *
	 * @param callable|null $is_multisite Whether this is a network.
	 * @param callable|null $site_exists  Whether a blog id is still a site.
	 * @param callable|null $drop_tables  Drops the Strata tables of a blog id.
	 */
	public function __construct( ?callable $is_multisite = null, ?callable $site_exists = null, ?callable $drop_tables = null ) {
		$this->is_multisite = null === $is_multisite ? 'is_multisite' : $is_multisite;
		$this->site_exists  = null === $site_exists ? array( self::class, 'site_exists' ) : $site_exists;
		$this->drop_tables  = null === $drop_tables ? array( self::class, 'drop_site_tables' ) : $drop_tables;
	}

	/**
	 * The admin_init callback.
	 */
	public static function on_admin_init(): void {
		( new self() )->run();
	}

	/**
	 * Records this site, then sweeps when the daily sweep is due.
	 */
	public function run(): void {
		if ( ! call_user_func( $this->is_multisite ) ) {
			return;
		}
		$this->record( get_current_blog_id() );
		if ( false !== get_site_transient( self::TRANSIENT ) ) {
			return;
		}
		set_site_transient( self::TRANSIENT, time(), DAY_IN_SECONDS );
		$this->sweep();
	}

	/**
	 * Adds a blog id to the list when it is missing.
	 *
	 * @param int $blog_id Blog id.
	 */
	private function record( int $blog_id ): void {
		$sites = $this->sites();
		if ( ! in_array( $blog_id, $sites, true ) ) {
			$sites[] = $blog_id;
			update_site_option( self::OPTION, $sites );
		}
	}

	/**
	 * Marks recorded sites that are missing, and drops the tables of those missing on two sweeps at least a
	 * day apart. The main site is never dropped.
	 */
	private function sweep(): void {
		global $wpdb;
		$sites   = $this->sites();
		$missing = array_map( 'intval', (array) get_site_option( self::MISSING, array() ) );
		$main    = (int) get_main_site_id();
		$keep    = array();
		$drop    = array();
		foreach ( $sites as $id ) {
			if ( $id === $main ) {
				$keep[] = $id;
				unset( $missing[ $id ] );
				continue;
			}
			$exists = call_user_func( $this->site_exists, $id );
			if ( '' !== (string) $wpdb->last_error ) {
				return; // The answer cannot be trusted: change nothing.
			}
			if ( $exists ) {
				$keep[] = $id;
				unset( $missing[ $id ] );
				continue;
			}
			if ( ! isset( $missing[ $id ] ) ) {
				$missing[ $id ] = time();
				$keep[]         = $id;
			} elseif ( time() - $missing[ $id ] >= DAY_IN_SECONDS ) {
				$drop[] = $id;
				unset( $missing[ $id ] );
			} else {
				$keep[] = $id;
			}
		}
		foreach ( $drop as $id ) {
			call_user_func( $this->drop_tables, $id );
		}
		update_site_option( self::MISSING, $missing );
		if ( $keep !== $sites ) {
			update_site_option( self::OPTION, $keep );
		}
	}

	/**
	 * Recorded blog ids.
	 *
	 * @return int[]
	 */
	private function sites(): array {
		return array_values( array_unique( array_map( 'intval', (array) get_site_option( self::OPTION, array() ) ) ) );
	}

	/**
	 * Whether a blog id is still a site of the network.
	 *
	 * @param int $blog_id Blog id.
	 */
	public static function site_exists( int $blog_id ): bool {
		return null !== get_site( $blog_id );
	}

	/**
	 * Drops the Strata tables of a blog id, named the way WordPress names them when it deletes a site.
	 *
	 * @param int $blog_id Blog id, never the main site.
	 */
	public static function drop_site_tables( int $blog_id ): void {
		global $wpdb;
		if ( $blog_id < 1 || (int) get_main_site_id() === $blog_id ) {
			return;
		}
		foreach ( Installer::drop_tables( array(), $blog_id ) as $table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		}
	}
}
