<?php
/**
 * A fix whose effect can be checked on the live site.
 *
 * @package Strata
 */

namespace Strata\Contracts;

defined( 'ABSPATH' ) || exit;

use Strata\Domain\Finding;
use Strata\Domain\FixResult;

/**
 * After such a fix has succeeded, Strata asks for one page as a visitor and looks whether the change shows
 * (Fixes\LiveVerify). The fixer only says where to look and for what; it makes no request itself.
 */
interface VerifiableFixer extends Fixer {
	/**
	 * Where to look and for what, or null when this run cannot be checked (no public page, nothing to look for).
	 *
	 * - `url`: the page to ask for, or for `redirects_to` the address that should redirect.
	 * - `kind`: one of the LiveVerify kinds (NO_LINK, NO_TEXT, NO_EMPTY_ALT, REDIRECTS_TO).
	 * - `needle`: what must be gone, or for `redirects_to` the address the redirect must end on.
	 *
	 * @param Finding             $f      Finding.
	 * @param array<string,mixed> $args   The fix's arguments.
	 * @param FixResult           $result Its result.
	 * @return array{url:string,kind:string,needle:string}|null
	 */
	public function verify_target( Finding $f, array $args, FixResult $result ): ?array;
}
