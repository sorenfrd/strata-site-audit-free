<?php
/**
 * Pulls links and asset URLs out of HTML.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

/**
 * Extracts raw URLs in document order. Callers normalize them.
 */
class HtmlExtractor {
	/**
	 * Whether a Content-Type header is HTML.
	 *
	 * @param string|null $content_type Header value.
	 */
	public static function is_html( ?string $content_type ): bool {
		return null !== $content_type && false !== stripos( $content_type, 'text/html' );
	}

	/** @var bool */
	private $has_dom;

	/**
	 * @param bool|null $has_dom Whether PHP can parse HTML; null asks for the DOMDocument class (a test seam).
	 */
	public function __construct( ?bool $has_dom = null ) {
		$this->has_dom = $has_dom ?? class_exists( \DOMDocument::class );
	}

	/**
	 * URLs with the element and attribute they came from.
	 *
	 * @param string $html HTML.
	 * @return array<int,array{url:string,element:string,attr:string}>
	 */
	public function extract( string $html ): array {
		$doc = $this->parse( $html );
		return null === $doc ? array() : $this->extract_from( $doc );
	}

	/**
	 * Parses HTML once, so the crawl can read links and page facts from the same tree.
	 *
	 * @param string $html HTML.
	 * @return \DOMDocument|null Null for blank input.
	 */
	public function parse( string $html ): ?\DOMDocument {
		// Without the DOM extension (php-xml not installed) no page can be read: nothing is found, nothing throws.
		if ( ! $this->has_dom || '' === trim( $html ) ) {
			return null;
		}
		$doc  = new \DOMDocument();
		$prev = libxml_use_internal_errors( true );
		$doc->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		return $doc;
	}

