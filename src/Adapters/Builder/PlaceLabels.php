<?php
/**
 * Names the posts builder assets live on.
 *
 * @package Strata
 */

namespace Strata\Adapters\Builder;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- read-only lookups of core tables for one page of posts.

/**
 * Title, kind ("Page", "Header template", "Global widget"), status and links of posts, read for a whole list
 * at once: one posts query and one meta query, whatever the number of posts.
 */
final class PlaceLabels {
	/**
	 * Words for an Elementor library post by its template type.
	 *
	 * @param string $type Template type, such as header or popup.
	 */
	public static function template_kind( string $type ): string {
		$labels = array(
			'header'          => __( 'Header template', 'strata-site-audit' ),
			'footer'          => __( 'Footer template', 'strata-site-audit' ),
			'popup'           => __( 'Popup', 'strata-site-audit' ),
			'widget'          => __( 'Global widget', 'strata-site-audit' ),
			'section'         => __( 'Section template', 'strata-site-audit' ),
			'container'       => __( 'Container template', 'strata-site-audit' ),
			'page'            => __( 'Page template', 'strata-site-audit' ),
			'single'          => __( 'Single template', 'strata-site-audit' ),
			'single-post'     => __( 'Single post template', 'strata-site-audit' ),
			'single-page'     => __( 'Single page template', 'strata-site-audit' ),
			'archive'         => __( 'Archive template', 'strata-site-audit' ),
			'search-results'  => __( 'Search results template', 'strata-site-audit' ),
			'error-404'       => __( '404 page template', 'strata-site-audit' ),
			'loop-item'       => __( 'Loop item template', 'strata-site-audit' ),
			'product'         => __( 'Product template', 'strata-site-audit' ),
			'product-archive' => __( 'Product archive template', 'strata-site-audit' ),
		);
		return $labels[ $type ] ?? __( 'Elementor template', 'strata-site-audit' );
	}

	/**
	 * Words for a post type.
	 *
	 * @param string $post_type Post type.
	 */
	public static function post_kind( string $post_type ): string {
		$own = array(
			'wp_block'         => __( 'Synced pattern', 'strata-site-audit' ),
			'wp_template'      => __( 'Block template', 'strata-site-audit' ),
			'wp_template_part' => __( 'Template part', 'strata-site-audit' ),
		);
		if ( isset( $own[ $post_type ] ) ) {
			return $own[ $post_type ];
		}
		$obj = get_post_type_object( $post_type );
		return $obj && isset( $obj->labels->singular_name ) ? (string) $obj->labels->singular_name : $post_type;
	}

	/**
	 * Every post described, keyed by post id, in the order given. Posts that do not exist are left out.
	 *
	 * @param int[] $ids Post ids.
	 * @return array<int,array{post_id:int,title:string,kind:string,type:string,template_type:string,status:string,url:string,edit_url:string,elementor:bool}>
	 */
	public static function describe( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( array() === $ids ) {
			return array();
		}
		_prime_post_caches( $ids, false, false );
		$in      = implode( ',', $ids );
		$builder = array();
		$types   = array();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is integers only.
		$rows = (array) $wpdb->get_results( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_key IN ('_elementor_edit_mode','_elementor_template_type') AND post_id IN ($in)", ARRAY_A );
		foreach ( $rows as $row ) {
			if ( '_elementor_edit_mode' === $row['meta_key'] && 'builder' === $row['meta_value'] ) {
				$builder[ (int) $row['post_id'] ] = true;
			} elseif ( '_elementor_template_type' === $row['meta_key'] ) {
				$types[ (int) $row['post_id'] ] = (string) $row['meta_value'];
			}
		}
		$out = array();
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! $post ) {
				continue;
			}
			$library   = 'elementor_library' === $post->post_type;
			$elementor = isset( $builder[ $id ] );
			$title     = html_entity_decode( get_the_title( $post ), ENT_QUOTES );
			if ( 'nav_menu_item' === $post->post_type ) {
				$out[ $id ] = array(
					'post_id'       => $id,
					'title'         => '' === $post->post_title ? __( 'Menu link', 'strata-site-audit' ) : $post->post_title,
					'kind'          => __( 'Menu link', 'strata-site-audit' ),
					'type'          => $post->post_type,
					'template_type' => '',
					'status'        => $post->post_status,
					'url'           => '',
					'edit_url'      => admin_url( 'nav-menus.php' ),
					'elementor'     => false,
				);
				continue;
			}
			$out[ $id ] = array(
				'post_id'       => $id,
				'title'         => '' === $title ? '#' . $id : $title,
				'kind'          => $library ? self::template_kind( $types[ $id ] ?? '' ) : self::post_kind( $post->post_type ),
				'type'          => $post->post_type,
				'template_type' => $types[ $id ] ?? '',
				'status'        => $post->post_status,
				'url'           => $library || 'publish' !== $post->post_status ? '' : (string) get_permalink( $post ),
				'edit_url'      => admin_url( 'post.php?post=' . $id . '&action=' . ( $elementor ? 'elementor' : 'edit' ) ),
				'elementor'     => $elementor,
			);
		}
		return $out;
	}

	/**
	 * The short words under a place: its kind, and how many instances it holds when more than one.
	 *
	 * @param array<string,mixed> $place     A described post.
	 * @param int                 $instances Instances on that post.
	 */
	public static function context( array $place, int $instances ): string {
		$kind = (string) ( $place['kind'] ?? '' );
		if ( $instances <= 1 ) {
			return $kind;
		}
		/* translators: 1: kind of place, such as Page or Header template, 2: number of instances there. */
		return sprintf( _n( '%1$s, %2$d instance', '%1$s, %2$d instances', $instances, 'strata-site-audit' ), $kind, $instances );
	}

	/**
	 * Evidence of where an asset is used, from its usages: the posts (ids, every one), found-on entries for
	 * the first $max posts, how many posts and how many instances.
	 *
	 * @param \Strata\Domain\Usage[] $usages Usages.
	 * @param int                    $max    Most found-on entries.
	 * @return array{posts:int[],found_on:array<int,array<string,mixed>>,found_count:int,instances:int}
	 */
	public static function evidence( array $usages, int $max ): array {
		$counts = array();
		foreach ( $usages as $u ) {
			if ( 'post' === $u->object_type ) {
				$counts[ $u->object_id ] = ( $counts[ $u->object_id ] ?? 0 ) + 1;
			}
		}
		return array(
			'posts'       => array_keys( $counts ),
			'found_on'    => self::found_on( $counts, $max ),
			'found_count' => count( $counts ),
			'instances'   => (int) array_sum( $counts ),
		);
	}

	/**
	 * Found-on entries for a finding, as the drawer's Where lists them: up to $max posts, each with title,
	 * address, kind and links.
	 *
	 * @param array<int,int> $instances Instances by post id, in the order to list.
	 * @param int            $max       Most entries.
	 * @return array<int,array<string,mixed>>
	 */
	public static function found_on( array $instances, int $max ): array {
		$ids = array_slice( array_keys( $instances ), 0, $max );
		$out = array();
		foreach ( self::describe( $ids ) as $id => $p ) {
			$out[] = array(
				'post_id'  => $id,
				'title'    => $p['title'],
				'url'      => $p['url'],
				'status'   => $p['status'],
				'element'  => self::context( $p, (int) $instances[ $id ] ),
				'edit_url' => $p['edit_url'],
			);
		}
		return $out;
	}
}
