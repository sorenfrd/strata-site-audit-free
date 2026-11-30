<?php
/**
 * Elementor Pro Custom Code.
 *
 * @package Strata
 */

namespace Strata\Adapters\Code;

defined( 'ABSPATH' ) || exit;

use Strata\Adapters\Builder\ElementorData;
use Strata\Contracts\WritableCodeSource;
use Strata\Domain\CodeUnit;

/**
 * Elementor Pro "Custom Code" snippets (post type elementor_snippet).
 */
class ElementorCustomCodeAdapter extends PostCodeAdapter implements WritableCodeSource {
	/**
	 * Adapter id.
	 */
	public function id(): string {
		return 'elementor-custom-code';
	}

	/**
	 * Label.
	 */
	public function label(): string {
		return __( 'Elementor Custom Code', 'strata-site-audit' );
	}

	/**
	 * Post type.
	 */
	protected function post_type(): string {
		return 'elementor_snippet';
	}

	/**
	 * The snippet's code from its _elementor_code meta.
	 *
	 * @param string $native_id Post id.
	 */
	public function read_code( string $native_id ): ?string {
		$post = $this->own_post( $native_id );
		return null === $post ? null : (string) get_post_meta( $post->ID, '_elementor_code', true );
	}

	/**
	 * Saves the snippet's code.
	 *
	 * @param string $native_id Post id.
	 * @param string $code      Code.
	 */
	public function write_code( string $native_id, string $code ): bool {
		$post = $this->own_post( $native_id );
		if ( null === $post ) {
			return false;
		}
		update_post_meta( $post->ID, '_elementor_code', wp_slash( $code ) );
		ElementorData::clear_post_css( (int) $post->ID );
		return (string) get_post_meta( $post->ID, '_elementor_code', true ) === $code;
	}

	/**
	 * The unit a post holds.
	 *
	 * @param \WP_Post $p Post.
	 */
	protected function unit_from_post( \WP_Post $p ): CodeUnit {
		return new CodeUnit(
			'elementor-custom-code:' . $p->ID,
			'elementor-custom-code',
			'html',
			(string) get_post_meta( $p->ID, '_elementor_code', true ),
			(string) get_post_meta( $p->ID, '_elementor_location', true ),
			'publish' === $p->post_status,
			(int) ( '' !== (string) get_post_meta( $p->ID, '_elementor_priority', true ) ? get_post_meta( $p->ID, '_elementor_priority', true ) : 1 ),
			$this->edit_url( $p->ID ),
			null,
			true,
			'' === $p->post_title ? '#' . $p->ID : $p->post_title
		);
	}
}
