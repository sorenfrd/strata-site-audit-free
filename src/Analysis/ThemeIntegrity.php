<?php
/**
 * Compares a wordpress.org theme with its published release.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

use Strata\Domain\Finding;
use Strata\Repository\FindingRepository;

/**
 * Downloads the matching release zip (only when the user asks) and lists files that differ.
 * Edits to a parent theme are lost on its next update.
 */
class ThemeIntegrity {
	const RULE = 'theme-file-modified-parent';

	/** @var callable */
	private $download;
	/** @var callable */
	private $is_wporg;

	/** @var bool */
	private $has_zip;

	/**
	 * @param callable|null $download fn( string $url ): string|\WP_Error temp file path.
	 * @param callable|null $is_wporg fn( \WP_Theme $theme ): bool.
	 * @param bool|null     $has_zip  Whether PHP can open a zip; null asks for the ZipArchive class (a test seam).
	 */
	public function __construct( ?callable $download = null, ?callable $is_wporg = null, ?bool $has_zip = null ) {
		$this->has_zip  = $has_zip ?? class_exists( \ZipArchive::class );
		$this->download = $download ?? static function ( string $url ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			return download_url( $url, 60 );
		};
		$this->is_wporg = $is_wporg ?? array( $this, 'looks_like_wporg' );
	}

	/**
	 * Compares a theme with its release.
	 *
	 * @param string $stylesheet Theme directory name.
	 * @return array{status:string,reason?:string,theme:string,version:string,files:array<int,array{path:string,state:string}>}
	 */
	public function check( string $stylesheet ): array {
		$theme = wp_get_theme( $stylesheet );
		$out   = array(
			'status'  => 'unavailable',
			'theme'   => $stylesheet,
			'version' => (string) $theme->get( 'Version' ),
			'files'   => array(),
		);
		if ( ! $theme->exists() || ! ( $this->is_wporg )( $theme ) ) {
			$out['reason'] = __( 'This theme is not distributed on WordPress.org, so there is no release to compare against.', 'strata-site-audit' );
			return $out;
		}
		if ( ! $this->has_zip ) {
			$out['reason'] = __( 'This check needs the PHP zip extension, which is not installed on this server. Ask your host to turn it on.', 'strata-site-audit' );
			return $out;
		}
		$url = sprintf( 'https://downloads.wordpress.org/theme/%s.%s.zip', rawurlencode( $stylesheet ), rawurlencode( $out['version'] ) );
		$zip = ( $this->download )( $url );
		if ( is_wp_error( $zip ) || ! is_string( $zip ) || ! file_exists( $zip ) ) {
			$out['reason'] = is_wp_error( $zip ) ? $zip->get_error_message() : __( 'Download failed.', 'strata-site-audit' );
			return $out;
		}
		$tmp = trailingslashit( get_temp_dir() ) . 'strata-integrity-' . wp_generate_password( 8, false );
		wp_mkdir_p( $tmp );
		try {
			$z = new \ZipArchive();
			if ( true !== $z->open( $zip ) ) {
				$out['reason'] = __( 'The release archive could not be opened.', 'strata-site-audit' );
				return $out;
			}
			$z->extractTo( $tmp );
			$z->close();
			$original = $this->hashes( $tmp . '/' . $stylesheet );
			$local    = $this->hashes( $theme->get_stylesheet_directory() );
			$files    = array();
			foreach ( $local as $path => $hash ) {
				if ( ! isset( $original[ $path ] ) ) {
					$files[ $path ] = 'added';
				} elseif ( $original[ $path ] !== $hash ) {
					$files[ $path ] = 'modified';
				}
			}
			foreach ( array_diff_key( $original, $local ) as $path => $unused ) {
				$files[ $path ] = 'missing';
			}
			ksort( $files );
			foreach ( $files as $path => $state ) {
				$out['files'][] = array(
					'path'  => (string) $path,
					'state' => $state,
				);
			}
			$out['status'] = $files ? 'modified' : 'ok';
			return $out;
		} finally {
			wp_delete_file( $zip );
			$this->rmdir( $tmp );
		}
	}

	/**
	 * Replaces this rule's findings on a scan with the result.
	 *
	 * @param int                 $scan_id    Scan.
	 * @param string              $stylesheet Theme.
	 * @param array<string,mixed> $result     From check().
	 */
	public function record( int $scan_id, string $stylesheet, array $result ): void {
		global $wpdb;
		$table = \Strata\Core\Schema::table( 'findings' );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE scan_id = %d AND rule = %s', $table, $scan_id, self::RULE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$repo = new FindingRepository();
		foreach ( (array) ( $result['files'] ?? array() ) as $file ) {
			$repo->add(
				$scan_id,
				new Finding(
					'code-inventory',
					self::RULE,
					'warning',
					/* translators: 1: file path, 2: theme. */
					sprintf( __( '%1$s in %2$s differs from the WordPress.org release, and edits there are lost on update', 'strata-site-audit' ), $file['path'], $stylesheet ),
					array(
						'key'   => $stylesheet . ':' . $file['path'],
						'theme' => $stylesheet,
						'path'  => $file['path'],
						'state' => $file['state'],
					)
				)
			);
		}
	}

	/**
	 * Whether a theme appears to come from WordPress.org: no custom Update URI, or one pointing there.
	 *
	 * @param \WP_Theme $theme Theme.
	 */
	public function looks_like_wporg( \WP_Theme $theme ): bool {
		$uri = (string) $theme->get( 'UpdateURI' );
		return '' === $uri || false !== strpos( $uri, 'wordpress.org' ) || false !== strpos( $uri, 'w.org' );
	}

	/**
	 * Relative path => sha1 for files under a directory.
	 *
	 * @param string $dir Directory.
	 * @return array<string,string>
	 */
	private function hashes( string $dir ): array {
		$out = array();
		if ( ! is_dir( $dir ) ) {
			return $out;
		}
		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			/** @var \SplFileInfo $f */
			if ( ! $f->isFile() || false !== strpos( $f->getPathname(), '/.git/' ) ) {
				continue;
			}
			$rel         = ltrim( str_replace( '\\', '/', substr( $f->getPathname(), strlen( $dir ) ) ), '/' );
			$out[ $rel ] = (string) sha1_file( $f->getPathname() );
		}
		return $out;
	}

	/**
	 * Removes a temp directory tree.
	 *
	 * @param string $dir Directory.
	 */
	private function rmdir( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $f ) {
			$f->isDir() ? rmdir( $f->getPathname() ) : wp_delete_file( $f->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
}
