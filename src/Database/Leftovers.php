<?php
/**
 * What removed plugins left in the database.
 *
 * @package Strata
 */

namespace Strata\Database;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- live reads of the site's own tables; values are prepared, names are checked.

/**
 * Reads the site as it is now, with no scan: the options, tables and scheduled events whose owner is a plugin
 * that is not installed, and the options that load on every request. Nothing here writes.
 *
 * Never listed: what WordPress owns, what Strata, Action Scheduler or Freemius own, and what an installed
 * plugin owns.
 */
class Leftovers {
	/** Starts of names that are Strata's own or its libraries', whatever the data file says. */
	const OURS = array( 'strata_', 'strata-', 'actionscheduler_', 'action_scheduler_', 'fs_' );

	/** Options read per query while looking for leftovers. */
	const CHUNK = 5000;

	/** The most options, tables or events one list answers with. */
	const MAX_ROWS = 2000;

	/** How many of the largest autoloaded options are shown. */
	const TOP_AUTOLOAD = 20;

	/** @var Owners */
	private $owners;

	/**
	 * @param Owners|null $owners Owner matcher; the site's own when null.
	 */
	public function __construct( ?Owners $owners = null ) {
		$this->owners = null === $owners ? new Owners( Owners::data(), self::installed() ) : $owners;
	}

	/**
	 * The matcher this reader uses.
	 */
	public function owners(): Owners {
		return $this->owners;
	}

	/**
	 * Folder names and text domains of every plugin that is installed, active or not, and of must-use plugins.
	 * A plugin kept in a renamed folder is still known by its text domain.
	 *
	 * @return string[]
	 */
	public static function installed(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$out = array();
		foreach ( array( get_plugins(), get_mu_plugins() ) as $plugins ) {
			foreach ( (array) $plugins as $file => $data ) {
				$folder = dirname( (string) $file );
				$out[]  = '.' === $folder ? basename( (string) $file, '.php' ) : $folder;
				if ( ! empty( $data['TextDomain'] ) ) {
					$out[] = (string) $data['TextDomain'];
				}
			}
		}
		// Must-use plugins kept in folders of their own (Bedrock and many hosts load them from there).
		if ( defined( 'WPMU_PLUGIN_DIR' ) && is_dir( WPMU_PLUGIN_DIR ) ) {
			foreach ( (array) glob( WPMU_PLUGIN_DIR . '/*', GLOB_ONLYDIR ) as $dir ) {
				$out[] = basename( (string) $dir );
			}
		}
		/**
		 * Filters the folder names of the plugins Strata treats as installed when it looks for database leftovers.
		 *
		 * @param string[] $folders Folder names and text domains.
		 */
		return array_values( array_unique( array_map( 'strval', (array) apply_filters( 'strata_database_installed', $out ) ) ) );
	}

