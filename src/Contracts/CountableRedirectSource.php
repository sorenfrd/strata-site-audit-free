<?php
/**
 * Countable redirect source contract.
 *
 * @package Strata
 */

namespace Strata\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A redirect source that can count its rules without loading them. Optional: a report that only needs numbers
 * asks for the count when the source has it and lists the rules when it does not.
 */
interface CountableRedirectSource {
	/**
	 * How many rules list_redirects() returns, or how many of them are enabled or are regular expressions.
	 * Zero when the source is not active or its storage is missing; never a database error.
	 *
	 * @param bool $enabled_only Count only the rules that are on.
	 * @param bool $regex_only   Count only the rules whose source is a regular expression.
	 */
	public function count( bool $enabled_only = false, bool $regex_only = false ): int;
}
