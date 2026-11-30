<?php
/**
 * Fixer contract.
 *
 * @package Strata
 */

namespace Strata\Contracts;

defined( 'ABSPATH' ) || exit;

use Strata\Domain\Finding;
use Strata\Domain\FixResult;

/**
 * An undoable change.
 */
interface Fixer {
	/**
	 * Fix type id.
	 */
	public function type(): string;

	/**
	 * Whether the fix still applies to current data.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Arguments.
	 */
	public function can_apply( Finding $f, array $args ): bool;

	/**
	 * Everything needed to undo.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Arguments.
	 * @return array<string,mixed>
	 */
	public function snapshot( Finding $f, array $args ): array;

	/**
	 * Applies the change.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Arguments.
	 */
	public function apply( Finding $f, array $args ): FixResult;

	/**
	 * Restores from a snapshot.
	 *
	 * @param array<string,mixed> $snapshot Snapshot.
	 */
	public function undo( array $snapshot ): FixResult;
}
