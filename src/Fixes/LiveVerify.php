<?php
/**
 * Looks at the live site after a fix: does a visitor get the change?
 *
 * @package Strata
 */

namespace Strata\Fixes;

defined( 'ABSPATH' ) || exit;

use Strata\Analysis\HtmlExtractor;
use Strata\Analysis\HttpProbe;
use Strata\Analysis\LiveRender;
use Strata\Analysis\UrlNormalizer;
use Strata\Contracts\VerifiableFixer;
use Strata\Domain\Finding;
use Strata\Domain\FixResult;

/**
 * A fix changes what is stored. What a visitor gets can still be the old page: a page cache, a CDN, a place
 * Strata did not find. After a fix that can be checked (Contracts\VerifiableFixer) Strata asks for one page
 * as a visitor would (logged out, with the cache-busting argument of the scan's own live checks) and looks.
 *
 * The answer never fails the fix: the stored data is changed and Undo is there. It is one of three, added to
 * the fix's message and kept on its Activity record.
 */
final class LiveVerify {
	/** The change shows on the live site. */
	const SHOWN = 'shown';

	/** The live site still shows the old version. */
	const NOT_SHOWN = 'not_shown';

	/** Strata could not look: the page did not load, is not public, or the site cannot request its own pages. */
	const UNCHECKED = 'unchecked';

	/** Kinds of check: an address that must be in no link of the page, a text that must not be on the page, an
	 * image that must have no empty alt text, an address that must redirect. */
	const NO_LINK      = 'no_link';
	const NO_TEXT      = 'no_text';
	const NO_EMPTY_ALT = 'no_empty_alt';
	const REDIRECTS_TO = 'redirects_to';

	/** Longest wait for the page, in seconds. */
	const SECONDS = 4;

	/** Most checks in one request: a bulk run of ten fixes makes one, not ten. */
	const PER_REQUEST = 1;

	/** @var int Checks made in this request. */
	private static $made = 0;

	/** @var HttpProbe */
	private $probe;

	/**
	 * @param HttpProbe $probe Makes the request.
	 */
	public function __construct( HttpProbe $probe ) {
		$this->probe = $probe;
	}

	/**
	 * Checks one finished fix. Null when there is nothing to check or checking is off; otherwise the `state`
	 * (SHOWN, NOT_SHOWN or UNCHECKED) and the `kind` of check that was made.
	 *
	 * @param object              $fixer    The fixer that ran.
	 * @param Finding             $f        Finding.
	 * @param array<string,mixed> $args     The fix's arguments.
	 * @param FixResult           $result   Its result.
	 * @param string|null         $loopback What the last links scan saw when it asked for the home page ('ok',
	 *                                      'unreadable ...'), or null when there is none.
	 * @return array{state:string,kind:string}|null
	 */
	public function check( $fixer, Finding $f, array $args, FixResult $result, ?string $loopback ): ?array {
		// A fix with places left to do has not finished: the page may rightly still show the old version.
		if ( ! $fixer instanceof VerifiableFixer || ! $result->ok || $result->keep_open ) {
			return null;
		}
		/**
		 * Whether Strata looks at the live page after a fix.
		 *
		 * @param bool $on Default true.
		 */
		if ( ! apply_filters( 'strata_verify_fixes', true ) ) {
			return null;
		}
		$target = $fixer->verify_target( $f, $args, $result );
		if ( null === $target || '' === $target['url'] || '' === $target['needle'] ) {
			return null;
		}
		// The site could not request its own pages in the last scan: asking again would only make the person wait.
		if ( null !== $loopback && 'ok' !== $loopback ) {
			return array(
				'state' => self::UNCHECKED,
				'kind'  => $target['kind'],
			);
		}
		if ( self::$made >= self::PER_REQUEST ) {
			return null;
		}
		++self::$made;
		return array(
			'state' => self::REDIRECTS_TO === $target['kind'] ? $this->redirect( $target['url'], $target['needle'] ) : $this->page( $target['url'], $target['kind'], $target['needle'] ),
			'kind'  => $target['kind'],
		);
	}

	/**
	 * Starts the count of checks again (a new request in a long process, such as WP-CLI or a test).
	 */
	public static function forget(): void {
		self::$made = 0;
	}

	/**
	 * Asks for a page and judges it.
	 *
	 * @param string $url    Page address.
	 * @param string $kind   Kind of check.
	 * @param string $needle What must be gone.
	 */
	private function page( string $url, string $kind, string $needle ): string {
		$ask    = add_query_arg( LiveRender::NOCACHE_ARG, time(), $url );
		$result = $this->probe->probe( $ask, true, 'GET', array( 'timeout' => self::SECONDS ) );
		// Only the page itself counts: not a redirect to a login or another page, not an error page.
		if ( 200 !== (int) $result['status'] || ! is_string( $result['body'] ) || '' === $result['body'] || (string) $result['final_url'] !== $ask ) {
			return self::UNCHECKED;
		}
		$shown = self::judge( $kind, $needle, $result['body'], $url );
		return null === $shown ? self::UNCHECKED : ( $shown ? self::SHOWN : self::NOT_SHOWN );
	}

