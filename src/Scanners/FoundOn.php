<?php
/**
 * Helpers for found-on entries of link rows.
 *
 * @package Strata
 */

namespace Strata\Scanners;

defined( 'ABSPATH' ) || exit;

use Strata\Repository\LinkRepository;

/**
 * Resolves the posts a link was found on and counts the pages it appears on. url_to_postid() results are
 * cached for the request and shared by every instance (the link findings and the external link check
 * resolve the same pages), up to MAX_CACHED addresses.
 */
class FoundOn {
	/** Addresses kept in the request cache; past this it starts over, so long CLI runs stay bounded. */
	const MAX_CACHED = 5000;

	/** @var array<string,int> */
	private static $post_ids = array();

	/**
	 * Empties the request cache.
	 */
	public static function forget(): void {
		self::$post_ids = array();
	}

	/**
	 * Adds post ids to found-on entries that point at a page of this site.
	 *
	 * @param array<int,array<string,mixed>> $found Found-on entries.
	 * @return array<int,array<string,mixed>>
	 */
	public function with_post_ids( array $found ): array {
		foreach ( $found as $i => $f ) {
			if ( ! empty( $f['post_id'] ) || empty( $f['url'] ) ) {
				continue;
			}
			$url = (string) $f['url'];
			if ( ! isset( self::$post_ids[ $url ] ) ) {
				if ( count( self::$post_ids ) >= self::MAX_CACHED ) {
					self::$post_ids = array();
				}
				self::$post_ids[ $url ] = (int) url_to_postid( $url );
			}
			if ( self::$post_ids[ $url ] > 0 ) {
				$found[ $i ]['post_id'] = self::$post_ids[ $url ];
			}
		}
		return $found;
	}

	/**
	 * Distinct pages an item appears on, among the entries Strata kept: the builder pass and the crawl finding
	 * the same page count once. Pages past the kept list are not counted (Strata cannot tell them apart from
	 * repeats); more() says whether there are any.
	 *
	 * @param array<int,array<string,mixed>> $found Found-on entries.
	 * @param int                            $total Unused; kept for callers that pass the row's found_count.
	 */
	public function reach( array $found, int $total = 0 ): int {
		unset( $total );
		$pages = array();
		foreach ( $found as $f ) {
			$pages[ LinkRepository::page_key( (array) $f ) ] = true;
		}
		return max( 1, count( $pages ) );
	}

	/**
	 * Whether the item was also seen on pages past the kept list (LinkRepository counts only those).
	 *
	 * @param array<int,array<string,mixed>> $found Found-on entries.
	 * @param int                            $total The row's found_count.
	 */
	public function more( array $found, int $total ): bool {
		return count( $found ) >= LinkRepository::MAX_FOUND_ON && $total > count( $found );
	}
}
