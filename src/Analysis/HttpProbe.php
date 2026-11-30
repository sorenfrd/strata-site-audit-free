<?php
/**
 * HTTP checks that record every redirect hop.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

use Strata\Core\Settings;

/**
 * Requests URLs without following redirects automatically, so chains and loops are visible.
 */
class HttpProbe {
	const MAX_HOPS  = 10;
	const MAX_BYTES = 2097152;

	/**
	 * Bytes a GET may read when it rechecks a file whose HEAD failed.
	 */
	const GET_BYTES = 65536;

	/** Redirects fetch_text() follows. */
	const MAX_TEXT_REDIRECTS = 3;

	/**
	 * Statuses a busy or rate-limiting host answers with. They say nothing about whether the page exists.
	 */
	const BUSY_STATUSES = array( 429, 502, 503, 504 );

	/** Shortest pause before a busy URL is asked again, in milliseconds. */
	const BUSY_MIN_MS = 500;

	/** Longest pause before a busy URL is asked again, whatever Retry-After says, in milliseconds. */
	const BUSY_MAX_MS = 5000;

	/** @var Settings */
	protected $settings;

	/**
	 * When the last crawl request (or round) finished, so crawl_delay_ms also applies between batches.
	 *
	 * @var float|null
	 */
	protected $last_round = null;

	/** @var UrlNormalizer|null */
	private $normalizer;

	/**
	 * Retry-After of the last response, in seconds, or null when it had none in seconds.
	 *
	 * @var int|null
	 */
	private $retry_after = null;

	/**
	 * @param Settings $settings Settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Probes one URL.
	 *
	 * @param string               $url       URL.
	 * @param bool                 $want_body Return the body of a final HTML 2xx response.
	 * @param string               $method    GET or HEAD.
	 * @param array<string, mixed> $overrides Request arguments merged over the defaults before the strata_http_args filter.
	 *                                        The key `guard` (callable(string $url): ?string) is not sent: it runs before
	 *                                        every request, redirect hops included, and a non-null result stops the probe
	 *                                        with status 0 and that result as the error. With a guard, redirection
	 *                                        stays 0, override keys removed by the filter are restored, and override
	 *                                        keys that are not standard request arguments keep the caller's value.
	 * @return array{status:int,final_url:string,hops:array<int,array{url:string,status:int}>,content_type:?string,body:?string,error:?string,loop:bool,checked?:string}
	 * @throws \InvalidArgumentException When a guard is given but is not callable.
	 */
	public function probe( string $url, bool $want_body = false, string $method = 'GET', array $overrides = array() ): array {
		$guard = $overrides['guard'] ?? null;
		if ( null !== $guard && ! is_callable( $guard ) ) {
			throw new \InvalidArgumentException( 'The probe guard must be callable.' );
		}
		unset( $overrides['guard'] );
		$args  = $this->args( $method, $overrides );
		$fixed = array_keys( $overrides );
		if ( null !== $guard ) {
			// The guard (PublicTarget) decides which hosts are allowed; WordPress's own check would
			// also refuse public hosts on ports other than 80, 443 and 8080.
			$args['reject_unsafe_urls'] = false;
			$fixed[]                    = 'reject_unsafe_urls';
		}
		$args['_strata'] = array( 'fixed' => $fixed );
		if ( null !== $guard ) {
			// Guarded requests: hops must go through the guard, and a filter may not drop the caller's arguments
			// or replace the caller's own keys (those that are not standard request arguments).
			$args    += $overrides;
			$defaults = $this->defaults( $method );
			foreach ( $overrides as $key => $value ) {
				if ( ! array_key_exists( $key, $defaults ) ) {
					$args[ $key ] = $value;
				}
			}
			$args['redirection'] = 0;
		}
		$out            = $this->follow( $this->new_result( $url ), array( $url => true ), $url, $want_body, $args, $guard );
		$out['checked'] = self::seen( $method, $out['status'] );
		return $out;
	}

	/**
	 * One request as the evidence of a finding shows it: the method and the final status, such as "HEAD 405" or
	 * "GET no answer".
	 *
	 * @param string $method Method.
	 * @param int    $status Final status, 0 when there was no answer.
	 */
	public static function seen( string $method, int $status ): string {
		return strtoupper( $method ) . ' ' . ( 0 === $status ? 'no answer' : (string) $status );
	}

