<?php
/**
 * Installs, upgrades and removes Strata data.
 *
 * @package Strata
 */

namespace Strata\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Table lifecycle.
 */
final class Installer {
	/** Transients stored under a generated name, removed by prefix. */
	const TRANSIENT_PREFIXES = array( 'strata_sugg_', 'strata_deprecated_', 'strata_media_index2_', 'strata_media_summary2_' );

	const OPTIONS = array( 'strata_pro_history_to', 'strata_db_cleanup', 'strata_db_cleanup_status', 'strata_settings', 'strata_db_version', 'strata_ignored_findings', 'strata_intentional_findings', 'strata_wrong_findings', 'strata_has_redirects', 'strata_inflight', 'strata_alert_status', 'strata_schedule_status', 'strata_prune_due', 'strata_scan_open', 'strata_scan_start', 'strata_upgrading', 'strata_404_pruned_at', 'strata_crawl_pace', 'strata_image_queue', 'strata_image_queue_lock', 'strata_library_keys' );

	/** Options and the transient kept once for the whole network (plain options and a plain transient on a single site). */
	const NETWORK_OPTIONS   = array( 'strata_sites', 'strata_sites_missing' );
	const NETWORK_TRANSIENT = 'strata_site_sweep';

	/**
	 * Creates or updates tables.
	 */
	public static function install(): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		foreach ( Schema::sql() as $sql ) {
			dbDelta( $sql );
		}
		self::default_scan_sources();
		// The mark the visitor 404 log counts its pruning from. Stored from the start, and loaded with the other
		// options, so the first new 404 does not ask the database for an option that is not there. add_option()
		// leaves a value that exists as it is, so an upgrade does not start the count again.
		add_option( 'strata_404_pruned_at', 0, '', true );
		update_option( 'strata_db_version', Schema::VERSION, false );
	}

	/**
	 * Gives scans that predate the sources column an empty map instead of an empty string or NULL.
	 */
	private static function default_scan_sources(): void {
		global $wpdb;
		$scans = Schema::table( 'scans' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "UPDATE $scans SET sources = '{}' WHERE sources = '' OR sources IS NULL" );
	}

	/** Option that marks an upgrade in progress; its value is the time it was taken. */
	const LOCK = 'strata_upgrading';

	/** Seconds after which a lock is treated as left behind by a request that died. */
	const LOCK_TTL = 600;

	/**
	 * Upgrades only in admin, cron, WP-CLI or a REST request, never on a front-end page view.
	 * The front end only reads the redirects and hits_404 tables, unchanged since schema 3, so
	 * it copes with an older schema until the next admin, cron or REST request upgrades it.
	 */
	public static function upgrade_on_request(): void {
		$cli  = defined( 'WP_CLI' ) && WP_CLI;
		$rest = defined( 'REST_REQUEST' ) && REST_REQUEST;
		if ( is_admin() || wp_doing_cron() || $cli || $rest ) {
			self::maybe_upgrade();
		}
	}

	/**
	 * Installs when the stored schema version differs, holding the strata_upgrading lock so two
	 * requests never upgrade at once.
	 */
	public static function maybe_upgrade(): void {
		if ( Schema::VERSION === (string) get_option( 'strata_db_version', '' ) ) {
			return;
		}
		if ( ! self::take_lock() ) {
			return;
		}
		try {
			// Read again: the request that held the lock before may have just finished.
			wp_cache_delete( 'strata_db_version', 'options' );
			$from = (string) get_option( 'strata_db_version', '' );
			if ( Schema::VERSION !== $from ) {
				self::before_upgrade( $from );
				self::install();
			}
		} finally {
			self::release_lock();
		}
	}

	/**
	 * What this request wrote into the lock: when it took it, then a number of its own, so that it releases
	 * only its own lock.
	 *
	 * @var string
	 */
	private static $lock = '';

	/**
	 * Gives the lock back, unless another request took it over meanwhile (this one ran past LOCK_TTL).
	 */
	private static function release_lock(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete(
			$wpdb->options,
			array(
				'option_name'  => self::LOCK,
				'option_value' => self::$lock,
			)
		);
		self::forget_lock();
	}

	/**
	 * Has the next read of the lock come from the database.
	 */
	private static function forget_lock(): void {
		wp_cache_delete( self::LOCK, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
	}

	/**
	 * Writes the lock only where there is none: one statement the database decides, so of two requests that
	 * both found no lock one writes it. (add_option() looks first and then writes with an upsert, which lets
	 * the second of two such requests change the first one's lock and count that as its own.)
	 *
	 * @param string $value What to write.
	 */
	private static function write_lock( string $value ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$written = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::LOCK, $value ) );
		self::forget_lock();
		return 1 === $written;
	}

	/**
	 * Takes the upgrade lock. A lock older than LOCK_TTL is taken over with a compare-and-set,
	 * so only one of several requests that find it stale wins.
	 */
	private static function take_lock(): bool {
		global $wpdb;
		$now        = time();
		self::$lock = $now . '.' . wp_rand( 100000, 999999 );
		if ( self::write_lock( self::$lock ) ) {
			return true;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::LOCK ) );
		if ( null === $held ) {
			// Released between the two calls.
			return self::write_lock( self::$lock );
		}
		if ( $now - (int) $held < self::LOCK_TTL ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$won = $wpdb->update(
			$wpdb->options,
			array( 'option_value' => self::$lock ),
			array(
				'option_name'  => self::LOCK,
				'option_value' => $held,
			)
		);
		self::forget_lock();
		return 1 === $won;
	}

	/**
	 * Data fixes that must run before dbDelta applies a new schema.
	 *
	 * @param string $from Installed schema version ('' on a fresh install).
	 */
	private static function before_upgrade( string $from ): void {
		global $wpdb;
		if ( '' !== $from && (int) $from < 8 ) {
			$findings = Schema::table( 'findings' );
			if ( self::table_exists( $findings ) ) {
				// Duplicates from a finalize step that ran again after the host killed it: keep one row per
				// (scan, fingerprint), an open one when there is one, so the unique key can be added.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->query( "DELETE FROM $findings WHERE id NOT IN (SELECT keep FROM (SELECT COALESCE(MIN(CASE WHEN status = 'open' THEN id END), MIN(id)) AS keep FROM $findings GROUP BY scan_id, fingerprint) t)" );
				$wpdb->last_error = '';
			}
		}
		if ( '' !== $from && (int) $from < 7 ) {
			$scans = Schema::table( 'scans' );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			// Added nullable first: some engines cannot add a NOT NULL column without a default to a table that has rows.
			if ( self::table_exists( $scans ) && ! $wpdb->get_var( "SHOW COLUMNS FROM $scans LIKE 'sources'" ) ) {
				$wpdb->query( "ALTER TABLE $scans ADD COLUMN sources longtext NULL" );
				$wpdb->query( "UPDATE $scans SET sources = '{}' WHERE sources IS NULL" );
				// dbDelta does not change nullability, so match the fresh schema here. SQLite cannot MODIFY and its engine handles the column itself.
				if ( ! defined( 'SQLITE_DB_DROPIN_VERSION' ) ) {
					$wpdb->query( "ALTER TABLE $scans MODIFY sources longtext NOT NULL" );
				}
			}
			$wpdb->last_error = '';
			// phpcs:enable
		}
		if ( '' !== $from && (int) $from < 6 ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$assets   = Schema::table( 'assets' );
			$usages   = Schema::table( 'usages' );
			$findings = Schema::table( 'findings' );
			if ( self::table_exists( $assets ) ) {
				// Duplicates from retried batches: keep the lowest id of each (scan, hash) and point
				// usages and findings at it. hash is binary-safe; asset_key is not on MySQL.
				$dupes = $wpdb->get_results( "SELECT a.id, k.keep FROM $assets a JOIN (SELECT MIN(id) AS keep, scan_id, hash FROM $assets GROUP BY scan_id, hash HAVING COUNT(*) > 1) k ON k.scan_id = a.scan_id AND k.hash = a.hash WHERE a.id <> k.keep", ARRAY_A );
				foreach ( (array) $dupes as $d ) {
					$wpdb->update( $usages, array( 'asset_id' => (int) $d['keep'] ), array( 'asset_id' => (int) $d['id'] ) );
					if ( self::table_exists( $findings ) ) {
						$wpdb->update( $findings, array( 'asset_id' => (int) $d['keep'] ), array( 'asset_id' => (int) $d['id'] ) );
					}
					$wpdb->delete( $assets, array( 'id' => (int) $d['id'] ) );
				}
				// Schema 5 (never released) made scan_kind_key unique; it is a plain lookup index again.
				if ( self::index_is_unique( $assets, 'scan_kind_key' ) ) {
					$wpdb->query( "DROP INDEX scan_kind_key ON $assets" );
				}
			}
			if ( self::table_exists( $usages ) ) {
				if ( ! $wpdb->get_var( "SHOW COLUMNS FROM $usages LIKE 'ctx_hash'" ) ) {
					$wpdb->query( "ALTER TABLE $usages ADD COLUMN ctx_hash char(32) NOT NULL DEFAULT ''" );
				}
				$wpdb->query( "UPDATE $usages SET ctx_hash = MD5(context) WHERE ctx_hash = ''" );
				// Keep the lowest id of each identical use. The derived table keeps MySQL happy about reading the target table.
				$wpdb->query( "DELETE FROM $usages WHERE id NOT IN (SELECT keep FROM (SELECT MIN(id) AS keep FROM $usages GROUP BY scan_id, asset_id, object_type, object_id, ctx_hash) t)" );
			}
			$wpdb->last_error = '';
			// phpcs:enable
		}
	}

	/**
	 * Whether an index exists and is unique.
	 *
	 * @param string $table Full table name.
	 * @param string $name  Index name.
	 */
	private static function index_is_unique( string $table, string $name ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( (array) $wpdb->get_results( "SHOW INDEX FROM $table", ARRAY_A ) as $row ) {
			if ( ( $row['Key_name'] ?? '' ) === $name ) {
				return '0' === (string) ( $row['Non_unique'] ?? '1' );
			}
		}
		return false;
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Full table name.
	 */
	private static function table_exists( string $table ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
	}

	/**
	 * Drops tables, options, transients and scheduled jobs, on every site of a network.
	 */
	public static function uninstall(): void {
		if ( is_multisite() ) {
			$ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);
			self::uninstall_sites( array_map( 'intval', (array) $ids ), 'switch_to_blog', 'restore_current_blog' );
		} else {
			self::uninstall_site();
		}
		self::uninstall_network();
	}

	/**
	 * Removes what is stored once for the whole network, after every site is done.
	 */
	private static function uninstall_network(): void {
		foreach ( self::NETWORK_OPTIONS as $option ) {
			delete_site_option( $option );
		}
		delete_site_transient( self::NETWORK_TRANSIENT );
	}

	/**
	 * Runs the per-site uninstall for each site, switching to it first and always switching back.
	 * A site that fails does not stop the others.
	 *
	 * @param int[]    $site_ids Site ids.
	 * @param callable $to_site  Switches to a site id (switch_to_blog).
	 * @param callable $back     Switches back (restore_current_blog).
	 */
	public static function uninstall_sites( array $site_ids, callable $to_site, callable $back ): void {
		foreach ( $site_ids as $id ) {
			try {
				call_user_func( $to_site, (int) $id );
				self::uninstall_site();
			} catch ( \Throwable $e ) {
				unset( $e );
			} finally {
				call_user_func( $back );
			}
		}
	}

	/**
	 * Drops the current site's tables, options, transients and scheduled jobs.
	 */
	private static function uninstall_site(): void {
		global $wpdb;
		// The tables the database trash holds go with the trash that could have put them back.
		\Strata\Database\Bin::drop_renamed();
		foreach ( Schema::TABLES as $short ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Schema::table( $short ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		}
		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
		// One lock row per scan a batch died in: strata_scan_lock_<id>.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'strata_scan_lock_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		// One row per fix a request died in: strata_fix_written_<action id>.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( \Strata\Repository\ActionRepository::WRITTEN_PREFIX ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		delete_transient( 'strata_redirect_candidates' );
		delete_transient( 'strata_revived' );
		foreach ( self::TRANSIENT_PREFIXES as $prefix ) {
			foreach ( array( '_transient_', '_transient_timeout_' ) as $kind ) {
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $kind . $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			}
		}
		// The deprecated-functions transient is keyed by WordPress version; an external object cache holds it outside wp_options.
		delete_transient( 'strata_deprecated_' . md5( (string) get_bloginfo( 'version' ) ) );
		delete_post_meta_by_key( '_strata_duplicate_of' );
		delete_post_meta_by_key( \Strata\Adapters\Code\WPCodeAdapter::HELD ); // What WPCode listed for a snippet switched off while WPCode was off.
		delete_post_meta_by_key( \Strata\Fixes\Fixers\SetAltTextFixer::LEFT ); // The pages left mark of half done alt text.
		wp_cache_delete( 'alloptions', 'options' );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), 'strata' );
		}
		wp_clear_scheduled_hook( 'strata_prune' );
		wp_clear_scheduled_hook( 'strata_watchdog' );
		wp_clear_scheduled_hook( 'strata_db_cleanup' );
	}

	/**
	 * Adds this site's Strata tables to the list WordPress drops when a subsite is deleted.
	 *
	 * @param string[] $tables Tables.
	 * @param int      $blog_id Site being deleted.
	 * @return string[]
	 */
	public static function drop_tables( $tables, $blog_id = 0 ): array {
		global $wpdb;
		// Same rule as wpdb::get_blog_prefix() on a network: the main site uses the base prefix.
		$prefix = $blog_id > 1 ? $wpdb->base_prefix . (int) $blog_id . '_' : $wpdb->base_prefix;
		foreach ( Schema::TABLES as $short ) {
			$tables[] = $prefix . 'strata_' . $short;
		}
		return (array) $tables;
	}
}
