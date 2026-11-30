<?php
/**
 * WPCode (Insert Headers and Footers) snippets.
 *
 * @package Strata
 */

namespace Strata\Adapters\Code;

defined( 'ABSPATH' ) || exit;

use Strata\Contracts\WritableCodeSource;
use Strata\Domain\CodeUnit;

/**
 * WPCode snippets: post type wpcode, code in post_content, type in the wpcode_type taxonomy, location in
 * wpcode_location, priority in _wpcode_priority. Active means published. Not verified against source
 * (repository not reachable from the build sandbox).
 */
class WPCodeAdapter extends PostCodeAdapter implements WritableCodeSource {
	const LANGUAGES = array(
		'php'       => 'php',
		'css'       => 'css',
		'scss'      => 'css',
		'js'        => 'js',
		'html'      => 'html',
		'text'      => 'html',
		'universal' => 'html',
		'blocks'    => 'html',
	);

	/**
	 * Adapter id.
	 */
	public function id(): string {
		return 'wpcode';
	}

	/**
	 * Label.
	 */
	public function label(): string {
		return __( 'WPCode', 'strata-site-audit' );
	}

	/**
	 * Post type.
	 */
	protected function post_type(): string {
		return 'wpcode';
	}

	/**
	 * The snippet's code.
	 *
	 * @param string $native_id Post id.
	 */
	public function read_code( string $native_id ): ?string {
		return $this->read_post_content( $native_id );
	}

	/**
	 * Saves the snippet's code, then asks WPCode (when it is active) to rebuild the cache of loaded
	 * snippets it runs from. That cache method is not verified against WPCode's source.
	 *
	 * @param string $native_id Post id.
	 * @param string $code      Code.
	 */
	public function write_code( string $native_id, string $code ): bool {
		if ( ! $this->write_post_content( $native_id, $code ) ) {
			return false;
		}
		$this->rebuild_cache();
		return true;
	}

	/**
	 * Switches the snippet off or on, then asks WPCode to rebuild its cache, as after a write: without that a
	 * snippet set to draft could go on running from the list WPCode keeps.
	 *
	 * @param string $native_id Post id.
	 * @param bool   $on        Enable.
	 */
	public function set_enabled( string $native_id, bool $on ): bool {
		if ( ! parent::set_enabled( $native_id, $on ) ) {
			return false;
		}
		$this->rebuild_cache();
		return true;
	}

	/**
	 * Asks WPCode (when it is active) to rebuild the cache of loaded snippets it runs from. That cache method
	 * is not verified against WPCode's source: it is called only when it exists.
	 */
	protected function rebuild_cache(): void {
		if ( function_exists( 'wpcode' ) ) {
			$wpcode = wpcode();
			if ( is_object( $wpcode ) && isset( $wpcode->cache ) && is_object( $wpcode->cache ) && method_exists( $wpcode->cache, 'cache_all_loaded_snippets' ) ) {
				$wpcode->cache->cache_all_loaded_snippets();
			}
		}
	}

	/**
	 * The unit a post holds.
	 *
	 * @param \WP_Post $p Post.
	 */
	protected function unit_from_post( \WP_Post $p ): CodeUnit {
		$type     = $this->term( $p->ID, 'wpcode_type', 'html' );
		$location = $this->term( $p->ID, 'wpcode_location', 'everywhere' );
		return new CodeUnit(
			'wpcode:' . $p->ID,
			'wpcode',
			self::LANGUAGES[ $type ] ?? 'html',
			(string) $p->post_content,
			$location,
			'publish' === $p->post_status,
			(int) ( '' !== (string) get_post_meta( $p->ID, '_wpcode_priority', true ) ? get_post_meta( $p->ID, '_wpcode_priority', true ) : 10 ),
			admin_url( 'admin.php?page=wpcode-snippet-manager&snippet_id=' . $p->ID ),
			null,
			true,
			'' === $p->post_title ? '#' . $p->ID : $p->post_title
		);
	}

	/**
	 * First term slug, read from the term tables so it works when WPCode is inactive.
	 *
	 * @param int    $post_id  Post.
	 * @param string $taxonomy Taxonomy.
	 * @param string $default  Default.
	 */
	private function term( int $post_id, string $taxonomy, string $default ): string {
		global $wpdb;
		$slug = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT t.slug FROM {$wpdb->terms} t
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id AND tt.taxonomy = %s
				INNER JOIN {$wpdb->term_relationships} tr ON tr.term_taxonomy_id = tt.term_taxonomy_id AND tr.object_id = %d
				LIMIT 1",
				$taxonomy,
				$post_id
			)
		);
		return null === $slug ? $default : (string) $slug;
	}
}
