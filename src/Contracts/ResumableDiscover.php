<?php
/**
 * Resumable discover contract.
 *
 * @package Strata
 */

namespace Strata\Contracts;

defined( 'ABSPATH' ) || exit;

use Strata\Domain\ScanContext;

/**
 * A scanner whose discover can run across several batches. ScanRunner calls discover_step() instead of
 * discover(), with the batch deadline set on the context, queues the items each step returns and keeps the
 * returned cursor in the scan progress (`discover_cursor`), so a request the host kills resumes from the last
 * saved cursor. Discovery ends when a step returns a null cursor.
 *
 * The host can kill a request after a step's writes and before the runner saves the cursor, so a step may be
 * run again from the same cursor. A step whose writes mark items as found must queue those items itself
 * (through ScanContext::queue()) before those writes, instead of returning them, so a replay never loses one.
 */
interface ResumableDiscover {
	/**
	 * Discovers work after the cursor until done or out of time (see ScanContext::deadline()). A step must
	 * make progress while ScanContext::must_progress() is true, even past the deadline. Items a step returns
	 * must not repeat items an earlier step returned.
	 *
	 * @param ScanContext $ctx    Context.
	 * @param int         $cursor Where the previous step stopped; 0 on the first step.
	 * @return array{items: array<int,array<string,mixed>>, cursor: int|null} Items to queue, and the new
	 *         cursor or null when discovery is complete.
	 */
	public function discover_step( ScanContext $ctx, int $cursor ): array;
}
