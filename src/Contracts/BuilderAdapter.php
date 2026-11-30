<?php
/**
 * Page builder adapter contract.
 *
 * @package Strata
 */

namespace Strata\Contracts;

defined( 'ABSPATH' ) || exit;

use Strata\Domain\Asset;
use Strata\Domain\Node;

/**
 * Reads one page builder's storage.
 */
interface BuilderAdapter {
	/**
	 * Adapter id.
	 */
	public function id(): string;

	/**
	 * Whether this builder has data on the site.
	 */
	public function is_active(): bool;

	/**
	 * Post IDs of documents built with this builder.
	 *
	 * @return iterable<int>
	 */
	public function list_documents(): iterable;

	/**
	 * Document tree, or null when empty.
	 *
	 * @param int $post_id Post id.
	 * @throws \UnexpectedValueException On unreadable data.
	 */
	public function parse_document( int $post_id ): ?\Strata\Domain\Node;

	/**
	 * Library assets (templates, globals, reusable blocks).
	 *
	 * @return Asset[]
	 */
	public function list_assets(): array;

	/**
	 * Display conditions per template id.
	 *
	 * @return array<int,string[]>
	 */
	public function conditions(): array;
}
