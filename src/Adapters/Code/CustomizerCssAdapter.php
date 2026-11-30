<?php
/**
 * Customizer Additional CSS.
 *
 * @package Strata
 */

namespace Strata\Adapters\Code;

defined( 'ABSPATH' ) || exit;

use Strata\Contracts\CodeSourceAdapter;
use Strata\Contracts\WritableCodeSource;
use Strata\Domain\CodeUnit;

/**
 * Additional CSS saved in the Customizer for the active theme.
 */
class CustomizerCssAdapter implements CodeSourceAdapter, WritableCodeSource {
	/**
	 * Adapter id.
	 */
	public function id(): string {
		return 'customizer';
	}

	/**
	 * Label.
	 */
	public function label(): string {
		return __( 'Customizer Additional CSS', 'strata-site-audit' );
	}

	/**
	 * Whether custom CSS exists.
	 */
	public function is_active(): bool {
		$post = wp_get_custom_css_post();
		return $post && '' !== trim( $post->post_content );
	}

	/**
	 * One unit.
	 *
	 * @return iterable<CodeUnit>
	 */
	public function list_units(): iterable {
		$post = wp_get_custom_css_post();
		if ( ! $post || '' === trim( $post->post_content ) ) {
			return;
		}
		yield new CodeUnit(
			'customizer:' . $post->ID,
			'customizer',
			'css',
			$post->post_content,
			'customizer',
			true,
			30,
			admin_url( 'customize.php?autofocus[section]=custom_css' ),
			null,
			false,
			__( 'Additional CSS', 'strata-site-audit' )
		);
	}

	/**
	 * The one unit, when the id is its post id.
	 *
	 * @param string $native_id Id.
	 */
	public function get_unit( string $native_id ): ?CodeUnit {
		foreach ( $this->list_units() as $unit ) {
			return 'customizer:' . $native_id === $unit->id ? $unit : null;
		}
		return null;
	}

	/**
	 * The Additional CSS post's content.
	 *
	 * @param string $native_id Post id.
	 */
	public function read_code( string $native_id ): ?string {
		$post = $this->post( $native_id );
		return null === $post ? null : (string) $post->post_content;
	}

	/**
	 * Saves the CSS through WordPress's own function, which keeps a revision.
	 *
	 * @param string $native_id Post id.
	 * @param string $code      CSS.
	 */
	public function write_code( string $native_id, string $code ): bool {
		$post = $this->post( $native_id );
		if ( null === $post ) {
			return false;
		}
		$result = wp_update_custom_css_post( $code, array( 'stylesheet' => $post->post_name ) );
		return ! is_wp_error( $result );
	}

	/**
	 * The custom_css post with this id.
	 *
	 * @param string $native_id Post id.
	 */
	private function post( string $native_id ): ?\WP_Post {
		$post = ctype_digit( $native_id ) ? get_post( (int) $native_id ) : null;
		return $post instanceof \WP_Post && 'custom_css' === $post->post_type ? $post : null;
	}

	/**
	 * Not supported.
	 *
	 * @param string $native_id Id.
	 * @param bool   $on        State.
	 * @throws \LogicException Always.
	 */
	public function set_enabled( string $native_id, bool $on ): bool {
		throw new \LogicException( 'Customizer CSS cannot be toggled.' );
	}
}
