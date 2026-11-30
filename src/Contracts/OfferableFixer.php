<?php
/**
 * Offerable fixer contract.
 *
 * @package Strata
 */

namespace Strata\Contracts;

defined( 'ABSPATH' ) || exit;

use Strata\Domain\Finding;

/**
 * A fixer that is not always available. Lists ask it before offering its button, so a screen never shows
 * a fix the server would refuse. The check must be cheap: it runs for every finding in a list.
 */
interface OfferableFixer extends Fixer {
	/**
	 * Whether to offer this fix for the finding right now.
	 *
	 * @param Finding $f Finding.
	 */
	public function offerable( Finding $f ): bool;
}
