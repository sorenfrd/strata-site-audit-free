<?php
/**
 * Batch scanner contract.
 *
 * @package Strata
 */

namespace Strata\Contracts;

defined( 'ABSPATH' ) || exit;

use Strata\Domain\ScanContext;
use Strata\Domain\WorkItem;

/**
 * A scanner that can take several queued items at once. ScanRunner hands it up to batch_size() items
 * per step; process() stays available for callers that work one item at a time.
 */
interface BatchScanner extends Scanner {
	/**
	 * Items per batch. Values below 1 are treated as 1.
	 *
	 * @param ScanContext $ctx Context.
	 */
	public function batch_size( ScanContext $ctx ): int;

	/**
	 * Processes several items. If it throws, ScanRunner retries each item alone through process().
	 * A scanner that runs out of time (see ScanContext::deadline()) returns the ids of the items it did
	 * not finish: they stay queued for the next batch, uncounted and without a failed attempt.
	 *
	 * @param WorkItem[]  $items Items, oldest first.
	 * @param ScanContext $ctx   Context.
	 * @return int[] Ids of unfinished items; empty when all are done.
	 */
	public function process_batch( array $items, ScanContext $ctx ): array;
}
