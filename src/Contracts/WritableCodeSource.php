<?php
/**
 * Code source whose code Strata can change.
 *
 * @package Strata
 */

namespace Strata\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A code source that stores its code in the database, so Strata can delete lines from a unit and put the
 * old value back on Undo. Sources backed by files (theme files) never implement this: Strata never edits
 * files.
 */
interface WritableCodeSource {
	/**
	 * The code of a unit exactly as stored, or null when the unit does not exist. It has the same lines as
	 * the unit's code (an adapter may rewrite text inside a line, such as Elementor's "selector" placeholder).
	 *
	 * @param string $native_id Id inside the source.
	 */
	public function read_code( string $native_id ): ?string;

	/**
	 * Replaces the stored code of a unit and clears the source's own caches of it.
	 *
	 * @param string $native_id Id inside the source.
	 * @param string $code      New code, as read_code() returns it.
	 */
	public function write_code( string $native_id, string $code ): bool;
}
