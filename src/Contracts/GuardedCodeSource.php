<?php
/**
 * Code source that decides who may read and change its code.
 *
 * @package Strata
 */

namespace Strata\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A code source whose code only some users may read or change, whatever Strata's own capability says. Scans read
 * every unit (cron and WP-CLI have no user); this is asked only before code is handed to a user or changed for one.
 * Generic code asks through Strata\Adapters\Code\CodeAccess, which finds the source by its id.
 */
interface GuardedCodeSource {
	/**
	 * Why the current user may not read the code of a unit or change it, or null when they may.
	 *
	 * @param string $native_id Id inside the source.
	 * @return string|null A Strata\Adapters\Code\CodeAccess code, or null.
	 */
	public static function refusal( string $native_id ): ?string;

	/**
	 * A short name for the group of units that refusal() answers alike for one user, so a list asks once for
	 * each group and not once for each unit. Two ids with the same name always get the same refusal() answer.
	 *
	 * @param string $native_id Id inside the source.
	 */
	public static function access_kind( string $native_id ): string;
}
