<?php
/**
 * Removes references to one address from a stored value.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

/**
 * Takes every reference to one missing address out of a value WordPress stores, and leaves the rest byte for byte.
 *
 * - HTML: an `<img>`, `<source>`, `<video>`, `<audio>`, `<script>`, `<link>`, `<iframe>` or `<embed>` that loads the
 *   address goes; when the address is only one srcset candidate, just that candidate goes. A link to the address is
 *   unwrapped (its text stays). A link, `<figure>` or `<picture>` left holding nothing but removed media goes too.
 * - Block markup: a core file block of the address goes whole, comments included, as does an image, video or
 *   audio block with no caption. One with a caption becomes a paragraph holding the caption. A cover block keeps
 *   its content and settings and loses only its background of the address.
 * - A value that is the whole address becomes an empty string.
 * - Elementor data: a widget that is nothing but its media (image, hosted video) leaves its parent; a gallery item
 *   of the address leaves its list; any other setting of the address (an image box's image, a link, a
 *   background) is emptied, so the widget and its text stay.
 * - Serialized data and JSON are walked at any depth with the same rules. Serialized data is read without
 *   classes, and a value holding an object is left exactly as it is.
 *
 * Plain class: no WordPress calls.
 */
final class ReferenceRemover {
	/** Nesting depth of serialized or JSON strings inside each other that is still followed. */
	const MAX_DEPTH = 8;

	/** Core blocks that are about one file: they lose that file when it is the address. */
	const BLOCKS = array( 'image', 'cover', 'file', 'video', 'audio' );

	/** Core blocks whose caption stays, as a paragraph, when their file goes. */
	const CAPTIONED = array( 'image', 'video', 'audio' );

	/** Cover block attributes that describe its background file. */
	const COVER_ATTRS = array( 'url', 'id', 'backgroundType' );

	/** Media and Text block attributes that describe its file, and the link around it. */
	const MEDIA_TEXT_ATTRS = array( 'mediaId', 'mediaLink', 'mediaType', 'mediaUrl', 'mediaAlt', 'mediaSizeSlug', 'href', 'linkDestination', 'linkTarget', 'linkClass', 'rel' );

	/**
	 * Elementor widgets that are nothing but their media: the widget leaves the page when that is the address.
	 * Widgets with text of their own (image box, call to action, flip box) keep it and only lose the media.
	 */
	const MAIN_MEDIA = array(
		'image' => array( 'image' ),
		'video' => array( 'hosted_url', 'external_url' ),
	);

	/** Stands in for a removed element while its wrappers are checked; never left in the output. */
	const MARK = "\x00strata-removed\x00";

	/** @var UrlNormalizer */
	private $normalizer;
	/** @var string */
	private $base;
	/** @var string|null */
	private $target;

	/**
	 * @param string $url  Address whose references go.
	 * @param string $base Address relative references resolve against.
	 * @param string $home Site home URL.
	 */
	public function __construct( string $url, string $base, string $home ) {
		$this->normalizer = new UrlNormalizer( $home );
		$this->base       = $base;
		$this->target     = $this->normalizer->normalize( $url, $base );
	}

	/**
	 * The value with every reference removed, of the same PHP type. Unchanged values come back identical.
	 *
	 * @param mixed $value     Stored value.
	 * @param bool  $elementor Whether the value is Elementor data (_elementor_data).
	 * @return mixed
	 */
	public function remove( $value, bool $elementor = false ) {
		if ( null === $this->target ) {
			return $value;
		}
		if ( $elementor && is_string( $value ) ) {
			$out = $this->elementor( $value );
			if ( null !== $out ) {
				return $out;
			}
		}
		return $this->walk( $value, 0 );
	}

	/**
	 * Whether the value holds a reference that remove() would take out.
	 *
	 * @param mixed $value     Stored value.
	 * @param bool  $elementor Whether the value is Elementor data.
	 */
	public function touches( $value, bool $elementor = false ): bool {
		return $this->remove( $value, $elementor ) !== $value;
	}

