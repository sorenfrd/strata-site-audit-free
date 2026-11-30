<?php
/**
 * Internal link crawler.
 *
 * @package Strata
 */

namespace Strata\Scanners;

defined( 'ABSPATH' ) || exit;

use Strata\Analysis\HtmlExtractor;
use Strata\Analysis\HttpProbe;
use Strata\Analysis\UrlNormalizer;
use Strata\Contracts\BatchScanner;
use Strata\Contracts\ResumableDiscover;
use Strata\Contracts\ResumableFinalize;
use Strata\Domain\Asset;
use Strata\Domain\Finding;
use Strata\Domain\ScanContext;
use Strata\Domain\WorkItem;
use Strata\Repository\AssetRepository;
use Strata\Repository\ScanRepository;

/**
 * Crawls the site's own pages politely, records every link and asset with where it was found, and
 * hands the results to LinkFindings. Free crawls one URL per batch; the strata_crawl_batch_size
 * filter lets Pro hand the probe several URLs at once.
 */
class LinksScanner implements BatchScanner, ResumableDiscover, ResumableFinalize {
	const ID           = 'links';
	const MAX_SITEMAPS = 50;
	/** Paths of the sitemap indexes every scan starts from. */
	const SITEMAP_INDEXES = array( '/wp-sitemap.xml', '/sitemap_index.xml' );
	/**
	 * Asset kind that remembers the sitemaps a scan has settled, so loops and the cap hold across batches. Its
	 * meta says whether the sitemap was read (`read`), and for one given up whether the scan before had read it
	 * (`was_read`) and whether any earlier source had (`seen_read`), see read_sitemap() and give_up().
	 */
	const SITEMAP_KIND = 'sitemap';
	/** Start of the key of the finding that says a sitemap could not be read; the sha1 of its address follows. */
	const SITEMAP_NOTE = 'links:sitemap:';
	/** One entry of a sitemap as the reader takes it: the address between loc tags. */
	const LOC = '#<loc>\s*(.*?)\s*</loc>#is';
	/**
	 * Seconds to pause before each later try of a URL whose host answered busy (see HttpProbe::busy()). A busy
	 * URL goes to the back of the queue, so the rest of the site is crawled in between; after the last try its
	 * busy status stays and LinkFindings reports it as unchecked.
	 */
	const BUSY_PAUSES = array( 2, 5, 10, 20 );
	/**
	 * Asset kind that records what Strata saw for a URL that did not load (see record()): the method and status
	 * of each request, so a finding can say exactly what was checked.
	 */
	const CHECK_KIND = 'link_check';

	/**
	 * Asset kind: a URL queued to be checked and not read, because only nofollow links had reached it. Key:
	 * the URL. Meta `followed`: a later link the crawl may follow had its page queued.
	 */
	const UNFOLLOWED_KIND = 'link_unfollowed';

	/** How the crawl treats one sighting of a link: followed, not followed from here (nofollow), or never read as a page. */
	const FOLLOW       = 'follow';
	const NOT_FOLLOWED = 'nofollow';
	const NEVER_FOLLOW = 'never';

	/** @var HttpProbe */
	private $probe;
	/** @var HtmlExtractor */
	private $extractor;
	/** @var LinkFindings|null */
	private $findings;
	/** @var PageFacts|null */
	private $pages;
	/** @var UrlNormalizer|null */
	private $normalizer = null;
	/** @var int|null Internal link rows of the scan, cached for one process()/process_batch() call. */
	private $claimed = null;
	/** @var bool|null Whether the scan has URLs known only through nofollow links, cached like $claimed. */
	private $unfollowed = null;
	/** @var array<int,int|null> The scan the Links area was read from before a scan, by scan id. */
	private $earlier = array();

	/**
	 * @param HttpProbe         $probe     Probe.
	 * @param HtmlExtractor     $extractor Extractor.
	 * @param LinkFindings|null $findings  Findings generator.
	 * @param PageFacts|null    $pages     Records what each loaded page shows for the page checks.
	 */
	public function __construct( HttpProbe $probe, HtmlExtractor $extractor, ?LinkFindings $findings = null, ?PageFacts $pages = null ) {
		$this->probe     = $probe;
		$this->extractor = $extractor;
		$this->findings  = $findings;
		$this->pages     = $pages;
	}

	/**
	 * Scanner id.
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * Modules this one reads from.
	 *
	 * @return string[]
	 */
	public function requires(): array {
		return \Strata\Engine\ModuleCatalog::requires( self::ID );
	}

	/**
	 * Preflight, then seeds, all in one call: the steps run without a deadline. They queue what they find
	 * themselves; this takes those items back out of the queue and returns them, so a caller queues them as
	 * for any scanner. ScanRunner calls discover_step() instead.
	 *
	 * @param ScanContext $ctx Context.
	 * @return iterable<array<string,mixed>>
	 */
	public function discover( ScanContext $ctx ): iterable {
		$deadline = $ctx->deadline();
		$ctx->set_deadline( null );
		try {
			$cursor = 0;
			do {
				$cursor = $this->discover_step( $ctx, $cursor )['cursor'];
			} while ( null !== $cursor );
		} finally {
			$ctx->set_deadline( $deadline );
		}
		$items = array();
		while ( true ) {
			$batch = $ctx->queue()->next_many( $ctx->scan_id(), self::ID, 500 );
			if ( array() === $batch ) {
				break;
			}
			foreach ( $batch as $item ) {
				$items[] = $item->payload;
				$ctx->queue()->delete( $item->id );
			}
		}
		return $items;
	}

	/** @var int Builder link assets read per chunk of a discover step. */
	protected $discover_chunk = 500;

