<?php
/**
 * Tests redirect rules by requesting their source addresses.
 *
 * @package Strata
 */

namespace Strata\Adapters\Redirect;

defined( 'ABSPATH' ) || exit;

use Strata\Analysis\HttpProbe;
use Strata\Domain\Redirect;
use Strata\Repository\StrataRedirectRepository;

/**
 * "Test all" on Links > Redirects: requests each rule's source address on this site and says what a visitor
 * gets. The admin runs it in chunks (run()), so no request outlives the host's time limit: a chunk tests at
 * most CHUNK rules, starts no request after its budget (but always tests one), keeps the crawl pause between
 * requests, and ends early after a busy answer so the client can wait before asking again. A busy, timed out
 * or refused answer is never called broken (HttpProbe::transient()).
 */
final class RedirectTester {
	/** Most rules tested in one request. */
	const CHUNK = 10;

	/** Most rules one Test all covers. */
	const MAX_RULES = 2000;

	/** Seconds a chunk may spend starting requests. */
	const BUDGET = 15.0;

	/** How long the client waits after a busy answer before the next chunk, in milliseconds. */
	const BUSY_WAIT_MS = 5000;

	/** @var HttpProbe */
	private $probe;

	/** @var callable(int):void */
	private $sleep;

	/** @var float */
	private $budget;

	/**
	 * @param HttpProbe     $probe  Probe.
	 * @param callable|null $sleep  fn( int $ms ) that pauses; defaults to usleep.
	 * @param float         $budget Seconds a chunk may spend starting requests.
	 */
	public function __construct( HttpProbe $probe, ?callable $sleep = null, float $budget = self::BUDGET ) {
		$this->probe  = $probe;
		$this->sleep  = $sleep ?? static function ( int $ms ): void {
			usleep( $ms * 1000 );
		};
		$this->budget = $budget;
	}

	/**
	 * Tests the rules from $offset on, one chunk.
	 *
	 * @param Redirect[] $rules    Every rule, in a stable order.
	 * @param int        $offset   First rule to test.
	 * @param int        $delay_ms Pause between requests.
	 * @return array{results: array<int,array<string,mixed>>, next: ?int, total: int, wait_ms: int}
	 */
	public function run( array $rules, int $offset, int $delay_ms ): array {
		$rules   = array_values( array_slice( $rules, 0, self::MAX_RULES ) );
		$total   = count( $rules );
		$start   = microtime( true );
		$results = array();
		$wait    = 0;
		$i       = max( 0, $offset );
		$asked   = false;
		$end     = min( $total, $i + self::CHUNK );
		for ( ; $i < $end; $i++ ) {
			$needs = self::needs_request( $rules[ $i ] );
			if ( $needs && $asked ) {
				if ( microtime( true ) - $start >= $this->budget ) {
					break;
				}
				if ( $delay_ms > 0 ) {
					( $this->sleep )( $delay_ms );
				}
			}
			$row          = $this->check( $rules[ $i ] );
			$row['index'] = $i;
			$results[]    = $row;
			$asked        = $asked || $needs;
			if ( ! empty( $row['busy'] ) ) {
				$wait = self::BUSY_WAIT_MS;
				++$i;
				break;
			}
		}
		return array(
			'results' => $results,
			'next'    => $i < $total ? $i : null,
			'total'   => $total,
			'wait_ms' => $wait,
		);
	}

