<?php
/**
 * Stores what the crawl saw on each page for the page checks.
 *
 * @package Strata
 */

namespace Strata\Scanners;

defined( 'ABSPATH' ) || exit;

use Strata\Analysis\PageInspector;
use Strata\Analysis\UrlNormalizer;
use Strata\Domain\Asset;
use Strata\Domain\ScanContext;
use Strata\Domain\Usage;
use Strata\Repository\AssetRepository;

/**
 * For each page the crawl loaded (status 200, HTML), one `page` asset keyed by its final URL (with the
 * whole URL in the meta `url` when the key had to be cut, see AssetRepository::storable_key()), plus one
 * `page_issue` asset per distinct fault with one usage per page it is on. PagesScanner turns them into
 * findings. A page costs 2 to 3 queries: the page row, one multi-row usage insert, and one insert per fault
 * this request has not met yet.
 */
class PageFacts {
	/** Asset kind of a crawled page. */
	const KIND = 'page';
	/** Asset kind of a distinct fault, used on every page it appears on. */
	const ISSUE_KIND = 'page_issue';
	/** Element faults kept per page; the rest are counted in the page meta as `more`. */
	const MAX_ISSUES_PER_PAGE = 25;
	/** Fault ids remembered per request before the map starts over. */
	const MAX_MAP = 2000;

	/** @var PageInspector */
	private $inspector;
	/** @var array<string,int> Fault asset ids by "rule|signature", for the scan in $scan. */
	private $map = array();
	/** @var int Scan the map belongs to. */
	private $scan = 0;

	/**
	 * @param PageInspector $inspector Reads the page.
	 */
	public function __construct( PageInspector $inspector ) {
		$this->inspector = $inspector;
	}

	/**
	 * Records one loaded page. Never throws: a fault here must not break the crawl of the URL.
	 *
	 * @param string       $url Final URL of the page.
	 * @param \DOMDocument $doc Parsed page.
	 * @param ScanContext  $ctx Context.
	 */
	public function record( string $url, \DOMDocument $doc, ScanContext $ctx ): void {
		try {
			$this->write( $url, $doc, $ctx );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * See record().
	 *
	 * @param string       $url Final URL of the page.
	 * @param \DOMDocument $doc Parsed page.
	 * @param ScanContext  $ctx Context.
	 */
	private function write( string $url, \DOMDocument $doc, ScanContext $ctx ): void {
		$scan = $ctx->scan_id();
		if ( $scan !== $this->scan || count( $this->map ) >= self::MAX_MAP ) {
			$this->map  = array();
			$this->scan = $scan;
		}
		$key = self::key( $url );
		if ( self::is_screen( $key ) ) {
			return;
		}
		$facts  = $this->inspector->inspect( $doc );
		$home   = self::key( home_url( '/' ) );
		$canon  = '' === $facts['canonical'] ? null : ( new UrlNormalizer( home_url( '/' ) ) )->normalize( $facts['canonical'], $key );
		$faults = $facts['faults'];
		$assets = $ctx->assets();
		$page   = $assets->add(
			$scan,
			new Asset(
				self::KIND,
				LinksScanner::ID,
				$key,
				$facts['title'],
				array(
					'hash'      => '' === $facts['title'] ? '' : md5( PageInspector::normalize_title( $facts['title'] ) ),
					'post_id'   => $facts['post_id'],
					'home'      => $key === $home,
					'lang'      => $facts['lang'],
					'noindex'   => $facts['noindex'],
					'canonical' => null === $canon ? '' : $canon,
					'more'      => max( 0, count( $faults ) - self::MAX_ISSUES_PER_PAGE ),
					// The stored key is the whole address unless it is cut for length; only then is the address
					// kept here too. Its one reader (PagesScanner::address()) falls back on the key.
				) + ( AssetRepository::storable_key( $key ) === $key ? array() : array( 'url' => $key ) )
			)
		);
		if ( $page <= 0 ) {
			return;
		}
		$usages = array();
		foreach ( array_slice( $faults, 0, self::MAX_ISSUES_PER_PAGE ) as $fault ) {
			$issue_key = $fault['rule'] . '|' . $fault['signature'];
			if ( ! isset( $this->map[ $issue_key ] ) ) {
				$this->map[ $issue_key ] = $assets->add(
					$scan,
					new Asset(
						self::ISSUE_KIND,
						LinksScanner::ID,
						$issue_key,
						$fault['name'],
						array(
							'rule'        => $fault['rule'],
							'sample'      => $fault['sample'],
							'template_id' => $fault['template_id'],
							'widget'      => $fault['widget'],
							'node_id'     => $fault['node_id'],
						)
					)
				);
			}
			if ( $this->map[ $issue_key ] > 0 ) {
				$usages[] = new Usage( $this->map[ $issue_key ], 'page', $page );
			}
		}
		$assets->add_usages( $scan, $usages );
	}

	/**
	 * Whether an address is a WordPress login or admin screen (a protected page sends the crawl there), not
	 * a page of the site.
	 *
	 * @param string $url Normalized URL.
	 */
	private static function is_screen( string $url ): bool {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		return 1 === preg_match( '#/wp-login\.php$|/wp-admin(/|$)#', $path );
	}

	/**
	 * The key a page is stored under: its normalized URL, with the home page's trailing slash added when the
	 * address is the home page without it (`/blog` for a home of `/blog/`).
	 *
	 * @param string $url URL.
	 */
	public static function key( string $url ): string {
		$home = home_url( '/' );
		$norm = new UrlNormalizer( $home );
		$key  = $norm->normalize( $url, $url );
		$key  = null === $key ? $url : $key;
		$main = $norm->normalize( $home, $home );
		if ( null !== $main && $key !== $main && rtrim( $key, '/' ) === rtrim( $main, '/' ) ) {
			return $main;
		}
		return $key;
	}
}