	/**
	 * One discover step, until the batch deadline. The first step checks that the site answers its own
	 * requests and queues the sitemaps, the home page and the published content; later steps record the
	 * builder links, a chunk at a time, and queue the internal ones not seen yet (up to the crawl limit).
	 *
	 * A step queues its URLs itself, before it writes the link rows that mark them as seen, so a step the
	 * host kills after its writes and replays from the same cursor never loses a URL. The start and the builder
	 * links are queued only where not queued yet, so a replay queues nothing twice, and the crawl limit counts
	 * distinct queued URLs. Nothing is returned for the runner to queue.
	 *
	 * The cursor is 0 to start, then 1 plus the id of the last builder link asset handled.
	 *
	 * @param ScanContext $ctx    Context.
	 * @param int         $cursor Where the previous step stopped.
	 * @return array{items: array<int,array<string,mixed>>, cursor: int|null}
	 */
	public function discover_step( ScanContext $ctx, int $cursor ): array {
		$handled = 0;
		$limit   = $this->limit( $ctx );
		if ( 0 === $cursor ) {
			if ( ! $ctx->must_progress() && $this->out_of_time( $ctx ) ) {
				return array(
					'items'  => array(),
					'cursor' => 0,
				);
			}
			++$handled;
			$reachable = $this->preflight( $ctx );
			if ( null === $reachable ) {
				// Still busy when the batch ran out of time: the next batch asks again from the start.
				return array(
					'items'  => array(),
					'cursor' => 0,
				);
			}
			if ( ! $reachable ) {
				return array(
					'items'  => array(),
					'cursor' => null,
				);
			}
			// Sitemaps are read in later steps, a few per batch inside the time limit (see read_sitemap()).
			$start = array();
			foreach ( self::SITEMAP_INDEXES as $path ) {
				$start[] = array( 'sitemap' => home_url( $path ) );
			}
			$home = home_url( '/' );
			$norm = $this->normalizer();
			$seen = array();
			foreach ( array_merge( array( $home ), $this->content_urls( $limit ) ) as $raw ) {
				if ( count( $seen ) >= $limit ) {
					break;
				}
				$abs = $norm->normalize( $raw, $home );
				if ( null === $abs || isset( $seen[ $abs ] ) || ! $norm->is_internal( $abs ) || $this->excluded( $abs, $ctx ) ) {
					continue;
				}
				$seen[ $abs ] = true;
				$start[]      = self::seed( $abs );
			}
			$ctx->queue()->push_new( $ctx->scan_id(), self::ID, $start );
			$rows = array();
			foreach ( array_keys( $seen ) as $abs ) {
				$rows[] = array(
					'url'  => (string) $abs,
					'data' => array( 'internal' => true ),
				);
			}
			$ctx->links()->upsert_many( $ctx->scan_id(), $rows );
			$cursor = 1;
		}
		// URLs queued so far count toward the crawl limit; discover runs before any item is processed.
		$seeds = $ctx->queue()->count_distinct( $ctx->scan_id(), self::ID, '{"url":%' );
		while ( true ) {
			if ( ( $handled > 0 || ! $ctx->must_progress() ) && $this->out_of_time( $ctx ) ) {
				return array(
					'items'  => array(),
					'cursor' => $cursor,
				);
			}
			++$handled;
			$assets = $ctx->assets()->page_by_kind( $ctx->scan_for( 'builder-inventory' ), 'link', $cursor - 1, $this->discover_chunk );
			if ( array() === $assets ) {
				return array(
					'items'  => array(),
					'cursor' => null,
				);
			}
			$seeds += $this->builder_links( $ctx, $assets, $limit - $seeds );
			$last   = end( $assets );
			$cursor = (int) $last->id + 1;
		}
	}

	/**
	 * Probes the home page. Records the loopback status, and a finding when the site cannot request its own
	 * pages; returns whether it can. Returns null, and records nothing, when the home page answered busy and
	 * the batch deadline came before the later tries were used up: one busy answer is no reason to skip the
	 * crawl, so the next batch asks again. Not when the batch must still finish something (then it has its
	 * whole time for this step, and a step that does not move would count as a batch without progress).
	 *
	 * @param ScanContext $ctx Context.
	 */
	private function preflight( ScanContext $ctx ): ?bool {
		$home = home_url( '/' );
		$pre  = $this->probe->probe( $home );
		// A busy answer (429, 502, 503, 504) says nothing about whether the site can reach itself: ask
		// again with the pauses the crawl uses, but not past the batch deadline.
		$tries = 0;
		while ( HttpProbe::busy( (int) $pre['status'] ) && $tries < $this->busy_tries() ) {
			++$tries;
			$deadline = $ctx->deadline();
			$pause    = $this->busy_pause( $tries );
			if ( null !== $deadline && microtime( true ) + $pause >= $deadline ) {
				if ( ! $ctx->must_progress() ) {
					return null;
				}
				break;
			}
			$this->rest( $pause, $deadline );
			$pre = $this->probe->probe( $home );
		}
		if ( 0 === $pre['status'] || in_array( $pre['status'], array( 401, 403 ), true ) || $pre['status'] >= 500 ) {
			$reason = 0 === $pre['status'] ? (string) $pre['error'] : 'HTTP ' . $pre['status'];
			$ctx->set_source_status( 'loopback', 'unreadable: ' . $reason );
			$ctx->report(
				new Finding(
					self::ID,
					'links-unreadable',
					'warning',
					__( 'Link check skipped: the site could not request its own pages', 'strata-site-audit' ),
					array(
						'key'    => 'loopback',
						'url'    => $home,
						'status' => $pre['status'],
						'error'  => $pre['error'],
					)
				)
			);
			return false;
		}
		$ctx->set_source_status( 'loopback', 'ok' );
		return true;
	}

