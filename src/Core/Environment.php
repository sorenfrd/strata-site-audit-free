<?php
/**
 * What about this server changes what Strata can do.
 *
 * @package Strata
 */

namespace Strata\Core;

defined( 'ABSPATH' ) || exit;

/**
 * The checks behind the "On this server" panel: a missing PHP extension, a site that cannot request its own
 * pages, a scheduler that is switched off, little memory. Strata works without each of them, and quietly does
 * less; this says what, and what to do about it. Nothing here makes a request: the loopback answer is the one
 * the last links scan recorded, and the rest is read from PHP itself.
 */
final class Environment {
	/** An audit area reads nothing without it. */
	const STOPS = 'stops';

	/** A result is less complete, or one tool is unavailable. */
	const LIMITS = 'limits';

	/** PHP memory, in bytes, under which a large stylesheet or page may stop a scan step. */
	const MEMORY = 134217728;

	/** @var callable */
	private $has_class;
	/** @var callable */
	private $has_function;
	/** @var callable */
	private $defined_true;
	/** @var callable */
	private $memory_limit;
	/** @var callable */
	private $image_editor;

	/**
	 * Every probe has a default that asks the server; a test passes its own and builds any server.
	 *
	 * @param callable|null $has_class    fn( string $class ): bool.
	 * @param callable|null $has_function fn( string $function ): bool.
	 * @param callable|null $defined_true fn( string $constant ): bool, whether it is defined and true.
	 * @param callable|null $memory_limit fn(): string, the memory_limit setting as PHP holds it.
	 * @param callable|null $image_editor fn(): bool, whether WordPress has an image editor that resizes JPEG.
	 */
	public function __construct( ?callable $has_class = null, ?callable $has_function = null, ?callable $defined_true = null, ?callable $memory_limit = null, ?callable $image_editor = null ) {
		$this->has_class    = $has_class ?? 'class_exists';
		$this->has_function = $has_function ?? 'function_exists';
		$this->defined_true = $defined_true ?? static function ( string $constant ): bool {
			return defined( $constant ) && (bool) constant( $constant );
		};
		$this->memory_limit = $memory_limit ?? static function (): string {
			return (string) ini_get( 'memory_limit' );
		};
		$this->image_editor = $image_editor ?? static function (): bool {
			return function_exists( 'wp_image_editor_supports' ) && wp_image_editor_supports(
				array(
					'mime_type' => 'image/jpeg',
					'methods'   => array( 'resize', 'save' ),
				)
			);
		};
	}