	/**
	 * Whether a name is Strata's own or one of its libraries'.
	 *
	 * @param string $name Option, hook or table name without the prefix.
	 */
	public static function ours( string $name ): bool {
		foreach ( Owners::TRANSIENT_LEADS as $lead ) {
			if ( 0 === strpos( $name, $lead ) ) {
				$name = substr( $name, strlen( $lead ) );
				break;
			}
		}
		foreach ( self::OURS as $start ) {
			if ( 0 === strpos( $name, $start ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The options a plugin that is not installed left behind.
	 *
	 * The table is read name by name in chunks, so its size decides the time and not the memory: a row is a
	 * name, a length and a flag, never a value.
	 *
	 * @return array{items:array<int,array{name:string,owner:string,bytes:int,autoload:bool}>,total:int,bytes:int}
	 */
	public function options(): array {
		global $wpdb;
		$items = array();
		$total = 0;
		$bytes = 0;
		$last  = 0;
		do {
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT option_id, option_name, LENGTH(option_value) AS bytes, autoload FROM {$wpdb->options} WHERE option_id > %d ORDER BY option_id ASC LIMIT %d", $last, self::CHUNK ), ARRAY_A );
			foreach ( $rows as $row ) {
				$last  = (int) $row['option_id'];
				$name  = (string) $row['option_name'];
				$owner = self::ours( $name ) ? null : $this->owners->of_option( $name );
				if ( null === $owner || $owner['installed'] ) {
					continue;
				}
				++$total;
				$bytes += (int) $row['bytes'];
				if ( count( $items ) < self::MAX_ROWS ) {
					$items[] = array(
						'name'     => $name,
						'owner'    => $owner['name'],
						'bytes'    => (int) $row['bytes'],
						'autoload' => self::autoloads( (string) $row['autoload'] ),
					);
				}
			}
			$more = count( $rows ) === self::CHUNK;
		} while ( $more );
		usort(
			$items,
			static function ( $a, $b ) {
				return array( $a['owner'], $a['name'] ) <=> array( $b['owner'], $b['name'] );
			}
		);
		return array(
			'items' => $items,
			'total' => $total,
			'bytes' => $bytes,
		);
	}

	/**
	 * One option as options() would list it, or null when it is not a leftover now.
	 *
	 * @param string $name Option name.
	 * @return array{name:string,owner:string,bytes:int,autoload:bool}|null
	 */
	public function option( string $name ): ?array {
		global $wpdb;
		$owner = self::ours( $name ) ? null : $this->owners->of_option( $name );
		if ( null === $owner || $owner['installed'] ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT LENGTH(option_value) AS bytes, autoload FROM {$wpdb->options} WHERE option_name = %s", $name ), ARRAY_A );
		return is_array( $row ) ? array(
			'name'     => $name,
			'owner'    => $owner['name'],
			'bytes'    => (int) $row['bytes'],
			'autoload' => self::autoloads( (string) $row['autoload'] ),
		) : null;
	}

	/**
	 * Whether a stored autoload value means the option loads on every request.
	 *
	 * @param string $flag Stored value.
	 */
	public static function autoloads( string $flag ): bool {
		$on = function_exists( 'wp_autoload_values_to_autoload' ) ? wp_autoload_values_to_autoload() : array( 'yes' );
		return in_array( $flag, $on, true );
	}

	/**
	 * The tables of this site that no installed plugin and nothing of WordPress owns: left by a known plugin
	 * that is not installed, or of an owner Strata cannot tell.
	 *
	 * @return array<int,array{name:string,bare:string,owner:string,known:bool,rows:?int,bytes:?int}>
	 */
	public function tables(): array {
		global $wpdb;
		$prefix = $wpdb->prefix;
		$core   = array_flip( array_values( $wpdb->tables( 'all' ) ) );
		$sizes  = self::sizes();
		$out    = array();
		$all    = array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) ) );
		// Another WordPress in the same database whose prefix starts with this one (wp_ and wp_staging_): where
		// both its options and its posts table are found, everything under that longer prefix is that site's.
		$others = array();
		$names  = array_flip( $all );
		foreach ( $all as $table ) {
			if ( 'options' === substr( $table, -7 ) && strlen( $table ) > strlen( $prefix ) + 7 ) {
				$other = substr( $table, 0, -7 );
				if ( isset( $names[ $other . 'posts' ] ) ) {
					$others[] = $other;
				}
			}
		}
		foreach ( $all as $table ) {
			if ( isset( $core[ $table ] ) || 0 !== strpos( $table, $prefix ) || ! self::safe_name( $table ) ) {
				continue;
			}
			foreach ( $others as $other ) {
				if ( 0 === strpos( $table, $other ) ) {
					continue 2;
				}
			}
			$bare = substr( $table, strlen( $prefix ) );
			// On the main site of a network the prefix also starts the tables of every other site (wp_2_posts).
			if ( self::ours( $bare ) || ( is_multisite() && is_main_site() && 1 === preg_match( '/^\d+_/', $bare ) ) ) {
				continue;
			}
			$owner = $this->owners->of_table( $bare );
			if ( null !== $owner && $owner['installed'] ) {
				continue;
			}
			$out[] = array(
				'name'  => $table,
				'bare'  => $bare,
				'owner' => null === $owner ? '' : $owner['name'],
				'known' => null !== $owner,
				'rows'  => $sizes[ $table ]['rows'] ?? null,
				'bytes' => $sizes[ $table ]['bytes'] ?? null,
			);
			if ( count( $out ) >= self::MAX_ROWS ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Whether a table name is plain enough to be written into a statement: letters, digits and underscores.
	 *
	 * @param string $table Table name.
	 */
	public static function safe_name( string $table ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_]{1,64}$/', $table );
	}

	/**
	 * Rows and bytes per table, where the database says (MySQL and MariaDB). Empty where it does not.
	 *
	 * @return array<string,array{rows:int,bytes:int}>
	 */
	public static function sizes(): array {
		global $wpdb;
		$show   = $wpdb->hide_errors();
		$quiet  = $wpdb->suppress_errors( true );
		$rows   = $wpdb->get_results( 'SELECT TABLE_NAME AS name, TABLE_ROWS AS n, DATA_LENGTH + INDEX_LENGTH AS bytes FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()', ARRAY_A );
		$failed = '' !== (string) $wpdb->last_error;
		$wpdb->suppress_errors( $quiet );
		if ( $show ) {
			$wpdb->show_errors();
		}
		$out = array();
		if ( $failed ) {
			$wpdb->last_error = '';
			return $out;
		}
		foreach ( (array) $rows as $row ) {
			// A database that keeps no sizes (SQLite) answers with zeros: no size is not an empty table.
			if ( (int) $row['bytes'] <= 0 ) {
				continue;
			}
			$out[ (string) $row['name'] ] = array(
				'rows'  => (int) $row['n'],
				'bytes' => (int) $row['bytes'],
			);
		}
		return $out;
	}

	/**
	 * The scheduled hooks nothing listens to, whose owner is not installed or cannot be told.
	 *
	 * @return array<int,array{hook:string,owner:string,known:bool,events:int,next:int,schedule:string}>
	 */
	public function events(): array {
		$out = array();
		foreach ( (array) _get_cron_array() as $time => $hooks ) {
			foreach ( (array) $hooks as $hook => $events ) {
				$hook = (string) $hook;
				if ( self::ours( $hook ) || false !== has_action( $hook ) ) {
					continue;
				}
				$owner = $this->owners->of_hook( $hook );
				if ( null !== $owner && $owner['installed'] ) {
					continue;
				}
				if ( ! isset( $out[ $hook ] ) ) {
					$first        = is_array( $events ) ? reset( $events ) : array();
					$out[ $hook ] = array(
						'hook'     => $hook,
						'owner'    => null === $owner ? '' : $owner['name'],
						'known'    => null !== $owner,
						'events'   => 0,
						'next'     => (int) $time,
						'schedule' => is_array( $first ) ? (string) ( $first['schedule'] ?? '' ) : '',
					);
				}
				$out[ $hook ]['events'] += is_array( $events ) ? count( $events ) : 0;
				$out[ $hook ]['next']    = min( $out[ $hook ]['next'], (int) $time );
			}
		}
		ksort( $out );
		return array_slice( array_values( $out ), 0, self::MAX_ROWS );
	}

	/**
	 * The owner of an option no plugin of the data file writes, when its name says it: WordPress or Strata.
	 * Empty when the name does not say.
	 *
	 * @param string $name Option name.
	 */
	public static function house( string $name ): string {
		global $wpdb;
		if ( 0 === strpos( $name, 'strata_' ) || 0 === strpos( $name, '_transient_strata_' ) ) {
			return 'Strata';
		}
		$exact = array( 'rewrite_rules', 'cron', 'active_plugins', 'sidebars_widgets', 'siteurl', 'home', 'blogname', 'blogdescription', 'permalink_structure', 'stylesheet', 'template', 'wp_attachment_pages_enabled', 'recently_activated', 'uninstall_plugins', $wpdb->prefix . 'user_roles' );
		if ( in_array( $name, $exact, true ) ) {
			return 'WordPress';
		}
		foreach ( array( 'widget_', 'theme_mods_', '_transient_wp_', '_transient_timeout_wp_', '_site_transient_', '_transient_doing_cron', '_transient_global_styles', '_transient_dirsize' ) as $lead ) {
			if ( 0 === strpos( $name, $lead ) ) {
				return 'WordPress';
			}
		}
		return '';
	}

	/**
	 * What loads on every request: the number and size of autoloaded options, and the largest of them with
	 * their owners. An option can be stopped from autoloading when a known plugin owns it (`can_stop`).
	 *
	 * @return array{count:int,bytes:int,largest:array<int,array{name:string,owner:string,bytes:int,can_stop:bool}>}
	 */
	public function autoload(): array {
		global $wpdb;
		$on = function_exists( 'wp_autoload_values_to_autoload' ) ? wp_autoload_values_to_autoload() : array( 'yes' );
		$in = implode( ',', array_fill( 0, count( $on ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one placeholder per value.
		$sum = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, COALESCE( SUM( LENGTH( option_value ) ), 0 ) AS bytes FROM {$wpdb->options} WHERE autoload IN ($in)", $on ), ARRAY_A );
		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one placeholder per value.
		$top     = (array) $wpdb->get_results( $wpdb->prepare( "SELECT option_name, LENGTH( option_value ) AS bytes FROM {$wpdb->options} WHERE autoload IN ($in) ORDER BY bytes DESC, option_name ASC LIMIT %d", array_merge( $on, array( self::TOP_AUTOLOAD ) ) ), ARRAY_A );
		$largest = array();
		foreach ( $top as $row ) {
			$name      = (string) $row['option_name'];
			$owner     = self::ours( $name ) ? null : $this->owners->of_option( $name );
			$largest[] = array(
				'name'     => $name,
				'owner'    => null === $owner ? self::house( $name ) : $owner['name'],
				'bytes'    => (int) $row['bytes'],
				'can_stop' => null !== $owner,
			);
		}
		return array(
			'count'   => (int) ( $sum['n'] ?? 0 ),
			'bytes'   => (int) ( $sum['bytes'] ?? 0 ),
			'largest' => $largest,
		);
	}
}