	/**
	 * One chunk of builder links: queues the internal URLs among them that no earlier link or seed had (up
	 * to $room of them), then records every link with where it was found. Returns how many it queued.
	 *
	 * @param ScanContext $ctx    Context.
	 * @param Asset[]     $assets Builder link assets.
	 * @param int         $room   How many more URLs may be queued.
	 */
	private function builder_links( ScanContext $ctx, array $assets, int $room ): int {
		$home  = home_url( '/' );
		$norm  = $this->normalizer();
		$posts = array();
		foreach ( $assets as $asset ) {
			$post_id = (int) ( $asset->meta['post_id'] ?? 0 );
			if ( $post_id > 0 ) {
				$posts[ $post_id ] = true;
			}
		}
		if ( array() !== $posts ) {
			_prime_post_caches( array_keys( $posts ), false, false );
		}
		$rows = array();
		$seen = array();
		foreach ( $assets as $asset ) {
			$post_id = (int) ( $asset->meta['post_id'] ?? 0 );
			$base    = $post_id ? (string) get_permalink( $post_id ) : $home;
			$abs     = $norm->normalize( (string) ( $asset->meta['url'] ?? '' ), '' === $base ? $home : $base );
			if ( null === $abs ) {
				continue;
			}
			$internal = $norm->is_internal( $abs );
			if ( $internal && $this->excluded( $abs, $ctx ) ) {
				continue;
			}
			$rows[] = array(
				'url'  => $abs,
				'data' => array(
					'internal' => $internal,
					'found_on' => array(
						array(
							'post_id' => $post_id,
							'url'     => $base,
							'element' => (string) ( $asset->meta['element'] ?? 'builder' ),
							'attr'    => 'builder',
							'context' => (string) ( $asset->meta['setting'] ?? '' ),
							'node_id' => (string) ( $asset->meta['node_id'] ?? '' ),
						),
					),
				),
			);
			if ( $internal ) {
				$seen[ $abs ] = true;
			}
		}
		// A URL with a row already was seeded before, or found when the crawl limit was already reached.
		$known = $ctx->links()->known( $ctx->scan_id(), array_keys( $seen ) );
		$new   = array();
		foreach ( array_keys( $seen ) as $url ) {
			if ( count( $new ) >= $room ) {
				break;
			}
			if ( ! isset( $known[ (string) $url ] ) ) {
				$seed = self::seed( (string) $url );
				// A link with a parameter to ignore is checked and not read as a page, wherever it was found.
				if ( UrlNormalizer::has_ignored_param( (string) $url, (array) $ctx->settings()->get( 'ignored_params' ) ) ) {
					$seed['asset'] = true;
				}
				$new[] = $seed;
			}
		}
		// Queue first, record second: a replay of this chunk finds the URLs unrecorded and asks for them again.
		// Only those not queued yet are added, so a replay queues nothing twice: no item is processed or deleted
		// during discover, so a payload that is still queued means its URL is, and seed() builds the same payload.
		// One lookup of this chunk's payloads per chunk, whatever the size of the queue.
		$queued = $ctx->queue()->push_unqueued( $ctx->scan_id(), self::ID, $new );
		// The same rows as one upsert() per link, in a few queries.
		$ctx->links()->upsert_many( $ctx->scan_id(), $rows );
		return $queued;
	}

	/**
	 * Queue payload for a URL to crawl.
	 *
	 * @param string $url URL.
	 * @return array<string,mixed>
	 */
	private static function seed( string $url ): array {
		return UrlNormalizer::is_file_url( $url ) ? array(
			'url'   => $url,
			'asset' => true,
		) : array( 'url' => $url );
	}

	/**
	 * Whether the batch deadline has passed.
	 *
	 * @param ScanContext $ctx Context.
	 */
	protected function out_of_time( ScanContext $ctx ): bool {
		$deadline = $ctx->deadline();
		return null !== $deadline && microtime( true ) >= $deadline;
	}

	/**
	 * URLs per batch: 1 unless a filter raises it.
	 *
	 * @param ScanContext $ctx Context.
	 */
	public function batch_size( ScanContext $ctx ): int {
		/**
		 * Filters how many queued URLs the link crawler probes per batch.
		 *
		 * @param int         $size Batch size; 1 means one request at a time.
		 * @param ScanContext $ctx  Context.
		 */
		return (int) apply_filters( 'strata_crawl_batch_size', 1, $ctx );
	}

	/**
	 * Probes one URL; pages are parsed for more links.
	 *
	 * @param WorkItem    $item Item.
	 * @param ScanContext $ctx  Context.
	 */
	public function process( WorkItem $item, ScanContext $ctx ): void {
		$this->claimed    = null;
		$this->unfollowed = null;
		if ( isset( $item->payload['sitemap'] ) ) {
			$this->read_sitemap( (string) $item->payload['sitemap'], $ctx, (int) ( $item->payload['tries'] ?? 0 ) );
			return;
		}
		$url   = (string) $item->payload['url'];
		$asset = ! empty( $item->payload['asset'] );
		$tries = (int) ( $item->payload['tries'] ?? 0 );
		$this->rest( $this->busy_pause( $tries ), $ctx->deadline() );
		// Same probe path as process_batch(), so a file gets HEAD with the GET fallback.
		$this->record( $url, $this->probe->probe_batch( array( $url => ! $asset ) )[ $url ], $asset, $ctx, $tries );
	}

	/**
	 * Probes several URLs through the probe's batch method, then records each one as process() does.
	 * With a deadline the probe may leave URLs unsettled; their items are returned for the next batch.
	 *
	 * @param WorkItem[]  $items Items.
	 * @param ScanContext $ctx   Context.
	 * @return int[] Ids of items left for the next batch.
	 * @throws \UnexpectedValueException When the probe returns no result for a URL without a deadline.
	 */
	public function process_batch( array $items, ScanContext $ctx ): array {
		$this->claimed    = null;
		$this->unfollowed = null;
		$deadline         = $ctx->deadline();
		$ids              = array();
		$settled          = false;
		$pages            = array();
		// Sitemaps first, only while time remains. One that settles counts as progress for the batch.
		foreach ( $items as $item ) {
			if ( ! isset( $item->payload['sitemap'] ) ) {
				$pages[] = $item;
				continue;
			}
			if ( null !== $deadline && microtime( true ) >= $deadline && ( $settled || ! $ctx->must_progress() ) ) {
				$ids[] = (int) $item->id;
				continue;
			}
			$this->read_sitemap( (string) $item->payload['sitemap'], $ctx, (int) ( $item->payload['tries'] ?? 0 ) );
			$settled = true;
		}
		if ( array() === $pages ) {
			return $ids;
		}
		$want  = array();
		$tries = array();
		foreach ( $pages as $item ) {
			$url           = (string) $item->payload['url'];
			$want[ $url ]  = ! empty( $want[ $url ] ) || empty( $item->payload['asset'] );
			$tries[ $url ] = max( $tries[ $url ] ?? 0, (int) ( $item->payload['tries'] ?? 0 ) );
		}
		$this->rest( $this->busy_pause( max( $tries ) ), $deadline );
		$results = $this->probe->probe_batch( $want, $deadline, $ctx->must_progress() && ! $settled );
		$left    = array();
		foreach ( $want as $url => $want_body ) {
			if ( isset( $results[ $url ] ) ) {
				$this->record( (string) $url, $results[ $url ], ! $want_body, $ctx, $tries[ $url ] );
			} elseif ( null === $deadline ) {
				throw new \UnexpectedValueException( 'The probe returned no result for a queued URL.' );
			} else {
				$left[ (string) $url ] = true;
			}
		}
		foreach ( $pages as $item ) {
			if ( isset( $left[ (string) $item->payload['url'] ] ) ) {
				$ids[] = (int) $item->id;
			}
		}
		return $ids;
	}

