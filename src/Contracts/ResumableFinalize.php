<?php
/**
 * Resumable finalize contract.
 *
 * @package Strata
 */

namespace Strata\Contracts;

defined( 'ABSPATH' ) || exit;

use Strata\Domain\ScanContext;

/**
 * A scanner whose finalize can run across several batches. ScanRunner calls finalize_step() instead of
 * finalize(), with the batch deadline set on the context, and keeps the returned cursor in the scan
 * progress, so a request the host kills resumes from the last saved cursor. The module is finished only
 * when a step returns null.
 */
interface ResumableFinalize {
	/**
	 * Does finalize work after the cursor until done or out of time (see ScanContext::deadline()). A step
	 * must handle at least one unit of work while ScanContext::must_progress() is true, even past the
	 * deadline. Return a cursor only when stopping for time: the runner ends the batch and calls again
	 * with that cursor in the next one.
	 *
	 * @param ScanContext $ctx    Context.
	 * @param int         $cursor Where the previous step stopped; 0 on the first step.
	 * @return int|null The new cursor, or null when finalize is complete.
	 */
	public function finalize_step( ScanContext $ctx, int $cursor ): ?int;
}
