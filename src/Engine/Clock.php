<?php
/**
 * Wall clock.
 *
 * @package Strata
 */

namespace Strata\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * Replaceable time source.
 */
class Clock {
	/**
	 * Current time in seconds.
	 */
	public function now(): float {
		return microtime( true );
	}
}