	/**
	 * Whether a URL (or sitemap) that got this answer is asked again later: a busy host gets every later try; no
	 * answer at all (a timeout, a refused connection) gets one, since each try may take the whole timeout.
	 *
	 * @param int $status Status of the answer, 0 for none.
	 * @param int $tries  Later tries so far.
	 */
	private function try_again( int $status, int $tries ): bool {
		return ( HttpProbe::busy( $status ) && $tries < $this->busy_tries() ) || ( 0 === $status && $tries < min( 1, $this->busy_tries() ) );
	}

	/**
	 * Seconds to pause before a URL's next try, from how many times it was tried after a busy answer.
	 *
	 * @param int $tries Later tries so far; 0 for the first check.
	 */
	private function busy_pause( int $tries ): float {
		if ( $tries <= 0 ) {
			return 0.0;
		}
		/**
		 * Filters the pauses, in seconds, before each later try of a URL whose host answered busy (429, 502,
		 * 503 or 504). One entry per try; an empty array turns the later tries off.
		 *
		 * @param float[] $pauses Pauses.
		 */
		$pauses = array_values( (array) apply_filters( 'strata_busy_retry_pauses', self::BUSY_PAUSES ) );
		return max( 0.0, (float) ( $pauses[ min( $tries, count( $pauses ) ) - 1 ] ?? 0 ) );
	}

	/**
	 * How many later tries a URL whose host answered busy gets.
	 */
	private function busy_tries(): int {
		/** This filter is documented in busy_pause(). */
		return count( (array) apply_filters( 'strata_busy_retry_pauses', self::BUSY_PAUSES ) );
	}

	/**
	 * Sleeps, but never past the deadline.
	 *
	 * @param float      $seconds  Pause.
	 * @param float|null $deadline Deadline as a microtime(true) value, or null for none.
	 */
	private function rest( float $seconds, ?float $deadline ): void {
		if ( null !== $deadline ) {
			$seconds = min( $seconds, $deadline - microtime( true ) );
		}
		if ( $seconds > 0 ) {
			usleep( (int) round( $seconds * 1000000 ) );
		}
	}

	/**
	 * Stores a probe result and, for pages, queues the links found on them. A busy answer is queued again,
	 * at the back of the queue, until the URL has had all its later tries (see BUSY_PAUSES).
	 *
	 * @param string              $url      URL.
	 * @param array<string,mixed> $r        Probe result.
	 * @param bool                $is_asset Whether the URL was queued as an asset (never parsed).
	 * @param ScanContext         $ctx      Context.
	 * @param int                 $tries    Later tries of this URL so far.
	 */
	private function record( string $url, array $r, bool $is_asset, ScanContext $ctx, int $tries = 0 ): void {
		$ctx->links()->upsert(
			$ctx->scan_id(),
			$url,
			array(
				'internal'     => true,
				'status'       => $r['status'],
				'final_url'    => $r['final_url'],
				'hops'         => $r['hops'],
				'content_type' => $r['content_type'],
				'error'        => $r['loop'] ? 'Redirect loop' : $r['error'],
			)
		);
		$status = (int) $r['status'];
		if ( 0 === $status || $status >= 400 ) {
			$this->remember_check( $ctx, $url, (string) ( $r['checked'] ?? '' ) );
		}
		if ( $this->try_again( $status, $tries ) ) {
			$payload = array(
				'url'   => $url,
				'tries' => $tries + 1,
			);
			if ( $is_asset ) {
				$payload['asset'] = true;
			}
			$ctx->queue()->push( $ctx->scan_id(), self::ID, $payload );
			return;
		}
		if ( $is_asset || null === $r['body'] ) {
			return;
		}
		if ( 200 === $r['status'] ) {
			do_action( 'strata_page_crawled', $url, $r['body'], $ctx );
		}
		$norm = $this->normalizer();
		// Parsed once: the page facts and the links come from the same tree.
		// Only a page of this site is read. A link that ends on another site (a redirect out), or on another site
		// of the same host (this site lives in a folder), was checked, and what that page links to is not ours.
		$final = '' !== (string) ( $r['final_url'] ?? '' ) ? (string) $r['final_url'] : $url;
		$doc   = $norm->in_site( $final ) ? $this->extractor->parse( $r['body'] ) : null;
		if ( null !== $doc && null !== $this->pages && 200 === $r['status'] ) {
			$this->pages->record( (string) $r['final_url'], $doc, $ctx );
		}
		$found = array();
		// Crawl rules. A link with a parameter to ignore (tracking) is never read as a page. A link marked
		// nofollow, and every link of a page whose robots meta says nofollow, is not followed from here; claim()
		// reads its page all the same once a link without the mark reaches it.
		$ignored = (array) $ctx->settings()->get( 'ignored_params' );
		$obey    = ! $ctx->settings()->get( 'follow_nofollow' );
		// Not the nofollow WordPress itself prints on every page while "Discourage search engines" is on (a
		// staging copy, a site before launch): that says nothing about one page, and obeying it would leave
		// nearly the whole site unread.
		$nofollow = $obey && null !== $doc && '0' !== (string) get_option( 'blog_public' ) && HtmlExtractor::robots_nofollow( $doc );
		foreach ( null === $doc ? array() : $this->extractor->extract_from( $doc ) as $link ) {
			$abs = $norm->normalize( $link['url'], $r['final_url'] );
			if ( null === $abs ) {
				continue;
			}
			$internal = $norm->is_internal( $abs );
			if ( $internal && ( $this->excluded( $abs, $ctx ) || UrlNormalizer::is_action( $abs ) ) ) {
				continue;
			}
			$follow = self::FOLLOW;
			if ( $internal && UrlNormalizer::has_ignored_param( $abs, $ignored ) ) {
				$follow = self::NEVER_FOLLOW;
			} elseif ( $internal && $obey && 'a' === $link['element'] && ( $nofollow || ! empty( $link['nofollow'] ) ) ) {
				$follow = self::NOT_FOLLOWED;
			}
			$found[] = array(
				'url'     => $abs,
				'element' => $link['element'],
				'follow'  => $follow,
				'data'    => array(
					'internal' => $internal,
					'found_on' => array(
						array(
							'url'     => $url,
							'element' => $link['element'],
							'attr'    => $link['attr'],
						),
					),
				),
			);
		}
		$this->claim( $found, $ctx );
	}

