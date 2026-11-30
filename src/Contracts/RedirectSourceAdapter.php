<?php
/**
 * Redirect source adapter contract.
 *
 * @package Strata
 */

namespace Strata\Contracts;

defined( 'ABSPATH' ) || exit;

use Strata\Domain\Redirect;

/**
 * Reads, and optionally writes, one redirect plugin's rules.
 */
interface RedirectSourceAdapter {
	/**
	 * Adapter id.
	 */
	public function id(): string;

	/**
	 * Whether the source exists on the site.
	 */
	public function is_active(): bool;

	/**
	 * All rules.
	 *
	 * @return Redirect[]
	 */
	public function list_redirects(): array;

	/**
	 * Whether Strata can create rules here.
	 */
	public function writable(): bool;

	/**
	 * Creates a rule and returns its native id.
	 *
	 * @param string $from Path.
	 * @param string $to   Target.
	 * @param int    $code HTTP code.
	 */
	public function create( string $from, string $to, int $code ): string;

	/**
	 * Changes a rule's target.
	 *
	 * @param string $native_id Id.
	 * @param string $to        Target.
	 */
	public function update_target( string $native_id, string $to ): bool;

	/**
	 * Deletes a rule.
	 *
	 * @param string $native_id Id.
	 */
	public function delete( string $native_id ): bool;
}
