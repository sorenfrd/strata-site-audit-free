<?php
/**
 * Which plugin an option, a table or a scheduled hook belongs to.
 *
 * @package Strata
 */

namespace Strata\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Names in the database are matched to plugins by how they start. What well known plugins write is listed in
 * data/database-owners.json; a plugin the file does not know still owns a table or a hook that starts with its
 * folder name. Whether the plugin is installed decides if what it wrote is left over: a folder of one of its
 * slugs is there, active or not.
 *
 * Plain class: the list and the installed folders are given to it.
 */
final class Owners {
	/** Leads WordPress puts before the name a plugin gave a transient. */
	const TRANSIENT_LEADS = array( '_site_transient_timeout_', '_site_transient_', '_transient_timeout_', '_transient_' );

	/** The shortest folder name that is used as the start of a table or hook name. */
	const MIN_FOLDER = 5;

	/**
	 * Plugins from the data file.
	 *
	 * @var array<int, array{name:string, slugs:string[], options:string[], tables:string[], cron:string[], logs:string[]}>
	 */
	private $plugins;

	/**
	 * Folder names (and text domains) of the plugins that are installed, as keys.
	 *
	 * @var array<string, true>
	 */
	private $installed;

	/**
	 * @param array<int, array<string, mixed>> $plugins   Plugins, as data() returns them.
	 * @param string[]                         $installed Folder names and text domains of installed plugins.
	 */
	public function __construct( array $plugins, array $installed ) {
		$this->plugins   = $plugins;
		$this->installed = array_fill_keys( array_map( 'strval', $installed ), true );
	}

	/**
	 * The plugins of the data file.
	 *
	 * @return array<int, array{name:string, slugs:string[], options:string[], tables:string[], cron:string[], logs:string[]}>
	 */
	public static function data(): array {
		static $plugins = null;
		if ( null === $plugins ) {
			$json    = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/data/database-owners.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a file of the plugin itself.
			$plugins = array();
			foreach ( (array) ( $json['plugins'] ?? array() ) as $p ) {
				$plugins[] = array(
					'name'    => (string) ( $p['name'] ?? '' ),
					'slugs'   => array_map( 'strval', (array) ( $p['slugs'] ?? array() ) ),
					'options' => array_map( 'strval', (array) ( $p['options'] ?? array() ) ),
					'tables'  => array_map( 'strval', (array) ( $p['tables'] ?? array() ) ),
					'cron'    => array_map( 'strval', (array) ( $p['cron'] ?? array() ) ),
					'logs'    => array_map( 'strval', (array) ( $p['logs'] ?? array() ) ),
				);
			}
		}
		return $plugins;
	}

	/**
	 * The owner of an option, or null when no known plugin writes names that start like it. A transient is
	 * matched by the name the plugin gave it.
	 *
	 * @param string $name Option name.
	 * @return array{name:string, installed:bool, known:bool}|null
	 */
	public function of_option( string $name ): ?array {
		foreach ( self::TRANSIENT_LEADS as $lead ) {
			if ( 0 === strpos( $name, $lead ) ) {
				$name = substr( $name, strlen( $lead ) );
				break;
			}
		}
		return $this->settle( $this->known( 'options', $name ), $name, false );
	}

	/**
	 * A plugin of the data file that is not installed loses the name to an installed plugin whose folder the
	 * name starts with (`duplicator-pro` owns `duplicator_pro_entities`, whatever the entry of Duplicator says).
	 * A name nobody of the data file writes is the folder's when $alone allows it.
	 *
	 * @param array{name:string, installed:bool, known:bool}|null $known Owner by the data file.
	 * @param string                                              $name  Name.
	 * @param bool                                                $alone Whether a folder alone may own the name.
	 * @return array{name:string, installed:bool, known:bool}|null
	 */
	private function settle( ?array $known, string $name, bool $alone ): ?array {
		if ( null !== $known && $known['installed'] ) {
			return $known;
		}
		$folder = $this->by_folder( $name );
		if ( null === $known ) {
			return $alone ? $folder : null;
		}
		return null === $folder ? $known : array(
			'name'      => $known['name'],
			'installed' => true,
			'known'     => true,
		);
	}

