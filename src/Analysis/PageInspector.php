<?php
/**
 * Reads page facts and unlabelled controls from a parsed page.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

/**
 * Reads, in one walk of a parsed page: its title, language, robots noindex, canonical address and post id,
 * and the links, buttons and form fields that have no name a screen reader can announce. No WordPress calls.
 *
 * A control counts as unnamed only when the HTML proves it: anything that gives it a name in browsers (text,
 * an ARIA label, a title, an image's alt text, an SVG title, a placeholder) clears it, and controls a visitor
 * cannot reach (hidden, aria-hidden, inert, display:none, tabindex -1, inside noscript or template) are
 * skipped.
 */
class PageInspector {
	/** Rules about single elements on a page. */
	const ELEMENT_RULES = array( 'link-no-text', 'button-no-text', 'field-no-label' );
	/** Characters kept of an element's opening tag. */
	const SAMPLE_CHARS = 200;
	/** Input types that are not form fields to label. */
	const NOT_FIELDS = array( 'hidden', 'submit', 'button', 'reset', 'image' );
	/** Containers whose content is never shown as part of the page. */
	const INERT_TAGS = array( 'noscript', 'template', 'script', 'style' );

	/** @var array<string,\DOMElement>|null Elements by id, built on first use per page. */
	private $ids = null;
	/** @var array<string,bool>|null Ids that a label names in its for attribute, built on first use per page. */
	private $label_for = null;
	/** @var \DOMDocument|null Page being inspected. */
	private $doc = null;

