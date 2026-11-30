<?php
/**
 * Finds front-end libraries loaded by code.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

/**
 * Detects libraries like jQuery or Swiper from script and style URLs and enqueue handles.
 */
class LibraryDetector {
	/** @var array<int,array{id:string,label:string,match:string,handles:string[]}> */
	private $libraries;

	/**
	 * @param array<int,array{id:string,label:string,match:string,handles:string[]}> $libraries Definitions.
	 */
	public function __construct( array $libraries ) {
		$this->libraries = $libraries;
	}

	/**
	 * Loads definitions from a JSON file.
	 *
	 * @param string $path Path.
	 */
	public static function from_file( string $path ): self {
		$data = json_decode( (string) file_get_contents( $path ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- bundled data file.
		return new self( is_array( $data ) ? $data : array() );
	}

	/**
	 * Libraries found in HTML src/href attributes and enqueue calls. A tag inside a comment is not loaded, so
	 * comments are taken out first (see without_comments()).
	 *
	 * @param string                           $code     HTML or JS.
	 * @param array<int,array<string,mixed>>   $enqueues Enqueue facts from PhpAnalyzer.
	 * @param string                           $language `js` for JavaScript source; anything else is read as HTML.
	 * @return array<int,array{library:string,version:?string,src:?string,handle:?string,type:?string}>
	 */
	public function detect( string $code, array $enqueues, string $language = 'html' ): array {
		$sources = array();
		$code    = self::without_comments( $code, $language );
		if ( '' !== $code && preg_match_all( '/<(?:script|link)\b[^>]*?\b(?:src|href)\s*=\s*["\']([^"\']+)["\']/i', $code, $m ) ) {
			foreach ( $m[1] as $src ) {
				$sources[] = array(
					'src'    => $src,
					'handle' => null,
					'type'   => null,
				);
			}
		}
		foreach ( $enqueues as $e ) {
			$sources[] = array(
				'src'    => isset( $e['src'] ) ? (string) $e['src'] : null,
				'handle' => isset( $e['handle'] ) ? strtolower( (string) $e['handle'] ) : null,
				'type'   => isset( $e['type'] ) ? (string) $e['type'] : null,
			);
		}

		$out  = array();
		$seen = array();
		foreach ( $sources as $s ) {
			foreach ( $this->libraries as $lib ) {
				$hit = false;
				if ( null !== $s['src'] && '' !== $s['src'] ) {
					$path = strtolower( (string) preg_replace( '#^[a-z]+://[^/]+#i', '', $s['src'] ) );
					$hit  = 1 === preg_match( '#' . str_replace( '#', '\#', $lib['match'] ) . '#i', $path );
				}
				if ( ! $hit && null !== $s['handle'] ) {
					$hit = in_array( $s['handle'], (array) $lib['handles'], true );
				}
				if ( ! $hit ) {
					continue;
				}
				$version = null === $s['src'] ? null : $this->version( (string) $s['src'] );
				$key     = $lib['id'] . '|' . $version . '|' . $s['src'];
				if ( ! isset( $seen[ $key ] ) ) {
					$seen[ $key ] = true;
					$out[]        = array(
						'library' => $lib['id'],
						'version' => $version,
						'src'     => $s['src'],
						// The handle and its type name one WordPress load: the same pair enqueued twice is one library.
						'handle'  => $s['handle'],
						'type'    => $s['type'],
					);
				}
				break;
			}
		}
		return $out;
	}

	/**
	 * The code without its comments: `<!-- -->` always, and in JavaScript source also block comments and line
	 * comments. A JavaScript comment only counts where it starts a line or follows white space or a semicolon,
	 * so the two slashes of an address (`https://`, `"//cdn`) never start one. A comment that is never closed
	 * hides nothing: what follows it is read as live. JavaScript inside a script tag of an HTML unit keeps its
	 * comments, because `//` and `/*` are plain text in HTML.
	 *
	 * @param string $code     HTML or JS.
	 * @param string $language `js` for JavaScript source.
	 */
	private static function without_comments( string $code, string $language ): string {
		if ( '' === $code ) {
			return '';
		}
		$patterns = array( '/<!--.*?-->/s' );
		if ( 'js' === $language ) {
			$patterns[] = '/(?<![^\s;])\/\*.*?\*\//s';
			$patterns[] = '/(?<![^\s;])\/\/[^\r\n]*/';
		}
		foreach ( $patterns as $pattern ) {
			$stripped = preg_replace( $pattern, ' ', $code );
			// A pattern that could not run (a limit on a very long comment) leaves the code as it is.
			$code = is_string( $stripped ) ? $stripped : $code;
		}
		return $code;
	}

	/**
	 * Version from a URL: npm-style @x.y, a /x.y.z/ path segment, a -x.y.z file suffix, or ?ver=.
	 *
	 * @param string $src URL.
	 */
	private function version( string $src ): ?string {
		$patterns = array(
			'/@(\d+\.\d+(?:\.\d+)?)/',
			'#/(\d+\.\d+(?:\.\d+)?)/#',
			'/[.-](\d+\.\d+(?:\.\d+)?)(?:\.min)?\.(?:js|css)/',
			'/[?&]ver=(\d+(?:\.\d+)+)/',
		);
		foreach ( $patterns as $re ) {
			if ( preg_match( $re, $src, $m ) ) {
				return $m[1];
			}
		}
		return null;
	}
}
