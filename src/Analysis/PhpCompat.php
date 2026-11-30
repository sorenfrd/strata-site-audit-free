<?php
/**
 * PHP version rules: functions, constants and syntax checks that are removed or deprecated.
 *
 * @package Strata
 */

namespace Strata\Analysis;

use Strata\Domain\PhpFacts;

defined( 'ABSPATH' ) || exit;

/**
 * Looks up the PHP version and kind for the compat items an analyzer recorded.
 *
 * Each table row is array( first PHP version, kind, replacement code or null ).
 */
final class PhpCompat {
	const FUNCTIONS = array(
		'create_function'          => array( '8.0', 'removed', 'function () {}' ),
		'each'                     => array( '8.0', 'removed', 'foreach' ),
		'money_format'             => array( '8.0', 'removed', 'NumberFormatter' ),
		'get_magic_quotes_gpc'     => array( '8.0', 'removed', null ),
		'get_magic_quotes_runtime' => array( '8.0', 'removed', null ),
		'ezmlm_hash'               => array( '8.0', 'removed', null ),
		'fgetss'                   => array( '8.0', 'removed', 'strip_tags( fgets() )' ),
		'restore_include_path'     => array( '8.0', 'removed', 'ini_restore( \'include_path\' )' ),
		'convert_cyr_string'       => array( '8.0', 'removed', 'mb_convert_encoding()' ),
		'hebrevc'                  => array( '8.0', 'removed', 'nl2br( hebrev() )' ),
		'image2wbmp'               => array( '8.0', 'removed', 'imagewbmp()' ),
		'read_exif_data'           => array( '8.0', 'removed', 'exif_read_data()' ),
		'gmp_random'               => array( '8.0', 'removed', 'gmp_random_bits()' ),
		'strftime'                 => array( '8.1', 'deprecated', 'date()' ),
		'gmstrftime'               => array( '8.1', 'deprecated', 'gmdate()' ),
		'date_sunrise'             => array( '8.1', 'deprecated', 'date_sun_info()' ),
		'date_sunset'              => array( '8.1', 'deprecated', 'date_sun_info()' ),
		'mhash'                    => array( '8.1', 'deprecated', 'hash()' ),
		'mhash_count'              => array( '8.1', 'deprecated', 'hash()' ),
		'mhash_get_block_size'     => array( '8.1', 'deprecated', 'hash()' ),
		'mhash_get_hash_name'      => array( '8.1', 'deprecated', 'hash()' ),
		'mhash_keygen_s2k'         => array( '8.1', 'deprecated', 'hash()' ),
		'odbc_result_all'          => array( '8.1', 'deprecated', null ),
		'utf8_encode'              => array( '8.2', 'deprecated', 'mb_convert_encoding()' ),
		'utf8_decode'              => array( '8.2', 'deprecated', 'mb_convert_encoding()' ),
		'lcg_value'                => array( '8.4', 'deprecated', 'mt_rand()' ),
		'mysqli_ping'              => array( '8.4', 'deprecated', null ),
		'mysqli_kill'              => array( '8.4', 'deprecated', null ),
		'mysqli_refresh'           => array( '8.4', 'deprecated', null ),
		'xml_set_object'           => array( '8.4', 'deprecated', null ),
	);

	const CONSTANTS = array(
		'FILTER_SANITIZE_STRING'   => array( '8.1', 'deprecated', 'htmlspecialchars()' ),
		'FILTER_SANITIZE_STRIPPED' => array( '8.1', 'deprecated', 'htmlspecialchars()' ),
		'E_STRICT'                 => array( '8.4', 'deprecated', null ),
		'E_USER_ERROR'             => array( '8.4', 'deprecated', null ),
	);

