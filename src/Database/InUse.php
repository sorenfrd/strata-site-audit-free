<?php
/**
 * Whether the code that runs on the site names a table or a scheduled hook.
 *
 * @package Strata
 */

namespace Strata\Database;

defined( 'ABSPATH' ) || exit;

/**
 * A table or event whose owner Strata cannot tell may belong to a plugin that is active and simply not in the
 * data file. Before one is moved, the PHP of every active plugin, of the must-use plugins and of the theme is
 * searched for its name. A name found there is in use, and the move is refused. Code is read, never run.
 */
final class InUse {
	/** Seconds one search may take. A search that does not finish says so, and the move is refused. */
	const BUDGET = 8.0;

	/** Files larger than this are not read (generated data, not code that names a table). */
	const MAX_FILE = 2097152;

	/** A name shorter than this says too little to search for. */
	const MIN_NAME = 4;

	/**
	 * Where the name is written, as the name of a plugin folder or theme; '' when it is nowhere; null when the
	 * search ran out of time or the name is too short to search for.
	 *
	 * @param string $name Table name without the site prefix, or a hook name.
	 */
	public static function where( string $name ): ?string {
		if ( strlen( $name ) < self::MIN_NAME ) {
			return null;
		}
		$until = microtime( true ) + self::BUDGET;
		foreach ( self::places() as $label => $path ) {
			$found = self::search( $path, $name, $until );
			if ( null === $found ) {
				return null;
			}
			if ( $found ) {
				return (string) $label;
			}
		}
		return '';
	}

	/**
	 * The code that runs: label => file or folder.
	 *
	 * @return array<string, string>
	 */
	public static function places(): array {
		$out    = array();
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		foreach ( array_unique( array_map( 'strval', $active ) ) as $file ) {
			$folder = dirname( $file );
			// Strata's own data file lists the names of other plugins: it is not code that uses them.
			if ( 0 === strpos( wp_normalize_path( (string) realpath( WP_PLUGIN_DIR . '/' . $file ) ), wp_normalize_path( (string) realpath( STRATA_DIR ) ) ) ) {
				continue;
			}
			$out[ '.' === $folder ? basename( $file, '.php' ) : $folder ] = '.' === $folder ? WP_PLUGIN_DIR . '/' . $file : WP_PLUGIN_DIR . '/' . $folder;
		}
		if ( defined( 'WPMU_PLUGIN_DIR' ) && is_dir( WPMU_PLUGIN_DIR ) ) {
			$out['mu-plugins'] = WPMU_PLUGIN_DIR;
		}
		foreach ( array_unique( array( get_stylesheet_directory(), get_template_directory() ) ) as $dir ) {
			$out[ basename( (string) $dir ) ] = (string) $dir;
		}
		/**
		 * Filters the code Strata searches for the name of a table or scheduled event of an unknown owner
		 * before it lets the item be moved.
		 *
		 * @param array<string, string> $places Label => file or folder.
		 */
		return array_filter( array_map( 'strval', (array) apply_filters( 'strata_database_code_places', $out ) ) );
	}

	/**
	 * Whether a PHP file under the path holds the name. Null when time ran out.
	 *
	 * @param string $path  File or folder.
	 * @param string $name  Name.
	 * @param float  $until When to give up.
	 */
	private static function search( string $path, string $name, float $until ): ?bool {
		if ( is_file( $path ) ) {
			return self::holds( $path, $name );
		}
		if ( ! is_dir( $path ) ) {
			return false;
		}
		try {
			$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $files as $file ) {
				if ( microtime( true ) >= $until ) {
					return null;
				}
				if ( $file->isFile() && 'php' === strtolower( $file->getExtension() ) && self::holds( $file->getPathname(), $name ) ) {
					return true;
				}
			}
		} catch ( \Throwable $e ) {
			// A folder that cannot be read cannot be ruled out.
			return null;
		}
		return false;
	}

	/**
	 * Whether one file holds the name.
	 *
	 * @param string $file File.
	 * @param string $name Name.
	 */
	private static function holds( string $file, string $name ): bool {
		$size = (int) @filesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a file that went away is not a use.
		if ( $size <= 0 || $size > self::MAX_FILE ) {
			return false;
		}
		$code = @file_get_contents( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading code on disk.
		return is_string( $code ) && false !== stripos( $code, $name );
	}
}
