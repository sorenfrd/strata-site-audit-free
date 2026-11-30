<?php
/**
 * Remove every block of one type from post content.
 *
 * @package Strata
 */

namespace Strata\Fixes\Fixers;

defined( 'ABSPATH' ) || exit;

use Strata\Adapters\Builder\BlockMarkup;
use Strata\Contracts\OfferableFixer;
use Strata\Domain\Finding;

/**
 * Takes one block type, with whatever it contains, out of the content of every post, page, synced pattern
 * and block template that uses it. Revisions and trashed posts are left alone. Posts keep a revision, and
 * Undo puts back every post not edited since. A block that holds other blocks goes with everything inside
 * it, and only after the person confirms that in the dialog that counts what goes. The generic layout blocks
 * (group, columns, cover, query, template parts) are never removed from every post.
 */
class RemoveBlockFixer extends PlaceRemovalFixer implements OfferableFixer {
	/** Type. */
	public function type(): string {
		return 'remove-block';
	}

	/**
	 * Not offered for a layout block.
	 *
	 * @param Finding $f Finding.
	 */
	public function offerable( Finding $f ): bool {
		return ! BlockMarkup::is_layout( $this->block( $f ) );
	}

	/**
	 * Refuses a layout block, and a block holding other blocks until the person confirms they go too.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function refusal( Finding $f, array $args ): ?string {
		$name = $this->block( $f );
		if ( BlockMarkup::is_layout( $name ) ) {
			/* translators: %s: block name. */
			return sprintf( __( 'Strata does not remove "%s" from every post: it is a layout container that structures whole pages, so removing it everywhere would remove most of their content. Edit the posts in the block editor instead.', 'strata-site-audit' ), $name );
		}
		$why = parent::refusal( $f, $args );
		if ( null !== $why ) {
			return $why;
		}
		return $this->nested_refusal( $f, $args );
	}

	/**
	 * Block name of a finding.
	 *
	 * @param Finding $f Finding.
	 */
	private function block( Finding $f ): string {
		return (string) ( $f->evidence['name'] ?? $f->evidence['key'] ?? '' );
	}

	/**
	 * Every post whose content mentions the block.
	 *
	 * @param Finding $f Finding.
	 * @return array<int,array<string,mixed>>
	 */
	protected function candidates( Finding $f ): array {
		global $wpdb;
		$name = $this->block( $f );
		if ( '' === $name ) {
			return array();
		}
		$needles = BlockMarkup::needles( $name );
		$first   = '%' . $wpdb->esc_like( $needles[0] ) . '%';
		$second  = '%' . $wpdb->esc_like( $needles[1] ?? $needles[0] ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a live search of post content; results must not be cached.
		$ids = (array) $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type <> 'revision' AND post_status NOT IN ('auto-draft','trash','inherit') AND ( post_content LIKE %s OR post_content LIKE %s ) ORDER BY ID ASC",
				$first,
				$second
			)
		);
		$out = array();
		foreach ( $ids as $id ) {
			$out[] = array(
				'kind' => 'post_content',
				'id'   => (int) $id,
			);
		}
		return $out;
	}

	/**
	 * The content without the block.
	 *
	 * @param string              $raw   Raw value.
	 * @param Finding             $f     Finding.
	 * @param array<string,mixed> $place Place.
	 * @return array{value:string,removed:int,nested:array{holders:int,counts:array<string,int>}}
	 */
	protected function without( string $raw, Finding $f, array $place ): ?array {
		$name = $this->block( $f );
		return BlockMarkup::without( $raw, $name ) + array( 'nested' => BlockMarkup::nested( $raw, $name ) );
	}

	/**
	 * Message after a fix.
	 *
	 * @param int $instances Instances removed.
	 * @param int $places    Places written.
	 */
	protected function done_message( int $instances, int $places ): string {
		return sprintf(
			/* translators: 1: number of blocks, 2: number of places. */
			_n( 'Removed %1$d block from %2$s.', 'Removed %1$d blocks from %2$s.', $instances, 'strata-site-audit' ),
			$instances,
			/* translators: %d: number of places. */
			sprintf( _n( '%d place', '%d places', $places, 'strata-site-audit' ), $places )
		);
	}

	/**
	 * Message after an undo.
	 */
	protected function restored_message(): string {
		return __( 'Blocks restored.', 'strata-site-audit' );
	}
}