	/**
	 * Joins what two tries of the same URL saw, in order.
	 *
	 * @param array<string,mixed> $first  Earlier result.
	 * @param array<string,mixed> $second Later result; it is returned with the joined record.
	 * @return array<string,mixed>
	 */
	protected static function after( array $first, array $second ): array {
		$before            = (string) ( $first['checked'] ?? '' );
		$second['checked'] = trim( $before . ( '' === $before ? '' : ' → ' ) . (string) ( $second['checked'] ?? '' ) );
		return $second;
	}

	/**
	 * Requests $current through the WP HTTP API and follows its redirects, continuing a probe result.
	 * probe() starts here with an empty result; ParallelProbe hands over chains that leave the site.
	 *
	 * @param array<string,mixed> $out       Result so far (see probe()); hops already recorded count towards MAX_HOPS.
	 * @param array<string,bool>  $visited   URLs requested so far, $current included.
	 * @param string              $current   URL to request next.
	 * @param bool                $want_body See probe().
	 * @param array<string,mixed> $args      Request arguments.
	 * @param callable|null       $guard     See probe().
	 * @return array{status:int,final_url:string,hops:array<int,array{url:string,status:int}>,content_type:?string,body:?string,error:?string,loop:bool,checked?:string}
	 */
	protected function follow( array $out, array $visited, string $current, bool $want_body, array $args, ?callable $guard = null ): array {
		for ( $i = count( (array) $out['hops'] ); $i <= self::MAX_HOPS; $i++ ) {
			$refusal = null === $guard ? null : $guard( $current );
			if ( null !== $refusal ) {
				$out['status']    = 0;
				$out['error']     = (string) $refusal;
				$out['final_url'] = $current;
				return $out;
			}
			$res     = wp_remote_request( $current, $this->for_hop( $current, $args ) );
			$failure = self::no_response( $res );
			if ( null !== $failure ) {
				$out['status']    = 0;
				$out['error']     = $failure;
				$out['final_url'] = $current;
				return $out;
			}
			$retry             = wp_remote_retrieve_header( $res, 'retry-after' );
			$retry             = is_array( $retry ) ? (string) end( $retry ) : (string) $retry;
			$this->retry_after = preg_match( '/^\s*(\d{1,6})\s*$/', $retry, $m ) ? (int) $m[1] : null;
			$location          = wp_remote_retrieve_header( $res, 'location' );
			$type              = wp_remote_retrieve_header( $res, 'content-type' );
			$next              = $this->apply_response(
				$out,
				$visited,
				$current,
				(int) wp_remote_retrieve_response_code( $res ),
				is_array( $location ) ? (string) end( $location ) : (string) $location,
				'' === $type ? null : ( is_array( $type ) ? (string) end( $type ) : (string) $type ),
				$want_body ? (string) wp_remote_retrieve_body( $res ) : null
			);
			if ( null === $next ) {
				return $out;
			}
			$current = $next;
		}
		return $out;
	}

	/**
	 * Why a request got no response, or null when it got one. A response is an array. A WP_Error gives its
	 * message; anything else (a pre_http_request callback of another plugin that answered true, a string or
	 * an object) is no response at all and gives `No response`, the error the parallel probe gives for it.
	 *
	 * @param mixed $res What wp_remote_request() returned.
	 */
	private static function no_response( $res ): ?string {
		if ( is_array( $res ) ) {
			return null;
		}
		return is_wp_error( $res ) ? $res->get_error_message() : 'No response';
	}

	/**
	 * Empty probe result for a URL.
	 *
	 * @param string $url URL.
	 * @return array{status:int,final_url:string,hops:array<int,array{url:string,status:int}>,content_type:?string,body:?string,error:?string,loop:bool,checked?:string}
	 */
	protected function new_result( string $url ): array {
		return array(
			'status'       => 0,
			'final_url'    => $url,
			'hops'         => array(),
			'content_type' => null,
			'body'         => null,
			'error'        => null,
			'loop'         => false,
		);
	}