	/**
	 * Keeps what Strata saw for a URL that did not load, after what earlier tries in this scan saw.
	 *
	 * @param ScanContext $ctx     Context.
	 * @param string      $url     URL.
	 * @param string      $checked What this try saw, see HttpProbe::seen().
	 */
	private function remember_check( ScanContext $ctx, string $url, string $checked ): void {
		if ( '' === $checked ) {
			return;
		}
		$assets = $ctx->assets();
		$known  = $assets->find( $ctx->scan_id(), self::CHECK_KIND, $url );
		if ( null === $known ) {
			$assets->add( $ctx->scan_id(), new Asset( self::CHECK_KIND, self::ID, $url, $url, array( 'checked' => $checked ) ) );
			return;
		}
		$before = (string) ( $known->meta['checked'] ?? '' );
		/* translators: 1: what earlier tries of a URL saw, 2: what the last try saw. Technical evidence, such as "GET 429 → GET 404". */
		$assets->update_meta( (int) $known->id, array( 'checked' => '' === $before ? $checked : sprintf( __( '%1$s, later %2$s', 'strata-site-audit' ), $before, $checked ) ) );
	}

	/**
	 * Queues each internal URL that is new to the scan while the crawl limit has room, then writes the link
	 * rows for all found URLs.
	 *
	 * The queue comes first, as in builder_links(): a row means its URL was queued (or was past the limit), so
	 * an item the host killed part way and runs again finds every URL it had not yet queued without a row and
	 * queues it. A URL queued before the kill is queued once more at worst, which the crawl handles like any
	 * URL it meets again.
	 *
	 * @param array<int,array{url:string,element:string,follow?:string,data:array<string,mixed>}> $found Entries; `follow` is one of FOLLOW (the default), NOT_FOLLOWED and NEVER_FOLLOW.
	 * @param ScanContext                                                                         $ctx   Context.
	 */
	private function claim( array $found, ScanContext $ctx ): void {
		if ( ! $found ) {
			return;
		}
		// Read the cached count before the write, which adds the new rows to the table.
		$room     = max( 0, $this->limit( $ctx ) - $this->internal_count( $ctx ) );
		$internal = array();
		$follow   = array(); // URLs that one of these sightings may follow.
		$never    = array(); // URLs that are never read as a page (a parameter to ignore).
		foreach ( $found as $link ) {
			if ( ! $link['data']['internal'] ) {
				continue;
			}
			if ( ! isset( $internal[ $link['url'] ] ) ) {
				$internal[ $link['url'] ] = $link; // The first sighting of a URL is the one that claims it.
			}
			$how = $link['follow'] ?? self::FOLLOW;
			if ( self::FOLLOW === $how ) {
				$follow[ $link['url'] ] = true;
			} elseif ( self::NEVER_FOLLOW === $how ) {
				$never[ $link['url'] ] = true;
			}
		}
		$known   = $internal ? $ctx->links()->known( $ctx->scan_id(), array_keys( $internal ) ) : array();
		$payload = array();
		$marks   = array();
		foreach ( array_diff_key( $internal, $known ) as $abs => $link ) {
			if ( count( $payload ) >= $room ) {
				break;
			}
			$push = array( 'url' => (string) $abs );
			if ( ( 'a' !== $link['element'] && 'iframe' !== $link['element'] ) || UrlNormalizer::is_file_url( (string) $abs ) ) {
				$push['asset'] = true;
			} elseif ( ! isset( $follow[ $abs ] ) ) {
				// Checked like a file, never parsed: record() takes no links and no page facts from it.
				$push['asset'] = true;
				if ( ! isset( $never[ $abs ] ) ) {
					$marks[] = (string) $abs;
				}
			}
			$payload[] = $push;
		}
		// Queue first on purpose (see above). A worker killed between this push and the rows below leaves the
		// pushed URLs without rows and uncounted, so a replay pushes them once more, and another page may claim
		// the same room meanwhile. That overshoots the crawl limit by at most the room left at the kill; losing a
		// URL would hide a broken link, which is worse.
		$ctx->queue()->push_many( $ctx->scan_id(), self::ID, $payload );
		$this->mark_unfollowed( $marks, $ctx );
		$this->follow_known( array_keys( array_intersect_key( $follow, $known ) ), $ctx );
		$created = array();
		$ctx->links()->upsert_many( $ctx->scan_id(), $found, $created );
		// upsert_many() added internal rows; keep the cached count equal to the table.
		$this->claimed += count( array_intersect_key( array_flip( $created ), $internal ) );
	}

	/**
	 * Remembers URLs that were queued to be checked and not read because only nofollow links reached them, so
	 * a later link without the mark, or a sitemap, can have the page read (see follow_known()).
	 *
	 * @param string[]    $urls URLs.
	 * @param ScanContext $ctx  Context.
	 */
	private function mark_unfollowed( array $urls, ScanContext $ctx ): void {
		foreach ( $urls as $url ) {
			$ctx->assets()->find_or_add( $ctx->scan_id(), new Asset( self::UNFOLLOWED_KIND, self::ID, $url, $url, array() ) );
			$this->unfollowed = true;
		}
	}

	/**
	 * Queues the page of each of these URLs that the scan knows only as "checked, not followed": a link the
	 * crawl may follow has reached it now. Each is queued once (the marker is spent), so the result does not
	 * depend on which link the crawl met first. Costs nothing on a scan with no such URL.
	 *
	 * @param string[]    $urls Known URLs that a link the crawl may follow points at.
	 * @param ScanContext $ctx  Context.
	 */
	private function follow_known( array $urls, ScanContext $ctx ): void {
		if ( array() === $urls ) {
			return;
		}
		$assets = $ctx->assets();
		$scan   = $ctx->scan_id();
		if ( null === $this->unfollowed ) {
			$this->unfollowed = $assets->count_by_kind( $scan, self::UNFOLLOWED_KIND ) > 0;
		}
		if ( ! $this->unfollowed ) {
			return;
		}
		foreach ( array_chunk( $urls, 200 ) as $chunk ) {
			$metas = $assets->meta_of( $scan, self::UNFOLLOWED_KIND, $chunk );
			$ids   = array() === $metas ? array() : $assets->find_ids( $scan, self::UNFOLLOWED_KIND, array_keys( $metas ) );
			$push  = array();
			$spent = array();
			foreach ( $metas as $url => $meta ) {
				if ( ! empty( $meta['followed'] ) || ! isset( $ids[ $url ] ) ) {
					continue;
				}
				$push[]  = array( 'url' => (string) $url );
				$spent[] = (int) $ids[ $url ];
			}
			// Queued first, marked second: a request the host stops in between leaves the marker as it was, so
			// a replay queues the page once more at worst, which the crawl handles like any URL it meets again.
			// The other order would spend the marker and lose the page.
			$ctx->queue()->push_many( $scan, self::ID, $push );
			foreach ( $spent as $id ) {
				$assets->update_meta( $id, array( 'followed' => true ) );
			}
		}
	}

