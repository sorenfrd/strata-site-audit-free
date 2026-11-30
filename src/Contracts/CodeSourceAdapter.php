<?php
/**
 * Code source adapter contract.
 *
 * @package Strata
 */

namespace Strata\Contracts;

defined( 'ABSPATH' ) || exit;

use Strata\Domain\CodeUnit;

/**
 * Reads code from one place: theme files, a snippet plugin, a builder.
 */
interface CodeSourceAdapter {
	/**
	 * Adapter id.
	 */
	public function id(): string;

	/**
	 * Human label.
	 */
	public function label(): string;

	/**
	 * Whether this source exists on the site.
	 */
	public function is_active(): bool;

	/**
	 * All code units.
	 *
	 * @return iterable<CodeUnit>
	 */
	public function list_units(): iterable;

	/**
	 * One unit by its id inside the source, loading only that unit. Null when it does not exist
	 * or the listing would not include it.
	 *
	 * @param string $native_id Id inside the source.
	 */
	public function get_unit( string $native_id ): ?CodeUnit;

	/**
	 * Enables or disables a unit.
	 *
	 * @param string $native_id Id inside the source.
	 * @param bool   $on        Desired state.
	 * @throws \LogicException When the source cannot toggle.
	 */
	public function set_enabled( string $native_id, bool $on ): bool;
}