	/**
	 * Asks for an address and looks whether it redirects to the target.
	 *
	 * @param string $url    The address that should redirect.
	 * @param string $target Where it should end.
	 */
	private function redirect( string $url, string $target ): string {
		$result = $this->probe->probe( $url, false, 'GET', array( 'timeout' => self::SECONDS ) );
		if ( 0 === (int) $result['status'] ) {
			return self::UNCHECKED;
		}
		$norm = new UrlNormalizer( home_url( '/' ) );
		$want = $norm->normalize( $target, home_url( '/' ) );
		$hops = array_column( (array) $result['hops'], 'url' );
		$ends = array_merge( $hops, array( (string) $result['final_url'] ) );
		array_shift( $ends ); // The address itself is not where it leads.
		foreach ( $ends as $end ) {
			if ( null !== $want && self::same( (string) $norm->normalize( (string) $end, $url ), $want ) ) {
				return self::SHOWN;
			}
		}
		return self::NOT_SHOWN;
	}

	/**
	 * Whether a page's HTML shows the change: true, false, or null when the kind is unknown.
	 *
	 * @param string $kind   Kind of check.
	 * @param string $needle What must be gone.
	 * @param string $html   The page's HTML.
	 * @param string $url    The page's address, for its relative links.
	 */
	public static function judge( string $kind, string $needle, string $html, string $url ): ?bool {
		if ( self::NO_LINK === $kind ) {
			$norm = new UrlNormalizer( home_url( '/' ) );
			$want = $norm->normalize( $needle, $url );
			if ( null === $want ) {
				return null;
			}
			foreach ( ( new HtmlExtractor() )->extract( $html ) as $link ) {
				$abs = $norm->normalize( (string) $link['url'], $url );
				if ( null !== $abs && self::same( $abs, $want ) ) {
					return false;
				}
			}
			return true;
		}
		if ( self::NO_TEXT === $kind ) {
			// What a visitor reads: script, style and code blocks may hold the text without showing a broken page.
			$text = (string) preg_replace( '#<(script|style|code|pre|textarea)\b[^>]*>.*?</\1>#is', ' ', $html );
			return false === stripos( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), $needle );
		}
		if ( self::NO_EMPTY_ALT === $kind ) {
			if ( ! class_exists( '\WP_HTML_Tag_Processor' ) ) {
				return null;
			}
			$tags = new \WP_HTML_Tag_Processor( $html );
			$seen = false;
			while ( $tags->next_tag( array( 'tag_name' => 'img' ) ) ) {
				$class = ' ' . (string) $tags->get_attribute( 'class' ) . ' ';
				if ( false === strpos( $class, ' wp-image-' . $needle . ' ' ) ) {
					continue;
				}
				$seen = true;
				$alt  = $tags->get_attribute( 'alt' );
				if ( null === $alt || true === $alt || '' === trim( (string) $alt ) ) {
					return false;
				}
			}
			// The image is not on the page in a form Strata knows it by: that is not "the change shows".
			return $seen ? true : null;
		}
		return null;
	}

	/**
	 * Whether two normalized addresses are the same page: the same but for a slash at the end.
	 *
	 * @param string $a One address.
	 * @param string $b Another.
	 */
	private static function same( string $a, string $b ): bool {
		return untrailingslashit( $a ) === untrailingslashit( $b );
	}

	/**
	 * The sentence added to a fix's message, or '' when there is nothing to say.
	 *
	 * @param string|null $state SHOWN, NOT_SHOWN, UNCHECKED or null.
	 * @param string      $kind  Kind of check.
	 */
	public static function sentence( ?string $state, string $kind = '' ): string {
		if ( self::SHOWN === $state ) {
			return self::REDIRECTS_TO === $kind
				? __( 'Checked on the live site: the address redirects now.', 'strata-site-audit' )
				: __( 'Checked on the live page: the change shows.', 'strata-site-audit' );
		}
		if ( self::NOT_SHOWN === $state ) {
			return self::REDIRECTS_TO === $kind
				? __( 'The address does not redirect on the live site yet. A page cache or another redirect rule may answer first.', 'strata-site-audit' )
				: __( 'The live page still shows the old version. Clear your page cache; if it stays, the page gets it from a place Strata did not change.', 'strata-site-audit' );
		}
		return '';
	}

	/**
	 * The first page of a finding's `found_on` list that is an address of this site, or ''.
	 *
	 * @param Finding $f Finding.
	 */
	public static function page_of( Finding $f ): string {
		$norm = ( new UrlNormalizer( home_url( '/' ) ) )->leave_out( \Strata\Scanners\LinksScanner::other_site_folders() );
		foreach ( (array) ( $f->evidence['found_on'] ?? array() ) as $entry ) {
			$url = is_array( $entry ) ? (string) ( $entry['url'] ?? '' ) : '';
			if ( preg_match( '#^https?://#i', $url ) && $norm->in_site( $url ) && ! UrlNormalizer::is_file_url( $url ) ) {
				return $url;
			}
		}
		return '';
	}
}
