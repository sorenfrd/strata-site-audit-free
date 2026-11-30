<?php
/**
 * Remove one Elementor widget instance.
 *
 * @package Strata
 */

namespace Strata\Fixes\Fixers;

defined( 'ABSPATH' ) || exit;

use Strata\Adapters\Builder\ElementorData;
use Strata\Domain\Finding;

/**
 * Takes one element, by its id, out of one post's Elementor data: a Custom HTML or Shortcode widget, for
 * example. The post keeps a copy for Undo, and its Elementor CSS is built again.
 */
class RemoveElementFixer extends RemoveWidgetFixer {
	/** Type. */
	public function type(): string {
		return 'remove-element';
	}

	/**
	 * The post's `_elementor_data` row, when it mentions the element id.
	 *
	 * @param Finding $f Finding.
	 * @return array<int,array<string,mixed>>
	 */
	protected function candidates( Finding $f ): array {
		global $wpdb;
		$post = (int) ( $f->evidence['post_id'] ?? 0 );
		$node = (string) ( $f->evidence['node_id'] ?? '' );
		if ( $post <= 0 || '' === $node ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a live read of builder data; results must not be cached.
		$mid = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT m.meta_id FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
				WHERE m.post_id = %d AND m.meta_key = '_elementor_data' AND p.post_status NOT IN ('auto-draft','trash','inherit') AND m.meta_value LIKE %s
				ORDER BY m.meta_id ASC LIMIT 1",
				$post,
				'%' . $wpdb->esc_like( (string) wp_json_encode( $node ) ) . '%'
			)
		);
		return null === $mid ? array() : array(
			array(
				'kind' => 'postmeta',
				'id'   => $post,
				'mid'  => (int) $mid,
				'key'  => '_elementor_data',
			),
		);
	}

	/**
	 * The data without the element.
	 *
	 * @param string              $raw   Raw value.
	 * @param Finding             $f     Finding.
	 * @param array<string,mixed> $place Place.
	 * @return array{value:string,removed:int}|null
	 */
	protected function without( string $raw, Finding $f, array $place ): ?array {
		return ElementorData::without( $raw, ElementorData::element_id( (string) ( $f->evidence['node_id'] ?? '' ), (string) ( $f->evidence['widget'] ?? '' ) ) );
	}

	/**
	 * One widget by its id (a Custom HTML or Shortcode widget, which holds no elements) is never a whole widget
	 * type: the layout and nested checks of Remove from all pages do not apply.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	protected function container_refusal( Finding $f, array $args ): ?string {
		return null;
	}

	/**
	 * One widget by its id: always offered when its fix is.
	 *
	 * @param Finding $f Finding.
	 */
	protected function layout_type( Finding $f ): bool {
		return false;
	}

	/**
	 * Message after a fix.
	 *
	 * @param int $instances Instances removed.
	 * @param int $places    Places written.
	 */
	protected function done_message( int $instances, int $places ): string {
		return __( 'Widget removed.', 'strata-site-audit' );
	}

	/**
	 * Message after an undo.
	 */
	protected function restored_message(): string {
		return __( 'Widget restored.', 'strata-site-audit' );
	}
}