	/**
	 * Strings and arrays are walked; numbers, booleans, null and objects pass through.
	 *
	 * @param mixed $value Value.
	 * @param int   $depth Nesting depth.
	 * @return mixed
	 */
	private function walk( $value, int $depth ) {
		if ( is_string( $value ) ) {
			return $this->string( $value, $depth );
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $k => $v ) {
				$value[ $k ] = $this->walk( $v, $depth );
			}
		}
		return $value;
	}

	/**
	 * One string: serialized data, JSON, the whole address, or HTML.
	 *
	 * @param string $s     String.
	 * @param int    $depth Nesting depth.
	 */
	private function string( string $s, int $depth ): string {
		if ( '' === $s ) {
			return $s;
		}
		if ( $depth < self::MAX_DEPTH && self::is_serialized( $s ) ) {
			return $this->serialized( $s, $depth );
		}
		if ( $depth < self::MAX_DEPTH && preg_match( '/^\s*[\[{]/', $s ) ) {
			$json = $this->json( $s, $depth );
			if ( null !== $json ) {
				return $json;
			}
		}
		if ( $this->is_address( $s ) ) {
			return '';
		}
		if ( false === strpos( $s, '<' ) ) {
			return $s;
		}
		return $this->html( $s );
	}

	/**
	 * Whether a whole string is written as the address: absolute, protocol relative or root relative, followed by
	 * nothing but a fragment. A bare word is a slug or a label even when it would resolve to the address, and a
	 * value that goes on after a `#` is content that starts with a link.
	 *
	 * @param string $s String.
	 */
	private function is_address( string $s ): bool {
		$t = trim( $s );
		return '' !== $t && ( '/' === $t[0] || 1 === preg_match( '#^https?://#i', $t ) ) && UrlNormalizer::ends_in_a_fragment_only( $t ) && $this->same( $t );
	}

	/**
	 * Whether a raw address points at the address being removed.
	 *
	 * @param string $raw Raw address, HTML entities allowed.
	 */
	private function same( string $raw ): bool {
		$n = $this->normalizer->normalize( $raw, $this->base );
		return null !== $n && $n === $this->target;
	}

	/**
	 * HTML and block markup with the references removed.
	 *
	 * @param string $html Markup.
	 */
	public function html( string $html ): string {
		if ( null === $this->target ) {
			return $html;
		}
		$s = $html;
		if ( false !== strpos( $s, '<!-- wp:' ) ) {
			$s = $this->blocks( $s );
		}
		if ( false === strpos( $s, '<' ) ) {
			return $s;
		}
		$s = $this->sources( $s );
		$s = $this->images( $s );
		$s = $this->loaders( $s );
		$s = $this->media( $s );
		$s = $this->links( $s );
		$s = $this->wrappers( $s );
		return false === strpos( $s, self::MARK ) ? $s : str_replace( self::MARK, '', $s );
	}

	/** Pattern for one opening tag with its attributes, quoted values may hold `>`. */
	private static function tag( string $names ): string {
		return '/<(' . $names . ')\b((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>/i';
	}

	/**
	 * Value of one attribute in a tag's attribute text, or null when it has none.
	 *
	 * @param string $attrs Attribute text.
	 * @param string $name  Attribute name.
	 */
	private static function attr( string $attrs, string $name ): ?string {
		if ( ! preg_match( '/(?<![\w:-])' . preg_quote( $name, '/' ) . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i', $attrs, $m ) ) {
			return null;
		}
		return $m[3] ?? ( '' !== ( $m[2] ?? '' ) ? $m[2] : $m[1] );
	}

	/**
	 * Attribute text with one attribute changed, or removed when $value is null.
	 *
	 * @param string      $attrs Attribute text.
	 * @param string      $name  Attribute name.
	 * @param string|null $value New raw value.
	 */
	private static function set_attr( string $attrs, string $name, ?string $value ): string {
		return (string) preg_replace_callback(
			'/(\s*)(?<![\w:-])(' . preg_quote( $name, '/' ) . ')(\s*=\s*)(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i',
			static function ( $m ) use ( $value ) {
				if ( null === $value ) {
					return '';
				}
				$quote = '' !== ( $m[5] ?? '' ) ? "'" : '"';
				return $m[1] . $m[2] . $m[3] . $quote . $value . $quote;
			},
			$attrs,
			1
		);
	}

	/**
	 * A srcset without the candidates of the address, or null when none of them is the address.
	 *
	 * @param string $srcset Raw srcset value.
	 */
	private function drop_candidates( string $srcset ): ?string {
		$parts = HtmlExtractor::srcset_candidates( $srcset );
		$kept  = array();
		foreach ( $parts as $part ) {
			if ( $this->same( $part['url'] ) ) {
				continue;
			}
			$kept[] = $part['text'];
		}
		return count( $kept ) === count( $parts ) ? null : implode( ', ', $kept );
	}

	/**
	 * `<source>` tags: one that loads the address goes; a srcset loses that candidate, and the tag goes when
	 * nothing is left.
	 *
	 * @param string $s Markup.
	 */
	private function sources( string $s ): string {
		if ( false === stripos( $s, '<source' ) ) {
			return $s;
		}
		return (string) preg_replace_callback(
			self::tag( 'source' ),
			function ( $m ) {
				$src = self::attr( $m[2], 'src' );
				if ( null !== $src && $this->same( $src ) ) {
					return self::MARK;
				}
				$srcset = self::attr( $m[2], 'srcset' );
				$kept   = null === $srcset ? null : $this->drop_candidates( $srcset );
				if ( null === $kept ) {
					return $m[0];
				}
				return '' === $kept && null === $src ? self::MARK : '<' . $m[1] . self::set_attr( $m[2], 'srcset', '' === $kept ? null : $kept ) . '>';
			},
			$s
		);
	}

	/**
	 * `<img>` tags: one whose src is the address goes; a srcset loses that candidate.
	 *
	 * @param string $s Markup.
	 */
	private function images( string $s ): string {
		if ( false === stripos( $s, '<img' ) ) {
			return $s;
		}
		return (string) preg_replace_callback(
			self::tag( 'img' ),
			function ( $m ) {
				$src = self::attr( $m[2], 'src' );
				if ( null !== $src && $this->same( $src ) ) {
					return self::MARK;
				}
				$srcset = self::attr( $m[2], 'srcset' );
				$kept   = null === $srcset ? null : $this->drop_candidates( $srcset );
				if ( null === $kept ) {
					return $m[0];
				}
				return '' === $kept && null === $src ? self::MARK : '<' . $m[1] . self::set_attr( $m[2], 'srcset', '' === $kept ? null : $kept ) . '>';
			},
			$s
		);
	}

	/**
	 * Scripts, stylesheets, frames and embeds that load the address.
	 *
	 * @param string $s Markup.
	 */
	private function loaders( string $s ): string {
		if ( ! preg_match( '/<(script|link|iframe|embed)\b/i', $s ) ) {
			return $s;
		}
		$s = (string) preg_replace_callback(
			'/<(script|iframe)\b((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>(.*?)<\/\1\s*>/is',
			function ( $m ) {
				$src = self::attr( $m[2], 'src' );
				return null !== $src && $this->same( $src ) ? self::MARK : $m[0];
			},
			$s
		);
		return (string) preg_replace_callback(
			self::tag( 'link|embed' ),
			function ( $m ) {
				$name = 0 === strcasecmp( $m[1], 'link' ) ? 'href' : 'src';
				$src  = self::attr( $m[2], $name );
				return null !== $src && $this->same( $src ) ? self::MARK : $m[0];
			},
			$s
		);
	}

	/**
	 * `<video>` and `<audio>`: one that plays the address goes whole, as does one left with no source at all.
	 * A poster of the address is dropped.
	 *
	 * @param string $s Markup.
	 */
	private function media( string $s ): string {
		if ( ! preg_match( '/<(video|audio)\b/i', $s ) ) {
			return $s;
		}
		return (string) preg_replace_callback(
			'/<(video|audio)\b((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>(.*?)<\/\1\s*>/is',
			function ( $m ) {
				$src = self::attr( $m[2], 'src' );
				if ( null !== $src && $this->same( $src ) ) {
					return self::MARK;
				}
				if ( null === $src && false !== strpos( $m[3], self::MARK ) && false === stripos( $m[3], '<source' ) ) {
					return self::MARK;
				}
				$poster = self::attr( $m[2], 'poster' );
				if ( null !== $poster && $this->same( $poster ) ) {
					return '<' . $m[1] . self::set_attr( $m[2], 'poster', null ) . '>' . $m[3] . '</' . $m[1] . '>';
				}
				return $m[0];
			},
			$s
		);
	}

	/**
	 * Links to the address lose the link and keep their content.
	 *
	 * @param string $s Markup.
	 */
	private function links( string $s ): string {
		if ( false === stripos( $s, '<a' ) ) {
			return $s;
		}
		return (string) preg_replace_callback(
			'/<a\b((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>(.*?)<\/a\s*>/is',
			function ( $m ) {
				$href = self::attr( $m[1], 'href' );
				return null !== $href && $this->same( $href ) ? $m[2] : $m[0];
			},
			$s
		);
	}

	/**
	 * Links, figures and pictures that held only removed media go too.
	 *
	 * @param string $s Markup.
	 */
	private function wrappers( string $s ): string {
		if ( false === strpos( $s, self::MARK ) ) {
			return $s;
		}
		$mark = preg_quote( self::MARK, '/' );
		do {
			$before = $s;
			$s      = (string) preg_replace( '/<(a|figure|picture)\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>\s*(?:' . $mark . '\s*)+<\/\1\s*>/i', self::MARK, $s );
		} while ( $s !== $before );
		return $s;
	}

	/**
	 * Block markup without the core media blocks of the address. Each removed block takes its comments and the
	 * blank line after it.
	 *
	 * @param string $s Markup.
	 */
	private function blocks( string $s ): string {
		// The block comment grammar core's parser uses (WP_Block_Parser::next_token()).
		$re = '/<!--\s+(?P<closer>\/)?wp:(?P<namespace>[a-z][a-z0-9_-]*\/)?(?P<name>[a-z][a-z0-9_-]*)\s+(?P<attrs>{(?:(?:[^}]+|}+(?=})|(?!}\s+\/?-->).)*+)?}\s+)?(?P<void>\/)?-->/s';
		if ( ! preg_match_all( $re, $s, $tokens, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return $s;
		}
		$stack = array();
		$spans = array();
		foreach ( $tokens as $t ) {
			$ns    = (string) $t['namespace'][0];
			$name  = ( '' === $ns ? 'core/' : $ns ) . $t['name'][0];
			$start = (int) $t[0][1];
			$end   = $start + strlen( $t[0][0] );
			if ( '' !== (string) $t['closer'][0] ) {
				while ( array() !== $stack ) {
					$open = array_pop( $stack );
					if ( $open['name'] === $name ) {
						$spans[] = array_merge(
							$open,
							array(
								'end'      => $end,
								'inner_at' => (int) $open['inner'],
								'inner'    => substr( $s, (int) $open['inner'], $start - (int) $open['inner'] ),
							)
						);
						break;
					}
				}
				continue;
			}
			$open = array(
				'name'      => $name,
				'start'     => $start,
				'inner'     => $end,
				'attrs'     => isset( $t['attrs'][0] ) ? trim( (string) $t['attrs'][0] ) : '',
				'attrs_raw' => isset( $t['attrs'][0] ) ? (string) $t['attrs'][0] : '',
			);
			if ( '' !== (string) ( $t['void'][0] ?? '' ) ) {
				$spans[] = array_merge(
					$open,
					array(
						'end'      => $end,
						'inner_at' => $end,
						'inner'    => '',
					)
				);
				continue;
			}
			$stack[] = $open;
		}
		$remove = array();
		foreach ( $spans as $span ) {
			if ( $this->block_is_the_address( $span ) ) {
				$remove[] = $span;
			}
		}
		if ( array() === $remove ) {
			return $s;
		}
		// Outermost first, then from the end, so offsets stay valid.
		usort(
			$remove,
			static function ( $a, $b ) {
				return $a['start'] <=> $b['start'];
			}
		);
		$kept = array();
		$last = -1;
		foreach ( $remove as $span ) {
			if ( $span['start'] < $last ) {
				continue; // Inside a block that goes anyway.
			}
			$kept[] = $span;
			$last   = $span['end'];
		}
		foreach ( array_reverse( $kept ) as $span ) {
			$end  = $span['end'];
			$name = substr( (string) $span['name'], 5 );
			if ( 'cover' === $name ) {
				// A cover keeps its content: only its background goes, and the blocks inside are handled there.
				$s = substr( $s, 0, $span['start'] ) . $this->cover( $s, $span ) . substr( $s, $end );
				continue;
			}
			if ( 'media-text' === $name ) {
				// Media and Text keeps its text: only its file goes.
				$s = substr( $s, 0, $span['start'] ) . $this->media_text( $s, $span ) . substr( $s, $end );
				continue;
			}
			if ( 'gallery' === $name ) {
				// An old gallery keeps its other images.
				$s = substr( $s, 0, $span['start'] ) . $this->old_gallery( $s, $span ) . substr( $s, $end );
				continue;
			}
			$caption = in_array( $name, self::CAPTIONED, true ) ? self::caption( (string) $span['inner'] ) : null;
			if ( null !== $caption ) {
				$s = substr( $s, 0, $span['start'] ) . "<!-- wp:paragraph -->\n<p>" . $caption . "</p>\n<!-- /wp:paragraph -->" . substr( $s, $end );
				continue;
			}
			if ( preg_match( '/\G(?:\r?\n){1,2}/', $s, $nl, 0, $end ) ) {
				$end += strlen( $nl[0] );
			}
			$s = substr( $s, 0, $span['start'] ) . substr( $s, $end );
		}
		return $s;
	}

	/**
	 * The markup of a block's caption, or null when it has none with any text.
	 *
	 * @param string $inner Block markup.
	 */
	private static function caption( string $inner ): ?string {
		if ( ! preg_match( '/<figcaption\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>(.*?)<\/figcaption\s*>/is', $inner, $m ) ) {
			return null;
		}
		$text = trim( $m[1] );
		return '' === trim( html_entity_decode( strip_tags( $text ), ENT_QUOTES ) ) ? null : $text; // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- pure class.
	}

	/**
	 * A cover block of the address without its background: the background attributes leave the block comment,
	 * an inline background of the address and a background `<div>` left empty go (a background `<img>` or
	 * `<video>` goes in the HTML pass after this), and the blocks inside stay, cleaned the same way.
	 *
	 * @param string              $s    Whole markup.
	 * @param array<string,mixed> $span Cover block span.
	 */
	private function cover( string $s, array $span ): string {
		$start  = (int) $span['start'];
		$at     = (int) $span['inner_at'];
		$inner  = (string) $span['inner'];
		$opener = substr( $s, $start, $at - $start );
		$closer = substr( $s, $at + strlen( $inner ), (int) $span['end'] - $at - strlen( $inner ) );
		$raw    = (string) ( $span['attrs_raw'] ?? '' );
		$attrs  = '' === trim( $raw ) ? null : json_decode( trim( $raw ) );
		if ( $attrs instanceof \stdClass && isset( $attrs->url ) && is_string( $attrs->url ) && $this->same( $attrs->url ) ) {
			foreach ( self::COVER_ATTRS as $key ) {
				unset( $attrs->{$key} );
			}
			$opener = str_replace( $raw, array() === get_object_vars( $attrs ) ? '' : self::block_attrs( $attrs ) . ' ', $opener );
		}
		if ( false !== strpos( $inner, '<!-- wp:' ) ) {
			$inner = $this->blocks( $inner );
		}
		return $opener . $this->background( $inner ) . $closer;
	}

	/**
	 * Where the media figure of a Media and Text block is in the block's markup, when it shows the address:
	 * the offset and length of what is inside `<figure class="wp-block-media-text__media">`. The figure is
	 * the block's own, before or after its text (never inside the blocks that text is made of). Null when the
	 * block shows another file or none.
	 *
	 * @param string $inner The block's markup between its comments.
	 * @return array{0:int,1:int}|null
	 */
	private function media_text_figure( string $inner ): ?array {
		$first = strpos( $inner, '<!-- wp:' );
		$last  = false === $first ? false : strrpos( $inner, '<!-- /wp:' );
		$after = false === $last ? false : strpos( $inner, '-->', $last );
		// The parts of the block that are its own: all of it, or what is before and after the blocks inside.
		$parts = false === $first || false === $after
			? array( array( 0, strlen( $inner ) ) )
			: array( array( 0, $first ), array( $after + 3, strlen( $inner ) - $after - 3 ) );
		foreach ( $parts as $part ) {
			$own = substr( $inner, $part[0], $part[1] );
			if ( ! preg_match( '/<figure\b[^>]*\bwp-block-media-text__media\b[^>]*>(.*?)<\/figure\s*>/is', $own, $m, PREG_OFFSET_CAPTURE ) ) {
				continue;
			}
			if ( preg_match_all( '/<(?:img|video)\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/i', $m[1][0], $tags ) && $this->any_src( $tags[0] ) ) {
				return array( $part[0] + (int) $m[1][1], strlen( $m[1][0] ) );
			}
			return null;
		}
		return null;
	}

	/**
	 * The list items of an old gallery that show the address: each item's whole markup, with the id its image
	 * names (`data-id`), 0 when it names none.
	 *
	 * @param string $inner The gallery's markup between its comments.
	 * @return array<int, array{0:string,1:int}>
	 */
	private function old_gallery_items( string $inner ): array {
		if ( false === strpos( $inner, 'blocks-gallery-item' ) || ! preg_match_all( '/<li\b[^>]*\bblocks-gallery-item\b[^>]*>.*?<\/li\s*>/is', $inner, $items ) ) {
			return array();
		}
		$out = array();
		foreach ( $items[0] as $item ) {
			if ( preg_match_all( '/<img\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/i', $item, $tags ) && $this->any_src( $tags[0] ) ) {
				$out[] = array( $item, (int) self::attr( $tags[0][0], 'data-id' ) );
			}
		}
		return $out;
	}

	/**
	 * An old gallery without the images of the address, as the block editor accepts it: their list items go,
	 * their ids leave `ids` in the block comment, and the `columns-N` class of the figure follows the images
	 * that are left (at most 3) unless the block sets `columns` itself.
	 *
	 * @param string              $s    Whole markup.
	 * @param array<string,mixed> $span Gallery block span.
	 */
	private function old_gallery( string $s, array $span ): string {
		$start  = (int) $span['start'];
		$at     = (int) $span['inner_at'];
		$inner  = (string) $span['inner'];
		$opener = substr( $s, $start, $at - $start );
		$closer = substr( $s, $at + strlen( $inner ), (int) $span['end'] - $at - strlen( $inner ) );
		$gone   = array();
		foreach ( $this->old_gallery_items( $inner ) as $item ) {
			$inner  = str_replace( $item[0], '', $inner );
			$gone[] = $item[1];
		}
		$raw   = (string) ( $span['attrs_raw'] ?? '' );
		$attrs = '' === trim( $raw ) ? null : json_decode( trim( $raw ) );
		$fixed = $attrs instanceof \stdClass && isset( $attrs->columns );
		if ( $attrs instanceof \stdClass && isset( $attrs->ids ) && is_array( $attrs->ids ) ) {
			$attrs->ids = array_values(
				array_filter(
					$attrs->ids,
					static function ( $id ) use ( $gone ) {
						return ! in_array( (int) $id, $gone, true );
					}
				)
			);
			$opener     = str_replace( $raw, self::block_attrs( $attrs ) . ' ', $opener );
		}
		if ( ! $fixed ) {
			$left  = (int) preg_match_all( '/<li\b[^>]*\bblocks-gallery-item\b/i', $inner );
			$inner = (string) preg_replace( '/(<figure\b[^>]*\bwp-block-gallery\b[^>]*?\bcolumns-)\d+/i', '${1}' . min( 3, $left ), $inner, 1 );
		}
		return $opener . $inner . $closer;
	}

	/**
	 * A Media and Text block of the address without its file, as the block editor saves the block with no
	 * media: the figure stays and is empty, the attributes that name the file and its link leave the block
	 * comment, the wrapper keeps its classes, and the blocks inside stay, cleaned the same way. (Taking the
	 * figure out, or leaving `mediaId` behind, gives markup the editor calls invalid.)
	 *
	 * @param string              $s    Whole markup.
	 * @param array<string,mixed> $span Media and Text block span.
	 */
	private function media_text( string $s, array $span ): string {
		$start  = (int) $span['start'];
		$at     = (int) $span['inner_at'];
		$inner  = (string) $span['inner'];
		$opener = substr( $s, $start, $at - $start );
		$closer = substr( $s, $at + strlen( $inner ), (int) $span['end'] - $at - strlen( $inner ) );
		$raw    = (string) ( $span['attrs_raw'] ?? '' );
		$attrs  = '' === trim( $raw ) ? null : json_decode( trim( $raw ) );
		if ( $attrs instanceof \stdClass ) {
			foreach ( self::MEDIA_TEXT_ATTRS as $key ) {
				unset( $attrs->{$key} );
			}
			$opener = str_replace( $raw, array() === get_object_vars( $attrs ) ? '' : self::block_attrs( $attrs ) . ' ', $opener );
		}
		$figure = $this->media_text_figure( $inner );
		if ( null !== $figure ) {
			$inner = substr( $inner, 0, $figure[0] ) . substr( $inner, $figure[0] + $figure[1] );
		}
		if ( false !== strpos( $inner, '<!-- wp:' ) ) {
			$inner = $this->blocks( $inner );
		}
		return $opener . $inner . $closer;
	}

	/**
	 * Markup without inline background images of the address; a cover background `<div>` left with no
	 * background goes.
	 *
	 * @param string $s Markup.
	 */
	private function background( string $s ): string {
		if ( false === stripos( $s, 'url(' ) ) {
			return $s;
		}
		$s = (string) preg_replace_callback(
			'/background-image\s*:\s*url\(\s*([\'"]?)(.*?)\1\s*\)\s*;?/i',
			function ( $m ) {
				return $this->same( $m[2] ) ? '' : $m[0];
			},
			$s
		);
		return (string) preg_replace_callback(
			'/<div\b((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>\s*<\/div\s*>/i',
			static function ( $m ) {
				$class = (string) self::attr( $m[1], 'class' );
				$style = (string) self::attr( $m[1], 'style' );
				return false !== strpos( $class, 'wp-block-cover__image-background' ) && false === stripos( $style, 'url(' ) ? '' : $m[0];
			},
			$s
		);
	}

	/**
	 * Block attributes written the way WordPress writes them in a block comment (serialize_block_attributes()).
	 *
	 * @param \stdClass $attrs Attributes.
	 */
	public static function block_attrs( \stdClass $attrs ): string {
		$json = (string) json_encode( $attrs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- pure class.
		return str_replace(
			array( '--', '<', '>', '&', '\\"' ),
			array( '\\u002d\\u002d', '\\u003c', '\\u003e', '\\u0026', '\\u0022' ),
			$json
		);
	}

	/**
	 * Whether a core media block is about the address: its attributes or its own media tag name it.
	 *
	 * @param array<string,mixed> $span Block span: name, attrs (JSON text) and inner markup.
	 */
	private function block_is_the_address( array $span ): bool {
		$name = (string) $span['name'];
		if ( 'core/media-text' === $name ) {
			return null !== $this->media_text_figure( (string) $span['inner'] );
		}
		if ( 'core/gallery' === $name ) {
			// Only the gallery of before WordPress 5.9, which holds its images as list items. The gallery of
			// today is made of image blocks, and each of those is handled as an image block.
			return array() !== $this->old_gallery_items( (string) $span['inner'] );
		}
		if ( 0 !== strpos( $name, 'core/' ) || ! in_array( substr( $name, 5 ), self::BLOCKS, true ) ) {
			return false;
		}
		$name  = substr( $name, 5 );
		$attrs = '' === $span['attrs'] ? array() : json_decode( (string) $span['attrs'], true );
		$keys  = array(
			'image' => array( 'url' ),
			'cover' => array( 'url' ),
			'file'  => array( 'href' ),
			'video' => array( 'src' ),
			'audio' => array( 'src' ),
		);
		foreach ( $keys[ $name ] as $key ) {
			if ( is_array( $attrs ) && isset( $attrs[ $key ] ) && is_string( $attrs[ $key ] ) && $this->same( $attrs[ $key ] ) ) {
				return true;
			}
		}
		$inner = (string) $span['inner'];
		switch ( $name ) {
			case 'image':
				return $this->first_tag_is( $inner, 'img', 'src' );
			case 'cover':
				return (bool) preg_match_all( '/<(?:img|video)\b[^>]*wp-block-cover__(?:image|video)-background[^>]*>/i', $inner, $m ) && $this->any_src( $m[0] );
			case 'file':
				return $this->first_tag_is( $inner, 'a', 'href' ) || $this->first_tag_is( $inner, 'object', 'data' );
			default:
				return $this->first_tag_is( $inner, $name, 'src' );
		}
	}

	/**
	 * Whether the first tag of a kind in a block's markup has the address in an attribute.
	 *
	 * @param string $inner Markup.
	 * @param string $tag   Tag name.
	 * @param string $attr  Attribute.
	 */
	private function first_tag_is( string $inner, string $tag, string $attr ): bool {
		if ( ! preg_match( self::tag( $tag ), $inner, $m ) ) {
			return false;
		}
		$value = self::attr( $m[2], $attr );
		return null !== $value && $this->same( $value );
	}

	/**
	 * Whether any of these tags has the address as its src.
	 *
	 * @param string[] $tags Tags.
	 */
	private function any_src( array $tags ): bool {
		foreach ( $tags as $tag ) {
			$src = self::attr( $tag, 'src' );
			if ( null !== $src && $this->same( $src ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a string is PHP-serialized data.
	 *
	 * @param string $s String.
	 */
	private static function is_serialized( string $s ): bool {
		$t = trim( $s );
		if ( 'N;' === $t ) {
			return true;
		}
		return strlen( $t ) >= 4 && ':' === $t[1] && 1 === preg_match( '/^(?:[aOCs]:\d+:.*[;}]|[bid]:[^;]*;)$/s', $t );
	}

	/**
	 * Serialized data, walked and serialized again. Data holding objects, or that does not unserialize, is left.
	 *
	 * @param string $s     Serialized string.
	 * @param int    $depth Nesting depth.
	 */
	private function serialized( string $s, int $depth ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize,WordPress.PHP.NoSilencedErrors.Discouraged -- classes are never instantiated; broken data is left alone.
		$data = @unserialize( trim( $s ), array( 'allowed_classes' => false ) );
		if ( ( false === $data && 'b:0;' !== trim( $s ) ) || self::holds_object( $data ) ) {
			return $s;
		}
		$out = $this->walk( $data, $depth + 1 );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- stored the way WordPress stores it.
		return $out === $data ? $s : serialize( $out );
	}

	/**
	 * Whether unserialized data holds an object anywhere.
	 *
	 * @param mixed $data Data.
	 */
	private static function holds_object( $data ): bool {
		if ( is_object( $data ) ) {
			return true;
		}
		foreach ( is_array( $data ) ? $data : array() as $v ) {
			if ( self::holds_object( $v ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Flags that encode JSON with the escaping the original text uses.
	 *
	 * @param string $s JSON text.
	 */
	private static function json_flags( string $s ): int {
		$flags = 0;
		if ( false === strpos( $s, '\\/' ) ) {
			$flags |= JSON_UNESCAPED_SLASHES;
		}
		if ( ! preg_match( '/\\\\u[0-9a-fA-F]{4}/', $s ) ) {
			$flags |= JSON_UNESCAPED_UNICODE;
		}
		return $flags;
	}

	/**
	 * JSON with the references removed, or null when the string is not JSON. When decoding and encoding again
	 * gives back exactly the same text, the data is walked and encoded with the original escaping; otherwise
	 * only string tokens change, so numbers and formatting elsewhere stay exactly as they were.
	 *
	 * @param string $s     String.
	 * @param int    $depth Nesting depth.
	 */
	private function json( string $s, int $depth ): ?string {
		$data = json_decode( $s );
		if ( null === $data || JSON_ERROR_NONE !== json_last_error() || ! ( is_array( $data ) || is_object( $data ) ) ) {
			return null;
		}
		$flags = self::json_flags( $s );
		if ( json_encode( $data, $flags ) !== $s ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- pure class.
			return $this->json_tokens( $s, $depth );
		}
		$changed = false;
		$out     = $this->walk_json( $data, $depth + 1, $changed );
		if ( ! $changed ) {
			return $s;
		}
		$encoded = json_encode( $out, $flags ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- pure class.
		return false === $encoded ? $s : $encoded;
	}

	/**
	 * JSON text with each string token walked, the rest left byte for byte.
	 *
	 * @param string $s     JSON text.
	 * @param int    $depth Nesting depth.
	 */
	private function json_tokens( string $s, int $depth ): string {
		$out = preg_replace_callback(
			'/"(?:[^"\\\\]++|\\\\.)*+"/s',
			function ( $m ) use ( $depth ) {
				$value = json_decode( $m[0] );
				if ( ! is_string( $value ) ) {
					return $m[0];
				}
				$new = $this->string( $value, $depth + 1 );
				if ( $new === $value ) {
					return $m[0];
				}
				$token = json_encode( $new, self::json_flags( $m[0] ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- pure class.
				return false === $token ? $m[0] : $token;
			},
			$s
		);
		return null === $out ? $s : $out;
	}

	/**
	 * Decoded JSON, walked with objects kept as objects so `{}` stays `{}`.
	 *
	 * @param mixed $node    Node.
	 * @param int   $depth   Nesting depth.
	 * @param bool  $changed Set when anything changed.
	 * @return mixed
	 */
	private function walk_json( $node, int $depth, bool &$changed ) {
		if ( is_string( $node ) ) {
			$out     = $this->string( $node, $depth );
			$changed = $changed || $out !== $node;
			return $out;
		}
		if ( is_array( $node ) ) {
			foreach ( $node as $k => $v ) {
				$node[ $k ] = $this->walk_json( $v, $depth, $changed );
			}
			return $node;
		}
		if ( $node instanceof \stdClass ) {
			$copy = new \stdClass();
			foreach ( get_object_vars( $node ) as $k => $v ) {
				$copy->{$k} = $this->walk_json( $v, $depth, $changed );
			}
			return $copy;
		}
		return $node;
	}

	/**
	 * Elementor data with the references removed, or null when it is not an Elementor element list.
	 *
	 * @param string $s JSON text of _elementor_data.
	 */
	private function elementor( string $s ): ?string {
		$data = json_decode( $s );
		if ( ! is_array( $data ) || JSON_ERROR_NONE !== json_last_error() ) {
			return null;
		}
		$changed = false;
		$out     = $this->elements( $data, $changed );
		if ( ! $changed ) {
			return $s;
		}
		$encoded = json_encode( $out, self::json_flags( $s ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- pure class.
		return false === $encoded ? $s : $encoded;
	}

	/**
	 * A list of Elementor elements without the widgets of the address, the others cleaned.
	 *
	 * @param array<int,mixed> $elements Elements.
	 * @param bool             $changed  Set when anything changed.
	 * @return array<int,mixed>
	 */
	private function elements( array $elements, bool &$changed ): array {
		$out = array();
		foreach ( $elements as $el ) {
			if ( ! $el instanceof \stdClass ) {
				$out[] = $el;
				continue;
			}
			$el = clone $el;
			if ( $this->main_media_is_the_address( $el ) ) {
				$changed = true;
				continue;
			}
			if ( isset( $el->settings ) && ( $el->settings instanceof \stdClass || is_array( $el->settings ) ) ) {
				$el->settings = $this->settings( $el->settings, $changed );
			}
			if ( isset( $el->elements ) && is_array( $el->elements ) ) {
				$el->elements = $this->elements( $el->elements, $changed );
			}
			$out[] = $el;
		}
		return $out;
	}

	/**
	 * Whether a widget's main media setting is the address, so the widget itself goes.
	 *
	 * @param \stdClass $el Element.
	 */
	private function main_media_is_the_address( \stdClass $el ): bool {
		$widget = isset( $el->widgetType ) && is_string( $el->widgetType ) ? $el->widgetType : ''; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Elementor's key.
		if ( 'widget' !== ( $el->elType ?? '' ) || ! isset( self::MAIN_MEDIA[ $widget ] ) || ! ( ( $el->settings ?? null ) instanceof \stdClass ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Elementor's key.
			return false;
		}
		$settings = $el->settings;
		if ( 'video' === $widget && 'hosted' !== ( $settings->video_type ?? '' ) ) {
			return false; // A YouTube or Vimeo video keeps playing; only the stale file setting is emptied.
		}
		foreach ( self::MAIN_MEDIA[ $widget ] as $key ) {
			$media = $settings->{$key} ?? null;
			if ( $media instanceof \stdClass && isset( $media->url ) && is_string( $media->url ) && '' !== trim( $media->url ) && $this->same( $media->url ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Elementor settings with references emptied: a link or media control of the address loses its url (and a
	 * media control its attachment id), a gallery item of the address leaves its list, a value that is the
	 * address becomes empty, and HTML is cleaned.
	 *
	 * @param mixed $node    Settings node.
	 * @param bool  $changed Set when anything changed.
	 * @return mixed
	 */
	private function settings( $node, bool &$changed ) {
		if ( is_string( $node ) ) {
			$out     = $this->string( $node, 1 );
			$changed = $changed || $out !== $node;
			return $out;
		}
		if ( is_array( $node ) ) {
			$list = array_keys( $node ) === range( 0, count( $node ) - 1 );
			$out  = array();
			foreach ( $node as $k => $v ) {
				if ( $list && $v instanceof \stdClass && isset( $v->url, $v->id ) && is_string( $v->url ) && $this->same( $v->url ) ) {
					$changed = true; // A gallery or carousel item.
					continue;
				}
				$out[ $k ] = $this->settings( $v, $changed );
			}
			return $list ? array_values( $out ) : $out;
		}
		if ( $node instanceof \stdClass ) {
			$copy = clone $node;
			if ( isset( $copy->url ) && is_string( $copy->url ) && '' !== trim( $copy->url ) && $this->same( $copy->url ) ) {
				$copy->url = '';
				$link      = property_exists( $copy, 'is_external' ) || property_exists( $copy, 'nofollow' );
				if ( ! $link && property_exists( $copy, 'id' ) ) {
					$copy->id = '';
				}
				$changed = true;
				return $copy;
			}
			foreach ( get_object_vars( $copy ) as $k => $v ) {
				if ( '__globals__' === $k || '__dynamic__' === $k ) {
					continue;
				}
				$copy->{$k} = $this->settings( $v, $changed );
			}
			return $copy;
		}
		return $node;
	}
}
