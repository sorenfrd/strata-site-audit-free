<?php
/**
 * Previewable fixer contract.
 *
 * @package Strata
 */

namespace Strata\Contracts;

defined( 'ABSPATH' ) || exit;

use Strata\Domain\Finding;

/**
 * A fixer that removes something and can say beforehand exactly what it will remove and where, so the
 * confirmation dialog names every place before anything is sent.
 */
interface PreviewableFixer extends Fixer {
	/**
	 * What the fix would remove now. `at_least` is set when the fixer stopped counting early, so the totals are a
	 * lower bound.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Arguments.
	 * @return array{places:array<int,array<string,mixed>>,total_places:int,total_instances:int,capped:bool,at_least?:bool}
	 */
	public function preview( Finding $f, array $args ): array;
}
