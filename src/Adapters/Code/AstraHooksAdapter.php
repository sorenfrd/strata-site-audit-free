<?php
/**
 * Astra Pro Custom Layouts (hooks).
 *
 * @package Strata
 */

namespace Strata\Adapters\Code;

defined( 'ABSPATH' ) || exit;

use Strata\Contracts\WritableCodeSource;
use Strata\Domain\CodeUnit;

/**
 * Astra Pro Custom Layouts stored as astra-advanced-hook posts. Code lives in post_content; PHP runs only
 * when the ast-advanced-hook-with-php meta is enabled. Meta keys verified against public Astra docs only.
 */
class AstraHooksAdapter extends PostCodeAdapter implements WritableCodeSource {
	/**
	 * Adapter id.
	 */
	public function id(): string {
		return 'astra-hooks';
	}

	/**
	 * Label.
	 */
	public function label(): string {
		return __( 'Astra Custom Layouts', 'strata-site-audit' );
	}

	/**
	 * Post type.
	 */
	protected function post_type(): string {
		return 'astra-advanced-hook';
	}

	/**
	 * The layout's code.
	 *
	 * @param string $native_id Post id.
	 */
	public function read_code( string $native_id ): ?string {
		return $this->read_post_content( $native_id );
	}

	/**
	 * Saves the layout's code.
	 *
	 * @param string $native_id Post id.
	 * @param string $code      Code.
	 */
	public function write_code( string $native_id, string $code ): bool {
		return $this->write_post_content( $native_id, $code );
	}

	/**
	 * The unit a post holds.
	 *
	 * @param \WP_Post $p Post.
	 */
	protected function unit_from_post( \WP_Post $p ): CodeUnit {
		$php    = 'enabled' === get_post_meta( $p->ID, 'ast-advanced-hook-with-php', true );
		$action = (string) get_post_meta( $p->ID, 'ast-advanced-hook-action', true );
		$layout = (string) get_post_meta( $p->ID, 'ast-advanced-hook-layout', true );
		return new CodeUnit(
			'astra-hooks:' . $p->ID,
			'astra-hooks',
			$php ? 'php' : 'html',
			(string) $p->post_content,
			'' !== $action ? $action : ( '' !== $layout ? $layout : 'hooks' ),
			'publish' === $p->post_status,
			(int) ( '' !== (string) get_post_meta( $p->ID, 'ast-advanced-hook-priority', true ) ? get_post_meta( $p->ID, 'ast-advanced-hook-priority', true ) : 10 ),
			$this->edit_url( $p->ID ),
			null,
			true,
			'' === $p->post_title ? '#' . $p->ID : $p->post_title
		);
	}
}
