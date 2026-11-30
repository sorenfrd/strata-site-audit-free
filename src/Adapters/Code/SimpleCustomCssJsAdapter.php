<?php
/**
 * Simple Custom CSS and JS.
 *
 * @package Strata
 */

namespace Strata\Adapters\Code;

defined( 'ABSPATH' ) || exit;

use Strata\Domain\CodeUnit;

/**
 * Simple Custom CSS and JS: post type custom-css-js with an "options" meta array (language, type, side, linking,
 * priority). The plugin prints only published codes whose _active meta is not "no", and reads them from the
 * "custom-css-js-tree" option, which it rebuilds when a code is saved, trashed or switched. Its own switch keeps
 * the code published and sets _active, so that is what Strata sets; a draft (how Strata used to disable a code)
 * still reads as off.
 */
class SimpleCustomCssJsAdapter extends PostCodeAdapter {
	/**
	 * Option holding the codes the plugin prints, by place.
	 */
	const TREE_OPTION = 'custom-css-js-tree';

	/**
	 * Adapter id.
	 */
	public function id(): string {
		return 'simple-css-js';
	}

	/**
	 * Label.
	 */
	public function label(): string {
		return __( 'Simple Custom CSS and JS', 'strata-site-audit' );
	}

	/**
	 * Post type.
	 */
	protected function post_type(): string {
		return 'custom-css-js';
	}

	/**
	 * The unit a post holds.
	 *
	 * @param \WP_Post $p Post.
	 */
	protected function unit_from_post( \WP_Post $p ): CodeUnit {
		$o    = get_post_meta( $p->ID, 'options', true );
		$o    = is_array( $o ) ? $o : array();
		$lang = in_array( $o['language'] ?? '', array( 'css', 'js', 'html' ), true ) ? $o['language'] : 'css';
		return new CodeUnit(
			'simple-css-js:' . $p->ID,
			'simple-css-js',
			$lang,
			(string) $p->post_content,
			trim( ( $o['side'] ?? 'frontend' ) . ' ' . ( $o['type'] ?? 'header' ) ),
			'publish' === $p->post_status && 'no' !== get_post_meta( $p->ID, '_active', true ),
			(int) ( $o['priority'] ?? 5 ),
			$this->edit_url( $p->ID ),
			null,
			true,
			'' === $p->post_title ? '#' . $p->ID : $p->post_title
		);
	}

	/**
	 * Switches a code on or off the way the plugin does: _active meta, and the tree it prints from. Switching on
	 * also publishes a code an earlier Strata fix left as a draft.
	 *
	 * @param string $native_id Post id.
	 * @param bool   $on        Enable.
	 */
	public function set_enabled( string $native_id, bool $on ): bool {
		$post = $this->own_post( $native_id );
		if ( null === $post ) {
			return false;
		}
		if ( $on && 'publish' !== $post->post_status ) {
			$result = wp_update_post(
				array(
					'ID'          => $post->ID,
					'post_status' => 'publish',
				),
				true
			);
			if ( is_wp_error( $result ) ) {
				return false;
			}
		}
		update_post_meta( $post->ID, '_active', $on ? 'yes' : 'no' );
		$this->update_tree( $post->ID, $on );
		return true;
	}

	/**
	 * Adds a code to, or removes it from, the plugin's tree of codes to print, leaving every other code as it is.
	 *
	 * @param int  $id Post id.
	 * @param bool $on Add when true.
	 */
	private function update_tree( int $id, bool $on ): void {
		$tree = get_option( self::TREE_OPTION, array() );
		$tree = is_array( $tree ) ? $tree : array();
		foreach ( $tree as $branch => $files ) {
			if ( ! is_array( $files ) ) {
				continue; // Flags such as "jquery".
			}
			$files = array_values(
				array_filter(
					$files,
					static function ( $file ) use ( $id ) {
						return 1 !== preg_match( '/^' . $id . '\.(css|js|html)(\?|$)/', (string) $file );
					}
				)
			);
			if ( array() === $files ) {
				unset( $tree[ $branch ] );
			} else {
				$tree[ $branch ] = $files;
			}
		}
		if ( $on ) {
			// Branch names and defaults as the plugin's own build_search_tree() and options_save_meta_box_data()
			// write them (custom-css-js 3.x, includes/admin-screens.php): linking defaults to "internal", and to
			// "both" for HTML. The "jquery" flag and the block editor files (block_js.js, block_css.css) are
			// not refreshed here; the plugin builds them again the next time one of its codes is saved. The
			// code is appended to its branch, where the plugin's rebuild would place it in its query order.
			// Strata does not ask the plugin to rebuild: build_search_tree() is private in CustomCSSandJS_Admin
			// (custom-css-js 3.54.3, read as a web page of plugins.svn.wordpress.org on 2026-10-11, not
			// downloaded). Inferred from that reading, not confirmed: the plugin keeps no reference to the object.
			$o       = get_post_meta( $id, 'options', true );
			$o       = is_array( $o ) ? $o : array();
			$lang    = in_array( $o['language'] ?? '', array( 'css', 'js', 'html' ), true ) ? $o['language'] : 'css';
			$linking = in_array( $o['linking'] ?? '', array( 'internal', 'external', 'both' ), true ) ? $o['linking'] : ( 'html' === $lang ? 'both' : 'internal' );
			$file    = $id . '.' . $lang . ( 'external' === $linking ? '?v=' . wp_rand( 1, 10000 ) : '' );
			$sides   = array_filter( array_map( 'trim', explode( ',', (string) ( $o['side'] ?? 'frontend' ) ) ) );
			$branch  = $lang . '-' . ( '' === ( $o['type'] ?? '' ) ? 'header' : $o['type'] ) . '-' . $linking;
			foreach ( array() === $sides ? array( 'frontend' ) : $sides as $side ) {
				$tree[ $side . '-' . $branch ][] = $file;
			}
		}
		update_option( self::TREE_OPTION, $tree );
	}
}
