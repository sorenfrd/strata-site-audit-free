<?php
/**
 * Scanner registry.
 *
 * @package Strata
 */

namespace Strata\Engine;

defined( 'ABSPATH' ) || exit;

use Strata\Contracts\Scanner;

/**
 * Holds scanners and returns them in run order.
 */
class ModuleRegistry {
	/** @var array<string,Scanner> */
	private $scanners = array();

	/**
	 * Registers a scanner.
	 *
	 * @param Scanner $s Scanner.
	 */
	public function register( Scanner $s ): void {
		$this->scanners[ $s->id() ] = $s;
	}

	/**
	 * Removes a scanner.
	 *
	 * @param string $id Id.
	 */
	public function unregister( string $id ): void {
		unset( $this->scanners[ $id ] );
	}

	/**
	 * Whether a scanner id exists.
	 *
	 * @param string $id Id.
	 */
	public function has( string $id ): bool {
		return isset( $this->scanners[ $id ] );
	}

	/**
	 * Scanner by id.
	 *
	 * @param string $id Id.
	 * @throws \InvalidArgumentException When unknown.
	 */
	public function get( string $id ): Scanner {
		if ( ! isset( $this->scanners[ $id ] ) ) {
			throw new \InvalidArgumentException( 'Unknown module.' );
		}
		return $this->scanners[ $id ];
	}

	/**
	 * Registered ids in ScanRunner::ORDER order; unknown extras last.
	 *
	 * @return string[]
	 */
	public function ids(): array {
		$ids = array_keys( $this->scanners );
		usort(
			$ids,
			static function ( $a, $b ) {
				$pa = array_search( $a, ScanRunner::ORDER, true );
				$pb = array_search( $b, ScanRunner::ORDER, true );
				$pa = false === $pa ? 99 : $pa;
				$pb = false === $pb ? 99 : $pb;
				return $pa <=> $pb;
			}
		);
		return $ids;
	}
}