	/**
	 * Reads one sitemap: queues the nested sitemaps and the new internal page URLs it lists. A sitemap
	 * already settled in this scan (read, gone or given up), or one past MAX_SITEMAPS, is skipped, before the
	 * pause a later try starts with. Sitemaps are not links rows and do not count toward the crawl limit.
	 *
	 * A sitemap the host answered busy, or did not answer, is queued again at the back of the queue and not
	 * recorded, with the tries and pauses of a page (see try_again()). What settles it:
	 * - a 2xx answer on this site whose body is a sitemap (see is_sitemap()): it is read, and recorded as read;
	 * - 404 or 410: it is gone, which is an answer about the sitemap, and recorded as not read. So is a 2xx
	 *   answer that is no sitemap at an address no earlier source of the area read a sitemap from (but for the
	 *   address WordPress serves its own sitemap at, see core_sitemap()): both
	 *   addresses in SITEMAP_INDEXES are asked in every scan, and a site answers the one it does not have with
	 *   a page of its own as often as with a 404;
	 * - anything else (still busy or silent after the last try, a server error, 401 or 403, a redirect that
	 *   leaves the site or is not followed, a 2xx answer that is no sitemap where an earlier source had read
	 *   one): it is given up, see give_up().
	 *
	 * @param string      $map   Sitemap URL.
	 * @param ScanContext $ctx   Context.
	 * @param int         $tries Later tries of this sitemap so far.
	 */
	private function read_sitemap( string $map, ScanContext $ctx, int $tries = 0 ): void {
		$assets = $ctx->assets();
		$scan   = $ctx->scan_id();
		if ( null !== $assets->find( $scan, self::SITEMAP_KIND, $map ) || $assets->count_by_kind( $scan, self::SITEMAP_KIND ) >= self::MAX_SITEMAPS ) {
			return;
		}
		$this->rest( $this->busy_pause( $tries ), $ctx->deadline() );
		$res = $this->probe->read_text( $map );
		if ( ! $res['refused'] && $this->try_again( $res['status'], $tries ) ) {
			$ctx->queue()->push(
				$scan,
				self::ID,
				array(
					'sitemap' => $map,
					'tries'   => $tries + 1,
				)
			);
			return;
		}
		$xml  = $res['body']; // Set for a 2xx answer on this site only.
		$gone = ! $res['refused'] && in_array( $res['status'], array( 404, 410 ), true );
		if ( null !== $xml && ! self::is_sitemap( $xml ) ) {
			// A 2xx answer that is no sitemap is not a read. Where no earlier source ever read a sitemap, the
			// site has none at this address and answers with a page (its home page, a soft 404): that is gone,
			// as a 404 is. Where one did, a page in its place (a login, a firewall challenge) is a give-up.
			// One address is known to hold a sitemap whatever was read before: the one WordPress itself serves
			// its sitemap at, while it serves one. A page there is a sitemap that could not be read, also in the
			// first scan of the site.
			$xml          = null;
			$res['error'] = 'Not a sitemap';
			$gone         = ! $this->before( $ctx, $map )['seen_read'] && ! self::core_sitemap( $map );
		}
		if ( null === $xml && ! $gone ) {
			$this->give_up( $ctx, $map, $res );
			return;
		}
		if ( null !== $xml && preg_match_all( self::LOC, $xml, $m ) ) {
			$this->queue_sitemap_entries( $map, $m[1], $ctx, max( 0, self::MAX_SITEMAPS - 1 - $assets->count_by_kind( $scan, self::SITEMAP_KIND ) ) );
		}
		// Recorded once it has a final answer, so a failure above lets a retry read it again. Nested sitemaps
		// that list this one are skipped by queue_sitemap_entries() through the $map check.
		$assets->add( $scan, new Asset( self::SITEMAP_KIND, self::ID, $map, $map, array( 'read' => null !== $xml ) ) );
	}