	/**
	 * Applies one response to a probe result: records a redirect hop, or completes the result.
	 *
	 * @param array<string,mixed> $out          Result being built, see probe().
	 * @param array<string,bool>  $visited      URLs requested so far.
	 * @param string              $current      URL that was requested.
	 * @param int                 $code         Status code.
	 * @param string              $location     Last Location header, or ''.
	 * @param string|null         $content_type Last Content-Type header, or null.
	 * @param string|null         $body         Body when the caller wants it, else null.
	 * @return string|null The next URL to request, or null when $out is final.
	 */
	protected function apply_response( array &$out, array &$visited, string $current, int $code, string $location, ?string $content_type, ?string $body ): ?string {
		if ( $code >= 300 && $code < 400 && '' !== $location ) {
			$out['hops'][] = array(
				'url'    => $current,
				'status' => $code,
			);
			$next          = ( new UrlNormalizer( $current ) )->normalize( $location, $current );
			if ( null === $next ) {
				$out['status']    = $code;
				$out['final_url'] = $current;
				$out['error']     = 'Redirect to a non-web address';
				return null;
			}
			if ( isset( $visited[ $next ] ) ) {
				$out['status']    = $code;
				$out['final_url'] = $next;
				$out['loop']      = true;
				return null;
			}
			if ( count( $out['hops'] ) >= self::MAX_HOPS ) {
				$out['status']    = $code;
				$out['final_url'] = $next;
				$out['error']     = 'Too many redirects';
				return null;
			}
			$visited[ $next ] = true;
			return $next;
		}
		$out['status']       = $code;
		$out['final_url']    = $current;
		$out['content_type'] = $content_type;
		if ( null !== $body && $code >= 200 && $code < 300 && HtmlExtractor::is_html( $content_type ) ) {
			$out['body'] = $body;
		}
		return null;
	}

	/**
	 * Body of a 2xx response of any content type (sitemaps), or null. Redirects are followed here, one hop at
	 * a time and at most MAX_TEXT_REDIRECTS of them, with the checks of for_hop() on every hop, so a redirect
	 * to a private address is never fetched, and a hop that leaves the site is not requested at all. A body from outside
	 * the site is not returned.
	 *
	 * @param string $url URL.
	 */
	public function fetch_text( string $url ): ?string {
		return $this->read_text( $url )['body'];
	}

	/**
	 * Requests a text document and follows its redirects (see fetch_text()), and says how it went: the status
	 * of the last answer (0 when there was none, with the transport error) next to the body, so a caller can
	 * tell a missing document from a busy host or a timeout.
	 *
	 * @param string $url URL.
	 * @return array{status:int,body:?string,error:?string,refused:bool} `refused` is true when asking again cannot help: the address or a redirect leaves the site.
	 */
	public function read_text( string $url ): array {
		$args                = $this->args( 'GET' );
		$args['redirection'] = 0;
		$current             = ( new UrlNormalizer( $url ) )->normalize( $url, $url ) ?? $url;
		$visited             = array( $current => true );
		$status              = 0;
		for ( $hop = 0; $hop <= self::MAX_TEXT_REDIRECTS; $hop++ ) {
			$res     = wp_remote_request( $current, $this->for_hop( $current, $args ) );
			$failure = self::no_response( $res );
			if ( null !== $failure ) {
				return array(
					'status'  => 0,
					'body'    => null,
					'error'   => $failure,
					'refused' => ! $this->is_internal( $current ),
				);
			}
			$status   = (int) wp_remote_retrieve_response_code( $res );
			$location = wp_remote_retrieve_header( $res, 'location' );
			$location = is_array( $location ) ? (string) end( $location ) : (string) $location;
			if ( $status >= 300 && $status < 400 && '' !== $location ) {
				$next = ( new UrlNormalizer( $current ) )->normalize( $location, $current );
				if ( null === $next || isset( $visited[ $next ] ) ) {
					break;
				}
				if ( ! $this->is_internal( $next ) ) {
					// A sitemap speaks for its own site only: a hop off it is not requested.
					return array(
						'status'  => $status,
						'body'    => null,
						'error'   => 'Redirect leaves the site',
						'refused' => true,
					);
				}
				$visited[ $next ] = true;
				$current          = $next;
				continue;
			}
			$inside = $this->is_internal( $current );
			return array(
				'status'  => $status,
				'body'    => $status >= 200 && $status < 300 && $inside ? (string) wp_remote_retrieve_body( $res ) : null,
				'error'   => null,
				'refused' => ! $inside,
			);
		}
		return array(
			'status'  => $status,
			'body'    => null,
			'error'   => 'Redirect not followed',
			'refused' => true,
		);
	}

