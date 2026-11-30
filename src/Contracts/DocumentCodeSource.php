<?php
/**
 * Code source read one document at a time.
 *
 * @package Strata
 */

namespace Strata\Contracts;

defined( 'ABSPATH' ) || exit;

use Strata\Domain\CodeUnit;

/**
 * A code source whose units live inside documents that are costly to read (Elementor data). The code
 * inventory queues one item per document instead of one per unit: discovering lists documents without
 * reading them, and each item reads its document once and yields every unit in it.
 */
interface DocumentCodeSource {
	/**
	 * Ids of the documents that may hold units, without reading them.
	 *
	 * @return iterable<string>
	 */
	public function list_document_ids(): iterable;

	/**
	 * Every unit of one document, reading it once. The units are the ones list_units() yields for it.
	 *
	 * @param string $document Document id from list_document_ids().
	 * @return iterable<CodeUnit>
	 */
	public function units_of_document( string $document ): iterable;
}