	/**
	 * Whether an address is the one WordPress serves its own sitemap at, on a site where it serves one now.
	 * False when the core sitemaps are switched off, by a setting (a site search engines are asked not to
	 * index) or by a plugin that serves its own: /wp-sitemap.xml is then an address the site does not have.
	 *
	 * @param string $map Sitemap URL.
	 */
	private static function core_sitemap( string $map ): bool {
		if ( home_url( self::SITEMAP_INDEXES[0] ) !== $map || ! function_exists( 'wp_sitemaps_get_server' ) ) {
			return false;
		}
		try {
			return true === wp_sitemaps_get_server()->sitemaps_enabled();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Whether a 2xx body is a sitemap: it has at least one entry the reader takes (LOC), or the root element of
	 * a sitemap or a sitemap index, with or without a namespace prefix, so an empty sitemap counts. A mark or
	 * space before it, an XML declaration and a stylesheet line do not matter. What the reader never took is
	 * no sitemap here either: a text list of addresses, a feed, a gzip file.
	 *
	 * @param string $body Body.
	 */
	private static function is_sitemap( string $body ): bool {
		return 1 === preg_match( self::LOC, $body ) || 1 === preg_match( '#<(?:[\w.-]+:)?(?:urlset|sitemapindex)[\s>/]#i', $body );
	}

	/**
	 * Gives a sitemap up: it could not be read in this scan. The pages only it lists are not crawled, so one
	 * finding says so, and the sitemap is recorded as not read, after the finding, so nothing asks for it again
	 * in this scan (a second index that lists it skips it) and it counts toward MAX_SITEMAPS.
	 *
	 * The record keeps two facts about the scan the Links area was last read from (see before()):
	 * - `was_read`: that scan had read this sitemap. Pages it reached then are missing now without being gone,
	 *   so the area says its results have unread parts (ScanContext::UNREAD) and what it no longer reports does
	 *   not count as resolved. The context forgets this when the worker is killed before the runner saves, so
	 *   finalize_step() says it again from the record (see declare_unread()).
	 * - `seen_read`: that scan had read it, or had itself given it up with `seen_read`. It passes from record
	 *   to record for as long as the sitemap stays given up, and says that some earlier source read it. The
	 *   areas that read Links run again in such a scan on a crawl without those pages, so a comparison must
	 *   not call their missing findings resolved either (see lost_sitemap()).
	 * A sitemap no earlier scan read gets the note alone. Both facts stay on the record: the evidence of a
	 * finding is shown as it is.
	 *
	 * @param ScanContext                                                   $ctx Context.
	 * @param string                                                        $map Sitemap URL.
	 * @param array{status:int,body:?string,error:?string,refused:bool} $res The last answer, see HttpProbe::read_text().
	 */
	private function give_up( ScanContext $ctx, string $map, array $res ): void {
		$before = $this->before( $ctx, $map );
		$error  = (string) $res['error'];
		$ctx->report(
			new Finding(
				self::ID,
				'scan-error',
				'info',
				/* translators: %s: address of a sitemap, such as https://example.com/wp-sitemap.xml. */
				sprintf( __( 'The sitemap %s could not be read.', 'strata-site-audit' ), $map ),
				array(
					'key'     => self::SITEMAP_NOTE . sha1( $map ),
					'url'     => $map,
					'status'  => $res['status'],
					'message' => '' !== $error ? $error : 'HTTP ' . $res['status'],
				)
			)
		);
		$ctx->assets()->add( $ctx->scan_id(), new Asset( self::SITEMAP_KIND, self::ID, $map, $map, array( 'read' => false ) + $before ) );
		if ( $before['was_read'] ) {
			$ctx->declare_incomplete( self::ID, ScanContext::UNREAD );
		}
	}

	/**
	 * What the scan the Links area was last read from recorded about a sitemap: whether it had read it, and
	 * whether it or a source before it had (see give_up()). A record from before reads were noted (no `read`
	 * in its meta) counts as read, the safe direction. With no such scan, or no record in it, both are false.
	 *
	 * @param ScanContext $ctx Context.
	 * @param string      $map Sitemap URL.
	 * @return array{was_read:bool,seen_read:bool}
	 */
	private function before( ScanContext $ctx, string $map ): array {
		$source = $this->earlier_source( $ctx );
		$record = null === $source ? null : $ctx->assets()->find( $source, self::SITEMAP_KIND, $map );
		$read   = null !== $record && false !== ( $record->meta['read'] ?? true );
		return array(
			'was_read'  => $read,
			'seen_read' => $read || ( null !== $record && ! empty( $record->meta['seen_read'] ) ),
		);
	}

	/**
	 * Whether a scan gave up a sitemap that an earlier source of the Links area had read: pages found through
	 * it then are not in this scan's crawl, and not known to be gone. One read of the scan's sitemap records,
	 * at most MAX_SITEMAPS of them. A comparison asks this before it calls anything of the Links area, or of
	 * an area that reads it, resolved.
	 *
	 * @param AssetRepository $assets  Assets.
	 * @param int             $scan_id Scan the Links area is read from.
	 */
	public static function lost_sitemap( AssetRepository $assets, int $scan_id ): bool {
		foreach ( $assets->by_kind( $scan_id, self::SITEMAP_KIND ) as $record ) {
			if ( ! empty( $record->meta['seen_read'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The scan the Links area was read from before this scan: the source of the area in the view of the newest
	 * finished scan older than this one, or null when there is none. Inside a links scan
	 * ScanContext::scan_for() answers this scan, so the stored views are asked. Looked up once per scan.
	 *
	 * @param ScanContext $ctx Context.
	 */
	private function earlier_source( ScanContext $ctx ): ?int {
		$scan = $ctx->scan_id();
		if ( ! array_key_exists( $scan, $this->earlier ) ) {
			$scans                  = new ScanRepository();
			$before                 = $scans->previous_completed( $scan );
			$view                   = null === $before ? null : $scans->view( $before );
			$this->earlier[ $scan ] = null === $view ? null : $view->scan_for( self::ID );
		}
		return $this->earlier[ $scan ];
	}

	/**
	 * Says again what give_up() said when it gave up a sitemap an earlier scan had read: the area has unread
	 * parts. One read of the scan's sitemap records, at most MAX_SITEMAPS of them.
	 *
	 * @param ScanContext $ctx Context.
	 */
	private function declare_unread( ScanContext $ctx ): void {
		foreach ( $ctx->assets()->by_kind( $ctx->scan_id(), self::SITEMAP_KIND ) as $record ) {
			if ( ! empty( $record->meta['was_read'] ) ) {
				$ctx->declare_incomplete( self::ID, ScanContext::UNREAD );
				return;
			}
		}
	}

	/**
	 * Queues what a sitemap lists: nested sitemaps not yet read or queued by this call, and new internal page URLs.
	 *
	 * @param string      $map  Sitemap being read.
	 * @param string[]    $locs Raw loc values.
	 * @param ScanContext $ctx  Context.
	 * @param int         $room_for_maps Most nested sitemaps to queue: MAX_SITEMAPS minus those already read and this one.
	 */
	private function queue_sitemap_entries( string $map, array $locs, ScanContext $ctx, int $room_for_maps ): void {
		$scan   = $ctx->scan_id();
		$norm   = $this->normalizer();
		$home   = home_url( '/' );
		$found  = array();
		$nested = array( $map => true );
		foreach ( $locs as $loc ) {
			// Some sitemap plugins wrap each address in a CDATA section, which holds it as written.
			$loc = 1 === preg_match( '/^<!\[CDATA\[(.*)\]\]>$/s', trim( $loc ), $cdata ) ? trim( $cdata[1] ) : html_entity_decode( trim( $loc ), ENT_QUOTES | ENT_XML1, 'UTF-8' );
			if ( ! $norm->is_internal( $loc ) ) {
				// A sitemap can only speak for its own site; anything else is not crawled.
				continue;
			}
			if ( preg_match( '#\.xml(\?|$)#i', $loc ) ) {
				if ( count( $nested ) - 1 < $room_for_maps && ! isset( $nested[ $loc ] ) && null === $ctx->assets()->find( $scan, self::SITEMAP_KIND, $loc ) ) {
					$nested[ $loc ] = true;
					$ctx->queue()->push( $scan, self::ID, array( 'sitemap' => $loc ) );
				}
				continue;
			}
			$abs = $norm->normalize( $loc, $home );
			if ( null === $abs || ! $norm->is_internal( $abs ) || $this->excluded( $abs, $ctx ) ) {
				continue;
			}
			$found[] = array(
				'url'     => $abs,
				'element' => 'a',
				'data'    => array( 'internal' => true ),
			);
		}
		// As discover() did for seeds: URLs the scan already knows are not queued again, and only as many
		// new ones as the crawl limit has room for get a row.
		$unique = array();
		foreach ( $found as $one ) {
			$unique[ $one['url'] ] = $one;
		}
		$known = $ctx->links()->known( $scan, array_keys( $unique ) );
		$room  = max( 0, $this->limit( $ctx ) - $this->internal_count( $ctx ) );
		// A page the sitemap lists is read, also when the scan knew it only through nofollow links.
		$this->follow_known( array_keys( array_intersect_key( $unique, $known ) ), $ctx );
		$this->claim( array_slice( array_values( array_diff_key( $unique, $known ) ), 0, $room ), $ctx );
	}

	/**
	 * Findings, all in one call: the steps run without a deadline. ScanRunner calls finalize_step() instead.
	 *
	 * @param ScanContext $ctx Context.
	 */
	public function finalize( ScanContext $ctx ): void {
		$deadline = $ctx->deadline();
		$ctx->set_deadline( null );
		try {
			$cursor = 0;
			do {
				$cursor = $this->finalize_step( $ctx, $cursor );
			} while ( null !== $cursor );
		} finally {
			$ctx->set_deadline( $deadline );
		}
	}

	/**
	 * One finalize step: findings for the link rows after the cursor, until the batch deadline. Every step
	 * first says whether a sitemap an earlier scan had read was given up (see give_up()).
	 *
	 * @param ScanContext $ctx    Context.
	 * @param int         $cursor Last link row id handled; 0 to start.
	 */
	public function finalize_step( ScanContext $ctx, int $cursor ): ?int {
		$this->declare_unread( $ctx );
		if ( null === $this->findings || 'ok' !== ( $ctx->source_statuses()['loopback'] ?? 'ok' ) ) {
			return null;
		}
		return $this->findings->generate( $ctx, $cursor );
	}

	/**
	 * Effective crawl cap.
	 *
	 * @param ScanContext $ctx Context.
	 */
	private function limit( ScanContext $ctx ): int {
		return $ctx->features()->crawl_limit( (int) $ctx->settings()->get( 'crawl_limit' ) );
	}

	/**
	 * Internal URLs claimed so far. Read from the table once per process()/process_batch() call, then
	 * kept in step by record() as it adds internal rows.
	 *
	 * @param ScanContext $ctx Context.
	 */
	private function internal_count( ScanContext $ctx ): int {
		if ( null === $this->claimed ) {
			$this->claimed = $this->count_internal_rows( $ctx );
		}
		return $this->claimed;
	}

	/**
	 * Internal link rows of the scan.
	 *
	 * @param ScanContext $ctx Context.
	 */
	private function count_internal_rows( ScanContext $ctx ): int {
		global $wpdb;
		$table = \Strata\Core\Schema::table( 'links' );
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE scan_id = %d AND internal = 1', $table, $ctx->scan_id() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Whether a URL is in an excluded path.
	 *
	 * @param string      $abs URL.
	 * @param ScanContext $ctx Context.
	 */
	private function excluded( string $abs, ScanContext $ctx ): bool {
		return $this->normalizer()->is_excluded( $abs, (array) $ctx->settings()->get( 'excluded_paths' ) );
	}

	/**
	 * Normalizer for this site.
	 */
	private function normalizer(): UrlNormalizer {
		if ( null === $this->normalizer ) {
			$this->normalizer = ( new UrlNormalizer( home_url( '/' ) ) )->leave_out( self::other_site_folders() );
		}
		return $this->normalizer;
	}

	/**
	 * The folders of the other sites of a network in sub-folders, as paths (`/shop/`): on such a network the
	 * sites share one host, and the ones below this site's address are not this site's pages. Empty on a
	 * single site and on a network in sub-domains, where each site has a host of its own.
	 *
	 * @return string[]
	 */
	public static function other_site_folders(): array {
		$folders = array();
		if ( is_multisite() && ! is_subdomain_install() ) {
			$here  = get_site();
			$sites = get_sites(
				array(
					'number'       => 1000,
					'domain'       => $here ? $here->domain : '',
					'site__not_in' => array( get_current_blog_id() ),
					'deleted'      => 0,
				)
			);
			foreach ( (array) $sites as $site ) {
				if ( $site instanceof \WP_Site && '/' !== $site->path ) {
					$folders[] = $site->path;
				}
			}
		}
		/**
		 * Filters the folders under this site's address that belong to other sites and are not crawled as its
		 * pages.
		 *
		 * @param string[] $folders Paths, such as `/shop/`.
		 */
		return array_values( array_filter( array_map( 'strval', (array) apply_filters( 'strata_other_site_folders', $folders ) ) ) );
	}

	/**
	 * Permalinks of published public content and public term archives.
	 *
	 * @param int $limit Cap.
	 * @return string[]
	 */
	private function content_urls( int $limit ): array {
		$types = array_diff( array_values( get_post_types( array( 'public' => true ) ) ), array( 'attachment', 'elementor_library' ) );
		$ids   = get_posts(
			array(
				'post_type'      => $types,
				'post_status'    => 'publish',
				'posts_per_page' => min( $limit, 5000 ),
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);
		$urls  = array();
		foreach ( array_chunk( array_map( 'intval', $ids ), 500 ) as $chunk ) {
			_prime_post_caches( $chunk, false, false ); // One query per 500 posts, not one per permalink.
		}
		foreach ( $ids as $id ) {
			$link = get_permalink( (int) $id );
			if ( $link ) {
				$urls[] = $link;
			}
		}
		$terms = get_terms(
			array(
				'taxonomy'   => array_values( get_taxonomies( array( 'public' => true ) ) ),
				'hide_empty' => true,
				'number'     => 500,
			)
		);
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$link = get_term_link( $term );
			if ( is_string( $link ) ) {
				$urls[] = $link;
			}
		}
		return $urls;
	}
}