	/**
	 * The owner of a table, by its name without the site's prefix.
	 *
	 * @param string $bare Table name without the prefix.
	 * @return array{name:string, installed:bool, known:bool}|null
	 */
	public function of_table( string $bare ): ?array {
		return $this->settle( $this->known( 'tables', $bare ), $bare, true );
	}

	/**
	 * The owner of a scheduled hook.
	 *
	 * @param string $hook Hook name.
	 * @return array{name:string, installed:bool, known:bool}|null
	 */
	public function of_hook( string $hook ): ?array {
		return $this->settle( $this->known( 'cron', $hook ), $hook, true );
	}

	/**
	 * The tables that are the own records of an installed plugin (activity, security, redirect and mail logs),
	 * by name without the site's prefix, with the plugin's name. They are reported and never cleaned.
	 *
	 * @return array<string, string>
	 */
	public function log_tables(): array {
		$out = array();
		foreach ( $this->plugins as $p ) {
			if ( ! $this->has( $p['slugs'] ) ) {
				continue;
			}
			foreach ( $p['logs'] as $table ) {
				$out[ $table ] = $p['name'];
			}
		}
		return $out;
	}

	/**
	 * The plugin of the data file one of whose starts the name begins with. The longest start wins, so
	 * `wp_mail_smtp` is not read as another plugin's `wp_mail`.
	 *
	 * @param string $kind options, tables or cron.
	 * @param string $name Name.
	 * @return array{name:string, installed:bool, known:bool}|null
	 */
	private function known( string $kind, string $name ): ?array {
		$best = null;
		$len  = 0;
		// Names are compared without case: MySQL keeps `wfConfig` and `wfconfig` as one table on most servers.
		$name = strtolower( $name );
		foreach ( $this->plugins as $p ) {
			foreach ( $p[ $kind ] as $start ) {
				$start = strtolower( $start );
				// A start written as "=name" is a whole name, for a word too plain to be a start (`snippets`).
				if ( '' !== $start && '=' === $start[0] ) {
					$hit   = substr( $start, 1 ) === $name;
					$start = substr( $start, 1 );
				} else {
					$hit = 0 === strpos( $name, $start );
				}
				if ( $hit && strlen( $start ) > $len ) {
					$best = $p;
					$len  = strlen( $start );
				}
			}
		}
		return null === $best ? null : array(
			'name'      => $best['name'],
			'installed' => $this->has( $best['slugs'] ),
			'known'     => true,
		);
	}

	/**
	 * An installed plugin whose folder name the name starts with (`acme-bookings` owns `acme_bookings_slots`).
	 * A folder name under MIN_FOLDER letters says too little to be used.
	 *
	 * @param string $name Table or hook name.
	 * @return array{name:string, installed:bool, known:bool}|null
	 */
	private function by_folder( string $name ): ?array {
		$name = str_replace( '-', '_', strtolower( $name ) );
		foreach ( array_keys( $this->installed ) as $folder ) {
			$start = str_replace( '-', '_', strtolower( (string) $folder ) );
			if ( strlen( $start ) >= self::MIN_FOLDER && 0 === strpos( $name, $start ) ) {
				return array(
					'name'      => (string) $folder,
					'installed' => true,
					'known'     => false,
				);
			}
		}
		return null;
	}

	/**
	 * Whether one of these folders is installed.
	 *
	 * @param string[] $slugs Folder names.
	 */
	private function has( array $slugs ): bool {
		foreach ( $slugs as $slug ) {
			if ( isset( $this->installed[ $slug ] ) ) {
				return true;
			}
		}
		return false;
	}
}