	const CHECKS = array(
		'removed-syntax'           => array( '8.0', 'removed' ),
		'removed-cast'             => array( '8.0', 'removed' ),
		'nested-ternary'           => array( '8.0', 'removed' ),
		'optional-before-required' => array( '8.0', 'deprecated' ),
		'dollar-brace-string'      => array( '8.2', 'deprecated' ),
		'mb-html-entities'         => array( '8.2', 'deprecated' ),
		'dynamic-property'         => array( '8.2', 'deprecated' ),
		'no-arg-get-class'         => array( '8.3', 'deprecated' ),
		'implicit-nullable'        => array( '8.4', 'deprecated' ),
	);

	/**
	 * Compat items with their version and kind, sorted by line.
	 *
	 * @param PhpFacts $f Facts.
	 * @return array<int,array{check:string,line:int,name:string,php:string,kind:string}>
	 */
	public static function items( PhpFacts $f ): array {
		$defined = array();
		foreach ( $f->functions as $fn ) {
			$defined[ strtolower( (string) ( $fn['name'] ?? '' ) ) ] = true;
		}
		$out = array();
		foreach ( $f->compat as $c ) {
			$check = (string) ( $c['check'] ?? '' );
			$name  = (string) ( $c['name'] ?? '' );
			if ( 'function' === $check ) {
				$key = strtolower( $name );
				$row = self::FUNCTIONS[ $key ] ?? null;
				if ( isset( $defined[ $key ] ) && null !== $row && 'removed' === $row[1] ) {
					continue;
				}
				// Called from a namespace that defines its own function of that name: the call never reaches PHP's.
				if ( isset( $c['ns_name'] ) && isset( $defined[ (string) $c['ns_name'] ] ) ) {
					continue;
				}
			} elseif ( 'constant' === $check ) {
				$row = self::CONSTANTS[ $name ] ?? null;
			} else {
				$row = self::CHECKS[ $check ] ?? null;
			}
			if ( null === $row ) {
				continue;
			}
			$out[] = array(
				'check' => $check,
				'line'  => (int) ( $c['line'] ?? 0 ),
				'name'  => $name,
				'php'   => $row[0],
				'kind'  => $row[1],
			);
		}
		// PHP 7.4 sorting is not stable, so break line ties by original position.
		$order = array_keys( $out );
		array_multisort( array_column( $out, 'line' ), SORT_ASC, $order, SORT_ASC, $out );
		return $out;
	}

	/**
	 * Severity for a set of items of one kind.
	 *
	 * @param array<int,array{php:string,kind:string}> $items   Items from items().
	 * @param int                                      $running PHP_VERSION_ID the site runs.
	 * @param bool                                     $enabled Whether the check is switched on.
	 */
	public static function severity( array $items, int $running, bool $enabled ): string {
		$removed = 'removed' === ( $items[0]['kind'] ?? '' );
		if ( ! $enabled ) {
			return $removed ? 'notice' : 'info';
		}
		foreach ( $items as $item ) {
			if ( self::applies( $item['php'], $running ) ) {
				return $removed ? 'critical' : 'notice';
			}
		}
		return $removed ? 'warning' : 'info';
	}

	/**
	 * '8.2' to 80200.
	 *
	 * @param string $php Major.minor.
	 */
	public static function version_id( string $php ): int {
		$parts = explode( '.', $php );
		return ( (int) $parts[0] * 10000 ) + ( (int) ( $parts[1] ?? 0 ) * 100 );
	}

	/**
	 * 80312 to '8.3'.
	 *
	 * @param int $version_id PHP_VERSION_ID style number.
	 */
	public static function label( int $version_id ): string {
		return intdiv( $version_id, 10000 ) . '.' . intdiv( $version_id % 10000, 100 );
	}

	/**
	 * Whether a rule introduced in $php is live on the running version.
	 *
	 * @param string $php     Major.minor the rule starts at.
	 * @param int    $running PHP_VERSION_ID.
	 */
	public static function applies( string $php, int $running ): bool {
		return self::version_id( $php ) <= $running - $running % 100;
	}
}