	/**
	 * What a visitor gets at one rule's source address.
	 *
	 * @param Redirect $r Rule.
	 * @return array<string,mixed> from, to, source, native_id, source_label, code, outcome (works, broken, loop, chain,
	 *                             shadowed, no-redirect, unchecked, pattern or off), status, final_url, hops, message, busy.
	 */
	public function check( Redirect $r ): array {
		$out = array(
			'from'         => $r->from,
			'to'           => $r->to,
			'source'       => $r->source,
			'native_id'    => $r->native_id,
			'source_label' => RedirectSources::LABELS[ $r->source ] ?? $r->source,
			'code'         => $r->code,
			'outcome'      => 'unchecked',
			'status'       => null,
			'final_url'    => null,
			'hops'         => 0,
			'message'      => '',
			'busy'         => false,
		);
		if ( ! $r->enabled ) {
			$out['outcome'] = 'off';
			$out['message'] = __( 'This rule is switched off, so it was not tested.', 'strata-site-audit' );
			return $out;
		}
		if ( $r->regex ) {
			$out['outcome'] = 'pattern';
			$out['message'] = __( 'A pattern rule matches many addresses, so there is no one address to test.', 'strata-site-audit' );
			return $out;
		}
		$url = self::url_for( $r->from );
		if ( null === $url ) {
			$out['message'] = __( 'The source address is not on this site, so Strata did not request it.', 'strata-site-audit' );
			return $out;
		}
		$p                = $this->probe->probe( $url, false, 'GET' );
		$status           = (int) $p['status'];
		$out['status']    = $status > 0 ? $status : null;
		$out['final_url'] = (string) $p['final_url'];
		$out['hops']      = count( (array) $p['hops'] );
		$error            = null === $p['error'] ? null : (string) $p['error'];
		if ( ! empty( $p['loop'] ) || 'Too many redirects' === $error ) {
			$out['outcome'] = 'loop';
			$out['message'] = __( 'The redirects go round in a circle, so the page never loads.', 'strata-site-audit' );
			return $out;
		}
		if ( HttpProbe::transient( $status, $error ) ) {
			$out['busy']    = HttpProbe::busy( $status );
			$out['message'] = $out['busy']
				? __( 'The server said it was busy. Test again later.', 'strata-site-audit' )
				: __( 'The server did not answer in time. Test again later.', 'strata-site-audit' );
			return $out;
		}
		if ( 0 === $status ) {
			$out['outcome'] = 'broken';
			$out['message'] = (string) $error;
			return $out;
		}
		// A rule that answers with an error (410, 451, 403, 404) sends nobody anywhere, so a redirect to another
		// address is another rule answering first. A server that only tidies the address itself (https, www, the
		// trailing slash) is not another rule: the rule works when the tidied address gives its code.
		if ( $r->code >= 400 ) {
			$other = self::first_other_address( $url, $p );
			if ( null !== $other ) {
				return self::shadowed( $out, $other );
			}
			if ( $status === $r->code ) {
				$out['outcome'] = 'works';
				return $out;
			}
		}
		if ( 0 === $out['hops'] || $r->code >= 400 ) {
			$out['outcome'] = 'no-redirect';
			$out['message'] = __( 'The address answered without redirecting. Another rule, a page with that address or a cache may answer first.', 'strata-site-audit' );
			return $out;
		}
		// The first answer must send visitors to this rule's target; another plugin's rule may answer first.
		$first = $out['hops'] > 1 ? (string) ( $p['hops'][1]['url'] ?? '' ) : $out['final_url'];
		if ( '' !== $first && '' !== trim( $r->to ) && self::place( $first ) !== self::place( $r->to ) ) {
			return self::shadowed( $out, $first );
		}
		if ( $status >= 300 ) {
			$out['outcome'] = 'broken';
			$out['message'] = __( 'The target does not load.', 'strata-site-audit' );
			return $out;
		}
		$out['outcome'] = $out['hops'] > 1 ? 'chain' : 'works';
		if ( $out['hops'] > 1 ) {
			$out['message'] = sprintf(
				/* translators: %d: number of redirects in a row. */
				_n( 'Visitors pass through %d redirect before the page loads.', 'Visitors pass through %d redirects before the page loads.', $out['hops'], 'strata-site-audit' ),
				$out['hops']
			);
		}
		return $out;
	}

	/**
	 * The verdict for a rule another redirect answers before.
	 *
	 * @param array<string,mixed> $out   Result being built, see check().
	 * @param string              $first Address the other redirect sends visitors to.
	 * @return array<string,mixed>
	 */
	private static function shadowed( array $out, string $first ): array {
		$out['outcome'] = 'shadowed';
		$out['message'] = sprintf(
			/* translators: %s: address the other redirect sends visitors to. */
			__( 'Another redirect answers first (to %s), so this rule never runs.', 'strata-site-audit' ),
			self::shown( $first )
		);
		return $out;
	}

