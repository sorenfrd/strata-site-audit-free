<?php
/**
 * Loads a few published pages as a visitor sees them, to check a stored-data finding on the live site.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

/**
 * The live check behind builder findings that claim a visible break. The same safety rules as the leftover
 * shortcode check: at most `$max` pages per scan, logged out, with the `strata-nocache` query argument so a
 * page cache does not answer, and a page counts only when it answered 200, was not redirected and carries
 * its post title. Each page is loaded once; later checks on the same page read the kept HTML.
 */
class LiveRender {
	/** Query argument that keeps page caches from answering. */
	const NOCACHE_ARG = 'strata-nocache';

	/** The page was loaded and showed the problem. */
	const CONFIRMED = 'confirmed';

	/** No published page uses it (drafts, private pages, templates only). */
	const NOT_PUBLISHED = 'not_published';

	/** A page uses it, but it could not be loaded or read (limit reached, error, wrong page). */
	const NOT_CHECKED = 'not_checked';

	/** The page shows it renders: the finding is false. */
	const RENDERS = 'renders';

	/** @var HttpProbe */
	private $probe;
	/** @var int */
	private $scan_id;
	/** @var int */
	private $max;
	/** @var ?float */
	private $deadline;
	/** @var int Pages requested so far. */
	private $requested = 0;
	/** @var array<int,?string> Post id => entity-decoded HTML, or null when the page did not count. */
	private $pages = array();
	/** @var bool Whether a page was wanted and not loaded because the deadline had passed. */
	private $out_of_time = false;

	/**
	 * @param HttpProbe $probe    Page fetcher.
	 * @param int       $scan_id  Scan, used as the cache-busting value.
	 * @param int       $max      Most pages requested.
	 * @param ?float    $deadline Batch deadline; no page is requested past it.
	 */
	public function __construct( HttpProbe $probe, int $scan_id, int $max, ?float $deadline = null ) {
		$this->probe    = $probe;
		$this->scan_id  = $scan_id;
		$this->max      = $max;
		$this->deadline = $deadline;
	}

	/**
	 * The first post of a list that a visitor can open: published, no password, viewable on its own, not a
	 * template type and with a title (the page check needs one). 0 when there is none.
	 *
	 * @param int[] $post_ids Candidate posts, in order.
	 */
	public static function page_of( array $post_ids ): int {
		$post_ids = array_slice( array_values( array_filter( array_map( 'intval', $post_ids ) ) ), 0, 50 );
		if ( array() === $post_ids ) {
			return 0;
		}
		_prime_post_caches( $post_ids, false, false );
		foreach ( $post_ids as $id ) {
			$post = get_post( $id );
			if ( $post && 'publish' === $post->post_status && '' === $post->post_password && is_post_type_viewable( $post->post_type ) && ! in_array( $post->post_type, LinkPlaces::SHARED_TYPES, true ) && '' !== trim( html_entity_decode( (string) $post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) {
				return (int) $id;
			}
		}
		return 0;
	}

	/**
	 * Checks one claim on the first page of a list a visitor can open. `$verdict` gets the page HTML and the
	 * post id and answers self::CONFIRMED, self::RENDERS, or null when the HTML cannot tell.
	 *
	 * @param int[]    $post_ids Posts that hold the problem, in order.
	 * @param callable $verdict  fn( string $html, int $post_id ): ?string.
	 * @return array{0:string,1:string} [ outcome, the address checked or '' ].
	 */
	public function check( array $post_ids, callable $verdict ): array {
		$page = self::page_of( $post_ids );
		if ( 0 === $page ) {
			return array( self::NOT_PUBLISHED, '' );
		}
		$url  = (string) get_permalink( $page );
		$html = $this->html( $page );
		if ( null === $html ) {
			return array( self::NOT_CHECKED, $url );
		}
		$out = $verdict( $html, $page );
		return array( in_array( $out, array( self::CONFIRMED, self::RENDERS ), true ) ? (string) $out : self::NOT_CHECKED, $url );
	}

	/**
	 * A page's HTML with entities decoded, loaded once; null when it was not loaded or did not count.
	 *
	 * @param int $post_id Post.
	 */
	public function html( int $post_id ): ?string {
		if ( array_key_exists( $post_id, $this->pages ) ) {
			return $this->pages[ $post_id ];
		}
		if ( $this->requested >= $this->max ) {
			return null; // Not remembered: nothing was asked.
		}
		if ( null !== $this->deadline && microtime( true ) >= $this->deadline ) {
			$this->out_of_time = true;
			return null; // Not remembered either.
		}
		$url    = add_query_arg( self::NOCACHE_ARG, $this->scan_id, (string) get_permalink( $post_id ) );
		$result = $this->probe->probe_batch( array( $url => true ), $this->deadline, false );
		if ( ! isset( $result[ $url ] ) ) {
			if ( null !== $this->deadline && microtime( true ) >= $this->deadline ) {
				$this->out_of_time = true; // The time ran out while the page was being asked for.
			}
			return null;
		}
		++$this->requested;
		$this->pages[ $post_id ] = self::valid( $result[ $url ], $url, $post_id ) ? html_entity_decode( (string) $result[ $url ]['body'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : null;
		return $this->pages[ $post_id ];
	}

	/**
	 * Pages requested so far.
	 */
	public function requested(): int {
		return $this->requested;
	}

	/**
	 * Whether a page was wanted and not loaded because the deadline had passed (the page limit is not that).
	 */
	public function out_of_time(): bool {
		return $this->out_of_time;
	}

	/**
	 * Whether a response is the post's own page: status 200, no redirect away and the post title in the HTML.
	 *
	 * @param array<string,mixed> $result Probe result.
	 * @param string              $url    URL requested.
	 * @param int                 $post   Post id.
	 */
	public static function valid( array $result, string $url, int $post ): bool {
		if ( 200 !== (int) ( $result['status'] ?? 0 ) || (string) ( $result['final_url'] ?? '' ) !== $url || ! is_string( $result['body'] ?? null ) ) {
			return false;
		}
		$body = html_entity_decode( $result['body'], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		foreach ( array( get_the_title( $post ), (string) get_post_field( 'post_title', $post ) ) as $title ) {
			$title = trim( html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			if ( '' !== $title && false !== strpos( $body, $title ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether Elementor rendered a document on the page: its wrapper carries `data-elementor-id="<id>"`.
	 *
	 * @param string $html    Decoded HTML.
	 * @param int    $post_id Document (post or template) id.
	 */
	public static function has_elementor_document( string $html, int $post_id ): bool {
		return 1 === preg_match( '/\bdata-elementor-id=["\']?' . $post_id . '(?!\d)/', $html );
	}

	/**
	 * Whether Elementor rendered a widget of a type on the page: `data-widget_type="<type>.<skin>"`.
	 *
	 * @param string $html   Decoded HTML.
	 * @param string $widget Widget type.
	 */
	public static function has_elementor_widget( string $html, string $widget ): bool {
		return 1 === preg_match( '/\bdata-widget_type=["\']' . preg_quote( $widget, '/' ) . '\./', $html );
	}
}
