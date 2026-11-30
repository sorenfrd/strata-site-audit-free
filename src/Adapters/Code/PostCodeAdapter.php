<?php
/**
 * Base for code sources stored as posts.
 *
 * @package Strata
 */

namespace Strata\Adapters\Code;

defined( 'ABSPATH' ) || exit;

use Strata\Contracts\CodeSourceAdapter;
use Strata\Domain\CodeUnit;

/**
 * Code stored as posts of one type, enabled when published. Toggling switches publish and draft.
 */
abstract class PostCodeAdapter implements CodeSourceAdapter {
	/**
	 * Post type holding the code.
	 */
	abstract protected function post_type(): string;

	/**
	 * Whether posts of this type exist.
	 */
	public function is_active(): bool {
		global $wpdb;
		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND post_status IN ('publish','draft','private') LIMIT 1", $this->post_type() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Posts of this type, or the one post with the given id.
	 *
	 * @param int|null $id Post id, null for all.
	 * @return \WP_Post[]
	 */
	protected function posts( ?int $id = null ): array {
		$args = array(
			'post_type'      => $this->post_type(),
			'post_status'    => array( 'publish', 'draft', 'private' ),
			'posts_per_page' => -1,
			'orderby'        => 'ID',
			'order'          => 'ASC',
		);
		if ( null !== $id ) {
			$args['post__in'] = array( $id );
		}
		return get_posts( $args );
	}

	/**
	 * The unit a post holds.
	 *
	 * @param \WP_Post $p Post.
	 */
	abstract protected function unit_from_post( \WP_Post $p ): CodeUnit;

	/**
	 * Units.
	 *
	 * @return iterable<CodeUnit>
	 */
	public function list_units(): iterable {
		foreach ( $this->posts() as $p ) {
			yield $this->unit_from_post( $p );
		}
	}

	/**
	 * One unit by post id, loading only that post.
	 *
	 * @param string $native_id Post id.
	 */
	public function get_unit( string $native_id ): ?CodeUnit {
		if ( ! ctype_digit( $native_id ) || (int) $native_id <= 0 ) {
			return null;
		}
		foreach ( $this->posts( (int) $native_id ) as $p ) {
			return $this->unit_from_post( $p );
		}
		return null;
	}

	/**
	 * Publishes or drafts the post.
	 *
	 * @param string $native_id Post id.
	 * @param bool   $on        Enable.
	 */
	public function set_enabled( string $native_id, bool $on ): bool {
		$post = get_post( (int) $native_id );
		if ( ! $post || $post->post_type !== $this->post_type() ) {
			return false;
		}
		$result = wp_update_post(
			array(
				'ID'          => $post->ID,
				'post_status' => $on ? 'publish' : 'draft',
			),
			true
		);
		return ! is_wp_error( $result );
	}

	/**
	 * The post's content, for adapters whose code lives there.
	 *
	 * @param string $native_id Post id.
	 */
	protected function read_post_content( string $native_id ): ?string {
		$post = $this->own_post( $native_id );
		return null === $post ? null : (string) $post->post_content;
	}

	/**
	 * Replaces the post's content (a revision is kept when the post type has revisions).
	 *
	 * @param string $native_id Post id.
	 * @param string $code      New content.
	 */
	protected function write_post_content( string $native_id, string $code ): bool {
		$post = $this->own_post( $native_id );
		if ( null === $post ) {
			return false;
		}
		// wp_update_post() unslashes what it is given.
		$result = wp_update_post(
			array(
				'ID'           => $post->ID,
				'post_content' => wp_slash( $code ),
			),
			true
		);
		return ! is_wp_error( $result );
	}

	/**
	 * A post of this adapter's type by id, or null.
	 *
	 * @param string $native_id Post id.
	 */
	protected function own_post( string $native_id ): ?\WP_Post {
		$post = ctype_digit( $native_id ) ? get_post( (int) $native_id ) : null;
		return $post instanceof \WP_Post && $post->post_type === $this->post_type() ? $post : null;
	}

	/**
	 * Edit link.
	 *
	 * @param int $id Post id.
	 */
	protected function edit_url( int $id ): string {
		return admin_url( 'post.php?post=' . $id . '&action=edit' );
	}
}