	/**
	 * The first address the redirects from $url lead to that is not $url itself, or null when every hop only
	 * tidied the address: another scheme, www added or dropped, the trailing slash, letter case.
	 *
	 * @param string              $url Address requested.
	 * @param array<string,mixed> $p   Probe result: hops holds each address that redirected, final_url the last one.
	 */
	private static function first_other_address( string $url, array $p ): ?string {
		$hops    = array_values( (array) $p['hops'] );
		$targets = array();
		for ( $i = 1, $n = count( $hops ); $i < $n; $i++ ) {
			$targets[] = (string) ( $hops[ $i ]['url'] ?? '' );
		}
		if ( array() !== $hops ) {
			$targets[] = (string) $p['final_url'];
		}
		$own = self::place( self::without_www( $url ) );
		foreach ( $targets as $target ) {
			if ( '' !== $target && self::place( self::without_www( $target ) ) !== $own ) {
				return $target;
			}
		}
		return null;
	}

	/**
	 * The address with this site's host written the way the home URL writes it, when the two differ only by www.
	 *
	 * @param string $url URL.
	 */
	private static function without_www( string $url ): string {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$home = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$bare = static function ( string $h ): string {
			return (string) preg_replace( '/^www\./', '', strtolower( $h ) );
		};
		if ( '' === $host || $host === $home || $bare( $host ) !== $bare( $home ) ) {
			return $url;
		}
		return (string) preg_replace( '#^(https?://)' . preg_quote( $host, '#' ) . '#i', '${1}' . $home, $url );
	}

	/**
	 * An address in one form for comparing a redirect's answer with a rule's target: host (this site's for a
	 * path), then the path as redirects store it, lowercased, then the query string.
	 *
	 * @param string $url Path or URL.
	 */
	private static function place( string $url ): string {
		$url   = trim( $url );
		$host  = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$home  = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		$path  = '' === $host || $host === $home
			? StrataRedirectRepository::normalize( $url )
			: '/' . trim( StrataRedirectRepository::decode( (string) wp_parse_url( $url, PHP_URL_PATH ) ), '/' );
		return ( '' === $host ? $home : $host ) . strtolower( $path ) . ( '' === $query ? '' : '?' . $query );
	}

	/**
	 * An address as the admin shows it: a path on this site, else the full address.
	 *
	 * @param string $url URL.
	 */
	private static function shown( string $url ): string {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( '' !== $host && strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) !== $host ) {
			return $url;
		}
		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		return ( '' === $path ? '/' : $path ) . ( '' === $query ? '' : '?' . $query );
	}

	/**
	 * Whether testing the rule sends a request.
	 *
	 * @param Redirect $r Rule.
	 */
	private static function needs_request( Redirect $r ): bool {
		return $r->enabled && ! $r->regex && null !== self::url_for( $r->from );
	}

	/**
	 * The full address of a rule's source on this site, or null when it is on another host.
	 *
	 * @param string $from Source path or URL.
	 */
	public static function url_for( string $from ): ?string {
		$from = trim( $from );
		if ( '' === $from ) {
			return null;
		}
		$home  = home_url( '/' );
		$host  = (string) wp_parse_url( $from, PHP_URL_HOST );
		$hhost = (string) wp_parse_url( $home, PHP_URL_HOST );
		if ( '' !== $host ) {
			if ( strtolower( $host ) !== strtolower( $hhost ) || ! preg_match( '#^https?://#i', $from ) ) {
				return null;
			}
			return $from;
		}
		if ( 0 === strpos( $from, '//' ) ) {
			return null;
		}
		$path = '/' . ltrim( $from, '/' );
		$base = (string) wp_parse_url( $home, PHP_URL_PATH );
		$base = '' === $base ? '/' : $base;
		// A rule already written with the site's sub-folder is used as is; otherwise it is relative to the site.
		if ( '/' !== $base && 0 === strpos( $path, $base ) ) {
			$port   = wp_parse_url( $home, PHP_URL_PORT );
			$origin = (string) wp_parse_url( $home, PHP_URL_SCHEME ) . '://' . $hhost . ( $port ? ':' . $port : '' );
			return $origin . $path;
		}
		return home_url( $path );
	}
}
