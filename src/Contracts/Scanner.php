<?php
/**
 * Scanner contract.
 *
 * @package Strata
 */

namespace Strata\Contracts;

defined( 'ABSPATH' ) || exit;

use Strata\Domain\ScanContext;
use Strata\Domain\WorkItem;

/**
 * A scanner lists work, processes items in batches, then finalizes.
 */
interface Scanner {
	/**
	 * Unique id, e.g. builder-inventory.
	 */
	public function id(): string;

	/**
	 * Ids of modules whose output this one reads. A partial scan that includes this module runs them too.
	 *
	 * @return string[]
	 */
	public function requires(): array;

	/**
	 * Yields payload arrays for work items.
	 *
	 * @param ScanContext $ctx Context.
	 * @return iterable<array<string,mixed>>
	 */
	public function discover( ScanContext $ctx ): iterable;

	/**
	 * Processes one item.
	 *
	 * @param WorkItem    $item Item.
	 * @param ScanContext $ctx  Context.
	 */
	public function process( WorkItem $item, ScanContext $ctx ): void;

	/**
	 * Cross-item analysis once all items are processed.
	 *
	 * @param ScanContext $ctx Context.
	 */
	public function finalize( ScanContext $ctx ): void;
}