	/**
	 * URLs with the element and attribute they came from, read from a parsed document (see parse()).
	 *
	 * @param \DOMDocument $doc Parsed HTML.
	 * @return array<int,array{url:string,element:string,attr:string}>
	 */
	public function extract_from( \DOMDocument $doc ): array {
		$out = array();
		foreach ( $doc->getElementsByTagName( '*' ) as $el ) {
			/** @var \DOMElement $el */
			$tag = strtolower( $el->tagName ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
			switch ( $tag ) {
				case 'a':
					$before = count( $out );
					$this->attr( $out, $el, 'href', 'a' );
					// rel="nofollow": the crawl checks the link and does not follow it (see LinksScanner::record()).
					if ( count( $out ) > $before && $el->hasAttribute( 'rel' ) && preg_match( '/(^|\s)nofollow(\s|$)/i', $el->getAttribute( 'rel' ) ) ) {
						$out[ $before ]['nofollow'] = true;
					}
					break;
				case 'img':
					$this->attr( $out, $el, 'src', 'img' );
					$this->srcset( $out, $el, 'img' );
					$this->lazy( $out, $el, 'img' );
					break;
				case 'source':
					// In a video or audio element it is that media file; in a picture element, an image.
					$parent = $el->parentNode instanceof \DOMElement ? strtolower( $el->parentNode->tagName ) : ''; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
					$label  = in_array( $parent, array( 'video', 'audio' ), true ) ? $parent : 'img';
					$this->srcset( $out, $el, $label );
					$this->attr( $out, $el, 'src', $label );
					$this->lazy( $out, $el, $label );
					break;
				case 'video':
					$this->attr( $out, $el, 'src', 'video' );
					$this->attr( $out, $el, 'poster', 'video' );
					$this->lazy( $out, $el, 'video' );
					break;
				case 'audio':
					$this->attr( $out, $el, 'src', 'audio' );
					break;
				case 'script':
					$this->attr( $out, $el, 'src', 'script' );
					break;
				case 'iframe':
					$this->attr( $out, $el, 'src', 'iframe' );
					$this->lazy( $out, $el, 'iframe' );
					break;
				case 'link':
					$rel = strtolower( $el->getAttribute( 'rel' ) );
					if ( preg_match( '/\b(stylesheet|icon|preload)\b/', $rel ) ) {
						$this->attr( $out, $el, 'href', 'link' );
					}
					break;
				case 'style':
					$this->css_urls( $out, $el->textContent ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
					break;
			}
			if ( 'style' !== $tag && $el->hasAttribute( 'style' ) ) {
				$this->css_urls( $out, $el->getAttribute( 'style' ) );
			}
		}
		return $out;
	}

	/**
	 * Whether the page's robots meta tells crawlers not to follow its links (`nofollow`, or `none`).
	 *
	 * @param \DOMDocument $doc Parsed HTML.
	 */
	public static function robots_nofollow( \DOMDocument $doc ): bool {
		foreach ( $doc->getElementsByTagName( 'meta' ) as $meta ) {
			/** @var \DOMElement $meta */
			if ( 'robots' === strtolower( trim( $meta->getAttribute( 'name' ) ) ) && preg_match( '/(^|[\s,])(nofollow|none)([\s,]|$)/i', $meta->getAttribute( 'content' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Adds an attribute value.
	 *
	 * @param array<int,array{url:string,element:string,attr:string}> $out     Output.
	 * @param \DOMElement                                             $el      Element.
	 * @param string                                                  $attr    Attribute.
	 * @param string                                                  $element Element label.
	 */
	private function attr( array &$out, \DOMElement $el, string $attr, string $element ): void {
		if ( ! $el->hasAttribute( $attr ) ) {
			return;
		}
		$v = trim( $el->getAttribute( $attr ) );
		if ( '' !== $v ) {
			$out[] = array(
				'url'     => $v,
				'element' => $element,
				'attr'    => $attr,
			);
		}
	}

	/**
	 * Adds each srcset candidate URL.
	 *
	 * @param array<int,array{url:string,element:string,attr:string}> $out     Output.
	 * @param \DOMElement                                             $el      Element.
	 * @param string                                                  $element Element label.
	 * @param string                                                  $attr    Attribute holding the srcset.
	 */
	private function srcset( array &$out, \DOMElement $el, string $element, string $attr = 'srcset' ): void {
		if ( ! $el->hasAttribute( $attr ) ) {
			return;
		}
		foreach ( self::srcset_urls( $el->getAttribute( $attr ) ) as $url ) {
			$out[] = array(
				'url'     => $url,
				'element' => $element,
				'attr'    => $attr,
			);
		}
	}

	/**
	 * The URLs of a srcset value, read the way browsers read it: a URL is a run of non-space characters, a
	 * comma right after it ends it, and descriptors run to the next comma. "a.jpg 1x,b.jpg 2x" and
	 * "a.jpg 1x, b.jpg 2x" give the same two URLs.
	 *
	 * @param string $value srcset value.
	 * @return string[]
	 */
	public static function srcset_urls( string $value ): array {
		return array_column( self::srcset_candidates( $value ), 'url' );
	}

	/**
	 * The candidates of a srcset value, read as srcset_urls() reads them: each one's URL and its text (the URL
	 * and its descriptors, trimmed).
	 *
	 * @param string $value srcset value.
	 * @return array<int,array{url:string,text:string}>
	 */
	public static function srcset_candidates( string $value ): array {
		$out = array();
		$len = strlen( $value );
		$i   = 0;
		while ( $i < $len ) {
			while ( $i < $len && ( ctype_space( $value[ $i ] ) || ',' === $value[ $i ] ) ) {
				++$i;
			}
			if ( $i >= $len ) {
				break;
			}
			$start = $i;
			while ( $i < $len && ! ctype_space( $value[ $i ] ) ) {
				++$i;
			}
			$url = substr( $value, $start, $i - $start );
			if ( ',' === substr( $url, -1 ) ) {
				$url = rtrim( $url, ',' ); // No descriptors: the comma ends this candidate.
			} else {
				// Skip the descriptors up to the comma that ends the candidate (none inside parentheses).
				$depth = 0;
				while ( $i < $len && ( ',' !== $value[ $i ] || $depth > 0 ) ) {
					$depth += '(' === $value[ $i ] ? 1 : ( ')' === $value[ $i ] ? -1 : 0 );
					++$i;
				}
			}
			if ( '' !== $url ) {
				$text  = ',' === substr( $value, $start + strlen( $url ), 1 ) ? $url : trim( substr( $value, $start, $i - $start ) );
				$out[] = array(
					'url'  => $url,
					'text' => $text,
				);
			}
		}
		return $out;
	}

	/**
	 * Adds the addresses lazy-load scripts keep until the element scrolls into view.
	 *
	 * @param array<int,array{url:string,element:string,attr:string}> $out     Output.
	 * @param \DOMElement                                             $el      Element.
	 * @param string                                                  $element Element label.
	 */
	private function lazy( array &$out, \DOMElement $el, string $element ): void {
		foreach ( array( 'data-src', 'data-lazy-src' ) as $attr ) {
			$this->attr( $out, $el, $attr, $element );
		}
		foreach ( array( 'data-srcset', 'data-lazy-srcset' ) as $attr ) {
			$this->srcset( $out, $el, $element, $attr );
		}
	}

	/**
	 * Adds url(...) references from CSS text.
	 *
	 * @param array<int,array{url:string,element:string,attr:string}> $out Output.
	 * @param string                                                  $css CSS.
	 */
	private function css_urls( array &$out, string $css ): void {
		if ( ! preg_match_all( '/url\(\s*([\'"]?)([^\'")]+)\1\s*\)/i', $css, $m ) ) {
			return;
		}
		foreach ( $m[2] as $url ) {
			$url = trim( $url );
			if ( '' !== $url && 0 !== stripos( $url, 'data:' ) ) {
				$out[] = array(
					'url'     => $url,
					'element' => 'style',
					'attr'    => 'style',
				);
			}
		}
	}
}