	/**
	 * Probes each URL in turn, one request at a time, pausing crawl_delay_ms between URLs and since the previous batch.
	 * URLs whose body is not wanted are checked with HEAD (see probe_file()). A URL whose host answers busy (see
	 * busy()) is asked once more after a pause of Retry-After, kept between BUSY_MIN_MS and BUSY_MAX_MS, unless
	 * that pause would end past the deadline; the second answer is kept. With a deadline, no URL starts once
	 * the deadline has passed or its pause would end past it, except the first when the batch must progress;
	 * those URLs are left out of the result.
	 *
	 * @param array<string,bool> $urls_to_want_body URL => whether to return the body (see probe()).
	 * @param float|null         $deadline          When to stop starting requests, as a microtime(true) value.
	 * @param bool               $must_progress     Whether the first URL is probed even past the deadline.
	 * @return array<string,array{status:int,final_url:string,hops:array<int,array{url:string,status:int}>,content_type:?string,body:?string,error:?string,loop:bool,checked?:string}> Results by URL, in input order.
	 */
	public function probe_batch( array $urls_to_want_body, ?float $deadline = null, bool $must_progress = true ): array {
		$out   = array();
		$delay = max( 0, (int) $this->settings->get( 'crawl_delay_ms' ) );
		foreach ( $urls_to_want_body as $url => $want_body ) {
			if ( ( array() !== $out || ! $must_progress ) && $this->past( $deadline, $delay ) ) {
				break;
			}
			$this->wait( $delay, $deadline );
			$out[ (string) $url ] = $this->check( (string) $url, (bool) $want_body );
			$this->last_round     = $this->now();
			if ( self::busy( $out[ (string) $url ]['status'] ) ) {
				$pause = min( self::BUSY_MAX_MS, max( self::BUSY_MIN_MS, $delay, 1000 * (int) $this->retry_after ) );
				if ( ! $this->past( $deadline, $pause ) ) {
					$this->wait( $pause, $deadline );
					$out[ (string) $url ] = self::after( $out[ (string) $url ], $this->check( (string) $url, (bool) $want_body ) );
					$this->last_round     = $this->now();
				}
			}
		}
		return $out;
	}

	/**
	 * One check of a URL for probe_batch(): a page with its body, or a file (see probe_file()).
	 *
	 * @param string $url       URL.
	 * @param bool   $want_body Whether to return the body.
	 * @return array{status:int,final_url:string,hops:array<int,array{url:string,status:int}>,content_type:?string,body:?string,error:?string,loop:bool,checked?:string}
	 */
	private function check( string $url, bool $want_body ): array {
		return $want_body ? $this->probe( $url, true ) : $this->probe_file( $url );
	}

	/**
	 * Whether a status means the host is busy or rate-limiting the crawl, not that the page is missing.
	 *
	 * @param int $status HTTP status.
	 */
	public static function busy( int $status ): bool {
		return in_array( $status, self::BUSY_STATUSES, true );
	}

	/**
	 * Whether the next request would start at or after the deadline, counting the pause before it.
	 *
	 * @param float|null $deadline Deadline as a microtime(true) value, or null for none.
	 * @param int        $delay_ms Pause before the next request.
	 */
	protected function past( ?float $deadline, int $delay_ms ): bool {
		if ( null === $deadline ) {
			return false;
		}
		$start = $this->now();
		if ( null !== $this->last_round ) {
			$start = max( $start, $this->last_round + $delay_ms / 1000 );
		}
		return $start >= $deadline;
	}

	/**
	 * Current time in seconds, as microtime(true).
	 */
	protected function now(): float {
		return microtime( true );
	}

	/**
	 * Checks a file with HEAD, then with a small GET when HEAD fails for a reason other than a timeout or a busy host.
	 *
	 * @param string $url URL.
	 * @return array{status:int,final_url:string,hops:array<int,array{url:string,status:int}>,content_type:?string,body:?string,error:?string,loop:bool,checked?:string}
	 */
	protected function probe_file( string $url ): array {
		$r = $this->probe( $url, false, 'HEAD' );
		if ( ( 0 === $r['status'] || $r['status'] >= 400 ) && ! self::timed_out( $r['error'] ) && ! self::busy( $r['status'] ) ) {
			// Some servers refuse or mishandle HEAD.
			$r = self::after( $r, $this->probe( $url, false, 'GET', array( 'limit_response_size' => self::GET_BYTES ) ) );
		}
		return $r;
	}

	/**
	 * Whether an outcome says nothing about the URL itself: a busy answer (see busy()), or no answer because the
	 * request timed out, could not connect, or got an empty or broken reply. A URL with such an outcome was not
	 * checked, so it is never reported as broken.
	 *
	 * @param int         $status HTTP status, 0 when there was no answer.
	 * @param string|null $error  Transport error when there was no answer.
	 */
	public static function transient( int $status, ?string $error ): bool {
		if ( self::busy( $status ) ) {
			return true;
		}
		if ( 0 !== $status || null === $error ) {
			return false;
		}
		// cURL 7: could not connect; 52: empty reply; 55 and 56: send or receive failure.
		return self::timed_out( $error ) || (bool) preg_match( '/\bcURL error (?:7|52|55|56)\b|connection (?:refused|reset)|empty reply/i', $error );
	}