	/**
	 * Facts and faults of a page.
	 *
	 * @param \DOMDocument $doc Parsed page (HtmlExtractor::parse()).
	 * @return array{title:string, lang:string, noindex:bool, canonical:string, post_id:int, faults:array<int,array{rule:string, signature:string, sample:string, name:string, template_id:int, node_id:string, widget:string}>}
	 */
	public function inspect( \DOMDocument $doc ): array {
		$this->doc       = $doc;
		$this->ids       = null;
		$this->label_for = null;
		$out             = array(
			'title'     => '',
			'lang'      => '',
			'noindex'   => false,
			'canonical' => '',
			'post_id'   => 0,
			'faults'    => array(),
		);
		$seen            = array();
		$title           = false;
		$canonical       = false;
		$html            = false;
		$body            = false;
		foreach ( $doc->getElementsByTagName( '*' ) as $el ) {
			if ( ! $el instanceof \DOMElement ) {
				continue;
			}
			$tag  = strtolower( $el->tagName ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
			$rule = '';
			switch ( $tag ) {
				case 'html':
					if ( ! $html ) {
						$html        = true;
						$lang        = trim( $el->getAttribute( 'lang' ) );
						$out['lang'] = '' !== $lang ? $lang : trim( $el->getAttribute( 'xml:lang' ) );
					}
					break;
				case 'title':
					if ( ! $title && ! $this->inside( $el, array( 'svg' ) ) ) {
						$title        = true;
						$out['title'] = self::collapse( $el->textContent ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
					}
					break;
				case 'meta':
					if ( in_array( strtolower( trim( $el->getAttribute( 'name' ) ) ), array( 'robots', 'googlebot' ), true ) && self::noindex( $el->getAttribute( 'content' ) ) && ! $this->inside( $el, self::INERT_TAGS ) ) {
						$out['noindex'] = true;
					}
					break;
				case 'link':
					if ( ! $canonical && in_array( 'canonical', self::tokens( $el->getAttribute( 'rel' ) ), true ) ) {
						$canonical        = true;
						$out['canonical'] = trim( $el->getAttribute( 'href' ) );
					}
					break;
				case 'body':
					if ( ! $body ) {
						$body           = true;
						$out['post_id'] = self::post_id( $el->getAttribute( 'class' ) );
					}
					break;
				case 'a':
					if ( $el->hasAttribute( 'href' ) && ! $this->has_name( $el ) ) {
						$rule = 'link-no-text';
					}
					break;
				case 'button':
					if ( ! $this->has_name( $el ) ) {
						$rule = 'button-no-text';
					}
					break;
				case 'input':
					$rule = $this->input_rule( $el );
					break;
				case 'select':
				case 'textarea':
					if ( ! $this->labelled( $el ) ) {
						$rule = 'field-no-label';
					}
					break;
			}
			if ( '' === $rule || $this->unreachable( $el ) ) {
				continue;
			}
			$origin    = $this->origin( $el );
			$signature = $this->signature( $el, $tag, $origin );
			if ( isset( $seen[ $rule . '|' . $signature ] ) ) {
				continue;
			}
			$seen[ $rule . '|' . $signature ] = true;
			$out['faults'][]                  = array(
				'rule'        => $rule,
				'signature'   => $signature,
				'sample'      => self::sample( $el, $tag ),
				'name'        => 'field-no-label' === $rule ? trim( $el->getAttribute( 'name' ) ) : '',
				'template_id' => $origin['template_id'],
				'node_id'     => $origin['node_id'],
				'widget'      => $origin['widget'],
			);
		}
		$this->doc       = null;
		$this->ids       = null;
		$this->label_for = null;
		return $out;
	}

	/**
	 * Where an element comes from in Elementor: the template (or page) that renders it, the element's node id
	 * and its widget type. All empty when no Elementor document wraps the element.
	 *
	 * @param \DOMElement $el Element.
	 * @return array{template_id:int, node_id:string, widget:string}
	 */
	public function origin( \DOMElement $el ): array {
		$template = 0;
		$node     = '';
		$widget   = '';
		$found    = false;
		for ( $n = $el; $n instanceof \DOMElement; $n = $n->parentNode ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
			if ( ! $found && in_array( 'elementor-element', self::tokens( $n->getAttribute( 'class' ) ), true ) ) {
				$found  = true;
				$node   = trim( $n->getAttribute( 'data-id' ) );
				$widget = (string) preg_replace( '/\..*$/', '', trim( $n->getAttribute( 'data-widget_type' ) ) );
			}
			if ( $n->hasAttribute( 'data-elementor-type' ) ) {
				$template = (int) $n->getAttribute( 'data-elementor-id' );
				break;
			}
		}
		if ( $template <= 0 ) {
			return array(
				'template_id' => 0,
				'node_id'     => '',
				'widget'      => '',
			);
		}
		return array(
			'template_id' => $template,
			'node_id'     => $node,
			'widget'      => $widget,
		);
	}

	/**
	 * A title as compared between pages: trimmed, whitespace collapsed, lower case.
	 *
	 * Without the mbstring extension only ASCII letters are lowered (WordPress has no mb_strtolower() of its own):
	 * two titles that differ in the case of another letter are then not the same title.
	 *
	 * @param string    $title Title.
	 * @param bool|null $mb    Whether to use mbstring; null uses it when it exists (a test seam).
	 */
	public static function normalize_title( string $title, ?bool $mb = null ): string {
		$title = self::collapse( $title );
		return ( $mb ?? function_exists( 'mb_strtolower' ) ) ? mb_strtolower( $title, 'UTF-8' ) : strtolower( $title );
	}

	/**
	 * Text trimmed with runs of whitespace collapsed to one space.
	 *
	 * @param string $text Text.
	 */
	private static function collapse( string $text ): string {
		$out = preg_replace( '/[\s\x{00A0}]+/u', ' ', $text );
		if ( null === $out ) {
			$out = (string) preg_replace( '/\s+/', ' ', $text );
		}
		return trim( $out );
	}

	/**
	 * Whether text has anything a screen reader would read (not only spaces).
	 *
	 * @param string $text Text.
	 */
	private static function has_text( string $text ): bool {
		return '' !== self::collapse( $text );
	}

	/**
	 * Space-separated tokens of an attribute, lower case.
	 *
	 * @param string $value Attribute value.
	 * @return string[]
	 */
	private static function tokens( string $value ): array {
		return self::split( strtolower( $value ) );
	}

	/**
	 * Whitespace-separated parts of a value, without empty ones.
	 *
	 * @param string $value Value.
	 * @return string[]
	 */
	private static function split( string $value ): array {
		$parts = preg_split( '/\s+/', trim( $value ) );
		return array_values(
			array_filter(
				false === $parts ? array() : $parts,
				static function ( string $part ): bool {
					return '' !== $part;
				}
			)
		);
	}

	/**
	 * Whether a robots meta content asks not to be listed: a whole comma-separated token noindex or none.
	 *
	 * @param string $content Meta content.
	 */
	private static function noindex( string $content ): bool {
		foreach ( explode( ',', strtolower( $content ) ) as $token ) {
			if ( in_array( trim( $token ), array( 'noindex', 'none' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The post id WordPress prints in the body class of a singular page, or 0.
	 *
	 * @param string $classes Body class attribute.
	 */
	private static function post_id( string $classes ): int {
		return preg_match( '/(?:^|\s)(?:postid|page-id)-(\d+)(?:\s|$)/', $classes, $m ) ? (int) $m[1] : 0;
	}

	/**
	 * The rule an input breaks, or ''.
	 *
	 * @param \DOMElement $el Input.
	 */
	private function input_rule( \DOMElement $el ): string {
		$type = strtolower( trim( $el->getAttribute( 'type' ) ) );
		if ( 'button' === $type ) {
			return self::has_text( $el->getAttribute( 'value' ) ) || $this->named_by_attributes( $el ) ? '' : 'button-no-text';
		}
		if ( 'image' === $type ) {
			return self::has_text( $el->getAttribute( 'alt' ) ) || $this->named_by_attributes( $el ) ? '' : 'button-no-text';
		}
		if ( in_array( $type, self::NOT_FIELDS, true ) ) {
			// Submit and reset inputs without a value are named "Submit" and "Reset" by the browser.
			return '';
		}
		return $this->labelled( $el ) ? '' : 'field-no-label';
	}

	/**
	 * Whether a link or button has a name: its own ARIA label or title, or content a screen reader reads.
	 *
	 * @param \DOMElement $el Element.
	 */
	private function has_name( \DOMElement $el ): bool {
		return $this->named_by_attributes( $el ) || $this->content_named( $el );
	}

	/**
	 * Whether an element is named by aria-label, an aria-labelledby that points at text, or title.
	 *
	 * @param \DOMElement $el Element.
	 */
	private function named_by_attributes( \DOMElement $el ): bool {
		if ( self::has_text( $el->getAttribute( 'aria-label' ) ) || self::has_text( $el->getAttribute( 'title' ) ) ) {
			return true;
		}
		$ref = trim( $el->getAttribute( 'aria-labelledby' ) );
		if ( '' === $ref ) {
			return false;
		}
		$ids = $this->ids();
		foreach ( self::split( $ref ) as $id ) {
			$target = $ids[ $id ] ?? null;
			if ( null !== $target && ( self::has_text( $target->textContent ) || self::has_text( $target->getAttribute( 'aria-label' ) ) ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the content of an element gives it a name: text outside aria-hidden or hidden parts, an image's
	 * alt text (or its title when it has no alt), an SVG title, or a child's ARIA label.
	 *
	 * @param \DOMNode $node Element.
	 */
	private function content_named( \DOMNode $node ): bool {
		foreach ( $node->childNodes as $child ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
			if ( $child instanceof \DOMText ) {
				if ( self::has_text( $child->data ) ) {
					return true;
				}
				continue;
			}
			if ( ! $child instanceof \DOMElement || $this->hidden_here( $child ) ) {
				continue;
			}
			$tag = strtolower( $child->tagName ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
			if ( in_array( $tag, self::INERT_TAGS, true ) ) {
				continue;
			}
			if ( $this->named_by_attributes( $child ) ) {
				return true;
			}
			if ( 'img' === $tag || 'area' === $tag ) {
				if ( $child->hasAttribute( 'alt' ) ? self::has_text( $child->getAttribute( 'alt' ) ) : self::has_text( $child->getAttribute( 'title' ) ) ) {
					return true;
				}
				continue;
			}
			if ( 'input' === $tag && 'image' === strtolower( trim( $child->getAttribute( 'type' ) ) ) && self::has_text( $child->getAttribute( 'alt' ) ) ) {
				return true;
			}
			if ( $this->content_named( $child ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a form field has a label: a label for its id, a wrapping label, an ARIA label, a title, or a
	 * placeholder (browsers announce it when nothing else names the field).
	 *
	 * @param \DOMElement $el Field.
	 */
	private function labelled( \DOMElement $el ): bool {
		if ( $this->named_by_attributes( $el ) || self::has_text( $el->getAttribute( 'placeholder' ) ) || $this->inside( $el, array( 'label' ) ) ) {
			return true;
		}
		$id = trim( $el->getAttribute( 'id' ) );
		if ( '' === $id ) {
			return false;
		}
		if ( null === $this->label_for ) {
			$this->label_for = array();
			if ( null !== $this->doc ) {
				foreach ( $this->doc->getElementsByTagName( 'label' ) as $label ) {
					if ( $label instanceof \DOMElement ) {
						$this->label_for[ trim( $label->getAttribute( 'for' ) ) ] = true;
					}
				}
			}
		}
		return isset( $this->label_for[ $id ] );
	}

	/**
	 * Elements by id, built once per page on first use. The first element with an id wins, as in browsers.
	 *
	 * @return array<string,\DOMElement>
	 */
	private function ids(): array {
		if ( null === $this->ids ) {
			$this->ids = array();
			if ( null !== $this->doc ) {
				foreach ( $this->doc->getElementsByTagName( '*' ) as $el ) {
					if ( $el instanceof \DOMElement && $el->hasAttribute( 'id' ) ) {
						$id = $el->getAttribute( 'id' );
						if ( ! isset( $this->ids[ $id ] ) ) {
							$this->ids[ $id ] = $el;
						}
					}
				}
			}
		}
		return $this->ids;
	}

	/**
	 * Whether an element is itself hidden from visitors and screen readers: the hidden or inert attribute,
	 * aria-hidden="true", or an inline display:none or visibility:hidden.
	 *
	 * @param \DOMElement $el Element.
	 */
	private function hidden_here( \DOMElement $el ): bool {
		if ( $el->hasAttribute( 'hidden' ) || $el->hasAttribute( 'inert' ) || 'true' === strtolower( trim( $el->getAttribute( 'aria-hidden' ) ) ) ) {
			return true;
		}
		$style = $el->getAttribute( 'style' );
		return '' !== $style && 1 === preg_match( '/(?:^|;)\s*(?:display\s*:\s*none|visibility\s*:\s*hidden)\b/i', $style );
	}

	/**
	 * Whether a control is out of reach: taken out of the tab order with tabindex -1, or hidden itself or by
	 * an ancestor, or inside noscript or template.
	 *
	 * @param \DOMElement $el Control.
	 */
	private function unreachable( \DOMElement $el ): bool {
		if ( '-1' === trim( $el->getAttribute( 'tabindex' ) ) ) {
			return true;
		}
		for ( $n = $el; $n instanceof \DOMElement; $n = $n->parentNode ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
			if ( $this->hidden_here( $n ) || in_array( strtolower( $n->tagName ), self::INERT_TAGS, true ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether an element has an ancestor with one of the tags.
	 *
	 * @param \DOMElement $el   Element.
	 * @param string[]    $tags Lower case tag names.
	 */
	private function inside( \DOMElement $el, array $tags ): bool {
		for ( $n = $el->parentNode; $n instanceof \DOMElement; $n = $n->parentNode ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
			if ( in_array( strtolower( $n->tagName ), $tags, true ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
				return true;
			}
		}
		return false;
	}

	/**
	 * What makes a fault the same fault on every page: the Elementor template and node when there is one,
	 * else the tag, type, sorted classes, name and, for links, the host the link points at. Never the id
	 * (often made per render) or the link's path and query (they differ per post on archives and share links).
	 *
	 * @param \DOMElement                                         $el     Element.
	 * @param string                                              $tag    Lower case tag.
	 * @param array{template_id:int, node_id:string, widget:string} $origin Elementor origin.
	 */
	private function signature( \DOMElement $el, string $tag, array $origin ): string {
		$classes = array_values( array_unique( self::split( $el->getAttribute( 'class' ) ) ) );
		sort( $classes, SORT_STRING );
		$host  = 'a' === $tag ? strtolower( (string) parse_url( trim( $el->getAttribute( 'href' ) ), PHP_URL_HOST ) ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- no WordPress calls here, like HtmlExtractor.
		$plain = implode( '|', array( $tag, strtolower( trim( $el->getAttribute( 'type' ) ) ), implode( ' ', $classes ), trim( $el->getAttribute( 'name' ) ), $host ) );
		if ( $origin['template_id'] > 0 ) {
			return 'elementor:' . $origin['template_id'] . ':' . ( '' !== $origin['node_id'] ? $origin['node_id'] : $plain );
		}
		return $plain;
	}

	/**
	 * The element's opening tag as HTML, cut to SAMPLE_CHARS characters.
	 *
	 * @param \DOMElement $el  Element.
	 * @param string      $tag Lower case tag.
	 */
	private static function sample( \DOMElement $el, string $tag ): string {
		$html = '<' . $tag;
		foreach ( $el->attributes as $attr ) {
			if ( $attr instanceof \DOMAttr ) {
				$html .= ' ' . $attr->name . '="' . htmlspecialchars( $attr->value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) . '"';
			}
		}
		return mb_substr( $html . '>', 0, self::SAMPLE_CHARS, 'UTF-8' );
	}
}
