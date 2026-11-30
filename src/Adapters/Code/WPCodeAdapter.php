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

	/** The option WPCode keeps the snippets it runs in: location => snippets, each with its id and its code. */
	const CACHE = 'wpcode_snippets';

	/** Post meta: what WPCode's list held for a snippet Strata switched off while WPCode was off. */
	const HELD = '_strata_wpcode_listed';

	/**
	 * Saves the snippet's code, then sees that the list WPCode runs from holds the new code: WPCode rebuilds
	 * it when it is active, and Strata changes the snippet's own entries when it is not.
	 *
	 * @param string $native_id Post id.
	 * @param string $code      Code.
	 */
	public function write_code( string $native_id, string $code ): bool {
		if ( ! $this->write_post_content( $native_id, $code ) ) {
			return false;
		}
		if ( ! $this->rebuild_cache() ) {
			$this->recode( (int) $native_id, $code );
		}
		return true;
	}

	/**
	 * Switches the snippet off or on, then sees that the list WPCode runs from agrees: without that a snippet
	 * set to draft goes on running from the list. WPCode rebuilds the list when it is active. When it is
	 * switched off nobody does, and WPCode would run the old list the moment it is switched on again, so
	 * Strata takes the snippet out of the list itself and keeps what it took for the way back.
	 *
	 * @param string $native_id Post id.
	 * @param bool   $on        Enable.
	 */
	public function set_enabled( string $native_id, bool $on ): bool {
		if ( ! parent::set_enabled( $native_id, $on ) ) {
			return false;
		}
		if ( $this->rebuild_cache() ) {
			// WPCode listed the snippet as it is now: an entry kept from an earlier switch off is out of date.
			delete_post_meta( (int) $native_id, self::HELD );
		} elseif ( $on ) {
			$this->relist( (int) $native_id );
		} else {
			$this->unlist( (int) $native_id );
		}
		return true;
	}

	/**
	 * Whether the site prints something compiled from the snippet's code and not the code itself. WPCode
	 * compiles an SCSS snippet in the browser when it is saved and prints that CSS (`_wpcode_compiled_code`):
	 * a change to the source alone would not show, and Strata cannot compile SCSS.
	 *
	 * @param string $native_id Post id.
	 */
	public function compiled( string $native_id ): bool {
		return 'scss' === $this->term( (int) $native_id, 'wpcode_type', 'html' );
	}

	/**
	 * Takes a snippet out of the list WPCode runs from and keeps its entries on the snippet. A site where
	 * WPCode kept no list gets none.
	 *
	 * @param int $id Post id.
	 */
	private function unlist( int $id ): void {
		$list = get_option( self::CACHE, null );
		if ( ! is_array( $list ) ) {
			return;
		}
		$held = array();
		foreach ( $list as $location => $snippets ) {
			if ( ! is_array( $snippets ) ) {
				continue;
			}
			foreach ( $snippets as $key => $snippet ) {
				if ( is_array( $snippet ) && (int) ( $snippet['id'] ?? 0 ) === $id ) {
					$held[ $location ][] = $snippet;
					unset( $snippets[ $key ] );
				}
			}
			$list[ $location ] = array_values( $snippets );
		}
		if ( array() === $held ) {
			return;
		}
		update_option( self::CACHE, $list );
		// Post meta is unslashed on the way in.
		update_post_meta( $id, self::HELD, wp_slash( $held ) );
	}

	/**
	 * Puts back the entries unlist() kept, where the list does not hold the snippet already.
	 *
	 * @param int $id Post id.
	 */
	private function relist( int $id ): void {
		$held = get_post_meta( $id, self::HELD, true );
		delete_post_meta( $id, self::HELD );
		$list = get_option( self::CACHE, null );
		if ( ! is_array( $held ) || ! is_array( $list ) ) {
			return;
		}
		$changed = false;
		foreach ( $held as $location => $snippets ) {
			$there = is_array( $list[ $location ] ?? null ) ? $list[ $location ] : array();
			foreach ( $there as $snippet ) {
				if ( is_array( $snippet ) && (int) ( $snippet['id'] ?? 0 ) === $id ) {
					continue 2;
				}
			}
			foreach ( (array) $snippets as $snippet ) {
				$there[] = $snippet;
				$changed = true;
			}
			$list[ $location ] = $there;
		}
		if ( $changed ) {
			update_option( self::CACHE, $list );
		}
	}

	/**
	 * Gives the snippet's entries in the list WPCode runs from the code just saved.
	 *
	 * @param int    $id   Post id.
	 * @param string $code Code.
	 */
	private function recode( int $id, string $code ): void {
		$list = get_option( self::CACHE, null );
		if ( ! is_array( $list ) ) {
			return;
		}
		$changed = false;
		foreach ( $list as $location => $snippets ) {
			foreach ( is_array( $snippets ) ? $snippets : array() as $key => $snippet ) {
				if ( is_array( $snippet ) && (int) ( $snippet['id'] ?? 0 ) === $id && ( $snippet['code'] ?? null ) !== $code ) {
					$list[ $location ][ $key ]['code'] = $code;
					$changed                           = true;
				}
			}
		}
		if ( $changed ) {
			update_option( self::CACHE, $list );
		}
	}

	/**
	 * Asks WPCode, when it is active, to rebuild the list of snippets it runs from, the way WPCode does after
	 * its own save (`WPCode_Snippet::rebuild_cache()`; run against WPCode 2.4.2 on 2026-11-14).
	 *
	 * @return bool Whether WPCode rebuilt its list.
	 */
	protected function rebuild_cache(): bool {
		if ( function_exists( 'wpcode' ) ) {
			$wpcode = wpcode();
			if ( is_object( $wpcode ) && isset( $wpcode->cache ) && is_object( $wpcode->cache ) && method_exists( $wpcode->cache, 'cache_all_loaded_snippets' ) ) {
				$wpcode->cache->cache_all_loaded_snippets();
				return true;
			}
		}
		return false;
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