	/**
	 * Whether a probe error is a timeout.
	 *
	 * @param string|null $error Error.
	 */
	public static function timed_out( ?string $error ): bool {
		$e = (string) $error;
		// cURL 28 is the timeout code; the text forms cover the streams transport. A host name
		// that happens to contain "timeout" (cURL 6, could not resolve) is a broken link.
		return (bool) preg_match( '/\bcURL error 28\b|\btimed out\b|^connection timeout\b/i', $e );
	}

	/**
	 * Probes several URLs, pausing crawl_delay_ms between each group of crawl_concurrency requests.
	 *
	 * @param string[] $urls      URLs.
	 * @param bool     $want_body See probe().
	 * @return array<string,array<string,mixed>>
	 */
	public function probe_many( array $urls, bool $want_body ): array {
		$out   = array();
		$chunk = max( 1, (int) $this->settings->get( 'crawl_concurrency' ) );
		$delay = max( 0, (int) $this->settings->get( 'crawl_delay_ms' ) );
		foreach ( array_chunk( array_values( array_unique( $urls ) ), $chunk ) as $group ) {
			$this->wait( $delay );
			foreach ( $group as $url ) {
				$out[ $url ] = $this->probe( $url, $want_body );
			}
			$this->last_round = microtime( true );
		}
		return $out;
	}

	/**
	 * Sleeps until crawl_delay_ms has passed since the last request or round of this probe, but never past $until.
	 *
	 * @param int        $delay_ms Delay.
	 * @param float|null $until    Latest time to sleep to, as a microtime(true) value.
	 */
	protected function wait( int $delay_ms, ?float $until = null ): void {
		if ( $delay_ms <= 0 || null === $this->last_round ) {
			return;
		}
		$end = $this->last_round + $delay_ms / 1000;
		if ( null !== $until ) {
			$end = min( $end, $until );
		}
		$left = $end - $this->now();
		if ( $left > 0 ) {
			usleep( (int) round( $left * 1000000 ) );
		}
	}

	/**
	 * Request arguments.
	 *
	 * @param string              $method    Method.
	 * @param array<string,mixed> $overrides Arguments merged over the defaults, before the filter.
	 * @return array<string,mixed>
	 */
	protected function args( string $method, array $overrides = array() ): array {
		$args = array_merge( $this->defaults( $method ), $overrides );
		/**
		 * Filters the HTTP arguments Strata uses for link checks.
		 *
		 * @param array<string,mixed> $args Arguments.
		 */
		return (array) apply_filters( 'strata_http_args', $args );
	}

	/**
	 * Request arguments for one hop. The site itself is trusted (self-signed
	 * staging certificates, loopback); anything off-site goes through the
	 * WordPress unsafe URL check and verifies TLS, so a redirect to a private
	 * address is never fetched and a bad certificate counts as broken.
	 * Keys the caller passed explicitly are left alone.
	 *
	 * @param string              $url  URL about to be requested.
	 * @param array<string,mixed> $args Arguments.
	 * @return array<string,mixed>
	 */
	protected function for_hop( string $url, array $args ): array {
		$fixed = (array) ( $args['_strata']['fixed'] ?? array() );
		unset( $args['_strata'] );
		$internal = $this->is_internal( $url );
		if ( ! in_array( 'reject_unsafe_urls', $fixed, true ) ) {
			$args['reject_unsafe_urls'] = ! $internal;
		}
		if ( ! in_array( 'sslverify', $fixed, true ) ) {
			$args['sslverify'] = $internal ? (bool) apply_filters( 'https_local_ssl_verify', false ) : true; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core loopback filter.
		}
		return $args;
	}

	/**
	 * Whether a URL is on this site.
	 *
	 * @param string $url Absolute URL.
	 */
	public function is_internal( string $url ): bool {
		if ( null === $this->normalizer ) {
			$this->normalizer = new UrlNormalizer( home_url() );
		}
		return $this->normalizer->is_internal( $url );
	}

	/**
	 * Default request arguments, before overrides and the filter.
	 *
	 * @param string $method Method.
	 * @return array<string,mixed>
	 */
	protected function defaults( string $method ): array {
		return array(
			'method'              => $method,
			'timeout'             => (int) $this->settings->get( 'crawl_timeout' ),
			'redirection'         => 0,
			'user-agent'          => 'Strata-Audit/' . STRATA_VERSION,
			'limit_response_size' => self::MAX_BYTES,
			'reject_unsafe_urls'  => false,
			'sslverify'           => (bool) apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core loopback filter.
			'headers'             => array( 'Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8' ),
		);
	}
}
