<?php
/**
 * Redirect rules as CSV.
 *
 * @package Strata
 */

namespace Strata\Adapters\Redirect;

defined( 'ABSPATH' ) || exit;

use Strata\Domain\Redirect;
use Strata\Rest\ExportController;

/**
 * Writes every rule from every redirect source as one CSV: from, to, code, source, enabled, pattern.
 */
final class RedirectCsv {
	/** Column names, in order. */
	const COLUMNS = array( 'from', 'to', 'code', 'source', 'enabled', 'pattern' );

	/**
	 * CSV text with a header row and one row per rule. Cells are guarded against spreadsheet formulas.
	 *
	 * @param Redirect[] $rules Rules.
	 */
	public static function export( array $rules ): string {
		$out = implode( ',', self::COLUMNS ) . "\n";
		foreach ( $rules as $r ) {
			$row  = array(
				$r->from,
				$r->to,
				(string) $r->code,
				RedirectSources::LABELS[ $r->source ] ?? $r->source,
				$r->enabled ? 'yes' : 'no',
				$r->regex ? 'yes' : 'no',
			);
			$out .= implode( ',', array_map( array( ExportController::class, 'cell' ), $row ) ) . "\n";
		}
		return $out;
	}
}