	/**
	 * What there is to say about this server, what stops an area first. Empty on a server with nothing to say.
	 *
	 * @param bool        $pro      Whether Pro runs here: what only Pro uses is said on Pro only.
	 * @param string|null $loopback The loopback status the last links scan recorded ("ok", "unreadable: <why>"),
	 *                              or null when no links scan has run.
	 * @return array<int,array{id:string,level:string,title:string,effect:string,action:string}>
	 */
	public function checks( bool $pro, ?string $loopback ): array {
		$out = array();
		$ask = __( 'Ask your host to turn it on.', 'strata-site-audit' );
		if ( ! ( $this->has_class )( 'DOMDocument' ) ) {
			$out[] = self::check(
				'dom',
				self::STOPS,
				__( 'The PHP DOM extension is missing', 'strata-site-audit' ),
				$pro
					? __( 'Strata cannot read a page without it: Links and Page checks find nothing, and unused selectors are matched against nothing.', 'strata-site-audit' )
					: __( 'Strata cannot read a page without it: Links and Page checks find nothing.', 'strata-site-audit' ),
				__( 'Ask your host to turn on the DOM extension (the php-xml package on many servers).', 'strata-site-audit' )
			);
		}
		if ( null !== $loopback && 0 === strpos( $loopback, 'unreadable' ) ) {
			$why   = trim( (string) substr( $loopback, strlen( 'unreadable' ) ), ': ' );
			$out[] = self::check(
				'loopback',
				self::STOPS,
				__( 'This site cannot request its own pages', 'strata-site-audit' ),
				'' === $why
					? __( 'The last Links scan asked for the home page and got no answer, so Links and Page checks had nothing to read.', 'strata-site-audit' )
					/* translators: %s: the error the request ended with. */
					: sprintf( __( 'The last Links scan asked for the home page and got no answer (%s), so Links and Page checks had nothing to read.', 'strata-site-audit' ), $why ),
				__( 'Ask your host to allow the server to request its own address, or a firewall or security plugin to let Strata through, then scan Links again.', 'strata-site-audit' )
			);
		}
		if ( ! ( $this->has_function )( 'mb_strtolower' ) ) {
			$out[] = self::check(
				'mbstring',
				self::LIMITS,
				__( 'The PHP mbstring extension is missing', 'strata-site-audit' ),
				$pro
					? __( 'Page titles that differ only in the case of an accented letter are not seen as the same title, and PDF reports cannot be made.', 'strata-site-audit' )
					: __( 'Page titles that differ only in the case of an accented letter are not seen as the same title.', 'strata-site-audit' ),
				$ask
			);
		}
		if ( ! ( $this->has_class )( 'ZipArchive' ) ) {
			$out[] = self::check(
				'zip',
				self::LIMITS,
				__( 'The PHP zip extension is missing', 'strata-site-audit' ),
				__( 'Strata cannot compare the parent theme with its WordPress.org release.', 'strata-site-audit' ),
				$ask
			);
		}
		if ( $pro && ! ( $this->has_function )( 'curl_init' ) ) {
			$out[] = self::check(
				'curl',
				self::LIMITS,
				__( 'The PHP cURL extension is missing', 'strata-site-audit' ),
				__( 'Links to other sites are not checked, and the crawl sends one request at a time.', 'strata-site-audit' ),
				$ask
			);
		}
		if ( $pro && ! ( $this->image_editor )() ) {
			$out[] = self::check(
				'image-editor',
				self::LIMITS,
				__( 'WordPress has no image editor on this server', 'strata-site-audit' ),
				__( 'Strata cannot resize images.', 'strata-site-audit' ),
				__( 'Ask your host to turn on the GD or the Imagick extension.', 'strata-site-audit' )
			);
		}
		if ( ( $this->defined_true )( 'DISABLE_WP_CRON' ) ) {
			$out[] = self::check(
				'cron',
				self::LIMITS,
				__( 'The WordPress scheduler is switched off', 'strata-site-audit' ),
				__( 'A scan runs in the background through scheduled tasks. Unless the server itself calls wp-cron.php, a scan moves only while this screen is open.', 'strata-site-audit' ),
				__( 'Check with your host that a cron job on the server calls wp-cron.php every minute.', 'strata-site-audit' )
			);
		}
		$memory = self::bytes( ( $this->memory_limit )() );
		if ( $memory > 0 && $memory < self::MEMORY ) {
			$out[] = self::check(
				'memory',
				self::LIMITS,
				/* translators: %s: amount of memory, such as 64 MB. */
				sprintf( __( 'PHP has %s of memory', 'strata-site-audit' ), self::megabytes( $memory ) ),
				__( 'A large stylesheet or page may stop a scan step. Strata skips a step that fails three times and says so.', 'strata-site-audit' ),
				__( 'Ask your host to raise the PHP memory limit to 128 MB or more.', 'strata-site-audit' )
			);
		}
		usort(
			$out,
			static function ( array $a, array $b ): int {
				return ( self::STOPS === $a['level'] ? 0 : 1 ) - ( self::STOPS === $b['level'] ? 0 : 1 );
			}
		);
		return $out;
	}

	/**
	 * One check.
	 *
	 * @param string $id     Id.
	 * @param string $level  STOPS or LIMITS.
	 * @param string $title  What it is.
	 * @param string $effect What Strata does without it.
	 * @param string $action What to do.
	 * @return array{id:string,level:string,title:string,effect:string,action:string}
	 */
	private static function check( string $id, string $level, string $title, string $effect, string $action ): array {
		return array(
			'id'     => $id,
			'level'  => $level,
			'title'  => $title,
			'effect' => $effect,
			'action' => $action,
		);
	}

	/**
	 * A memory_limit setting in bytes: a number with K, M or G, or bytes. 0 for no limit (-1) and for a value
	 * that cannot be read.
	 *
	 * @param string $value Setting.
	 */
	private static function bytes( string $value ): int {
		$value = trim( $value );
		if ( 1 !== preg_match( '/^(\d+)\s*([KMG]?)$/i', $value, $m ) ) {
			return 0;
		}
		$units = array(
			''  => 1,
			'K' => 1024,
			'M' => 1048576,
			'G' => 1073741824,
		);
		return (int) $m[1] * $units[ strtoupper( $m[2] ) ];
	}

	/**
	 * Bytes as whole megabytes, in words.
	 *
	 * @param int $bytes Bytes.
	 */
	private static function megabytes( int $bytes ): string {
		/* translators: %d: number of megabytes. */
		return sprintf( __( '%d MB', 'strata-site-audit' ), (int) floor( $bytes / 1048576 ) );
	}
}
