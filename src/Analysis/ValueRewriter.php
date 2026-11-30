<?php
/**
 * Rewrites one address inside a stored value.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

/**
 * Replaces one address inside any value WordPress stores: a plain string, HTML, JSON, PHP-serialized data or
 * nested arrays. The address changes only where it is the whole string or an href/src attribute; text that
 * merely mentions it is left alone. Serialized data is unserialized without classes and serialized again (never
 * patched as a string), and a value that holds an object is left exactly as it is.
 */
final class ValueRewriter {
	/** Nesting depth of serialized or JSON strings inside each other that is still followed. */
	const MAX_DEPTH = 8;

	/** @var string */
	private $broken;
	/** @var string */
	private $new;
	/** @var string */
	private $base;
	/** @var UrlNormalizer */
	private $normalizer;
	/** @var string|null */
	private $target;
	/**
	 * Decides each address on its own instead of the one broken address: gets the raw address, returns what to
	 * write or null to leave it. Set by matching().
	 *
	 * @var callable|null
	 */
	private $decide;

	/**
	 * @param string $broken      Address to replace.
	 * @param string $replacement Address to write instead.
	 * @param string $base        Address relative links resolve against.
	 */
	public function __construct( string $broken, string $replacement, string $base ) {
		$this->broken     = $broken;
		$this->new        = $replacement;
		$this->base       = $base;
		$this->normalizer = new UrlNormalizer( home_url( '/' ) );
		$this->target     = $this->normalizer->normalize( $broken, $base );
	}

	/**
	 * A rewriter that asks $decide about every address it meets (whole strings, href/src values, shortcode
	 * attributes, JSON tokens), in the same order and places the normal rewriter looks. $decide gets the raw
	 * address and returns the address to write, or null to leave it.
	 *
	 * @param callable $decide Decider: function ( string $raw ): ?string.
	 * @param string   $base   Address relative links resolve against.
	 */
	public static function matching( callable $decide, string $base ): self {
		$r         = new self( $base, $base, $base );
		$r->decide = $decide;
		return $r;
	}

	/**
	 * Whether a raw address is the one this rewriter looks for, under the same rules the rewriter uses.
	 *
	 * @param string $raw Raw address.
	 */
	public function is_target( string $raw ): bool {
		return $this->same( $raw );
	}

	/**
	 * The address to write for one raw address, or null to leave it.
	 *
	 * @param string $raw  Raw address.
	 * @param bool   $href Whether it is an href/src value, which may be written in any relative form.
	 */
	private function decide( string $raw, bool $href = false ): ?string {
		if ( ! $href && ! $this->looks_like_url( $raw ) ) {
			return null;
		}
		if ( null !== $this->decide ) {
			$out = ( $this->decide )( $raw );
			return null === $out ? null : (string) $out;
		}
		return $this->same( $raw ) ? $this->replacement( $raw ) : null;
	}

	/**
	 * The value with the address replaced, of the same PHP type. Unchanged values come back identical.
	 *
	 * @param mixed $value Stored value.
	 * @return mixed
	 */
	public function rewrite( $value ) {
		return $this->walk( $value, 0 );
	}

	/**
	 * Whether the value holds the address somewhere it would be replaced.
	 *
	 * @param mixed $value Stored value.
	 */
	public function touches( $value ): bool {
		return $this->rewrite( $value ) !== $value;
	}

	/**
	 * Strings and arrays are rewritten; numbers, booleans, null and objects pass through.
	 *
	 * @param mixed $value Value.
	 * @param int   $depth Nesting depth.
	 * @return mixed
	 */
	private function walk( $value, int $depth ) {
		if ( is_string( $value ) ) {
			return $this->rewrite_string( $value, $depth );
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
	private function rewrite_string( string $s, int $depth ): string {
		if ( ( null === $this->target && null === $this->decide ) || '' === $s ) {
			return $s;
		}
		if ( $depth < self::MAX_DEPTH && is_serialized( $s ) ) {
			return $this->rewrite_serialized( $s, $depth );
		}
		if ( $depth < self::MAX_DEPTH && preg_match( '/^\s*[\[{]/', $s ) ) {
			$json = $this->rewrite_json( $s, $depth );
			if ( null !== $json ) {
				return $json;
			}
		}
		$whole = $this->decide( $s );
		if ( null !== $whole ) {
			return $whole;
		}
		if ( false !== strpos( $s, '<!-- wp:' ) ) {
			$s = $this->rewrite_blocks( $s, $depth );
		}
		if ( false !== strpos( $s, '[' ) && false !== strpos( $s, '=' ) ) {
			$s = $this->rewrite_shortcodes( $s );
		}
		if ( false === stripos( $s, 'href' ) && false === stripos( $s, 'src' ) ) {
			return $s;
		}
		return (string) preg_replace_callback(
			'/\b(href|src)=(["\'])(.*?)\2/i',
			function ( $m ) {
				$raw = html_entity_decode( $m[3], ENT_QUOTES | ENT_HTML5 );
				$new = $this->decide( $raw, true );
				return null !== $new ? $m[1] . '=' . $m[2] . esc_attr( $new ) . $m[2] : $m[0];
			},
			$s
		);
	}

	/**
	 * Block markup with the address replaced in each block comment's attributes. A changed block is written back
	 * with serialize_block_attributes(); every other block keeps its exact bytes.
	 *
	 * @param string $s     Markup.
	 * @param int    $depth Nesting depth.
	 */
	private function rewrite_blocks( string $s, int $depth ): string {
		$out = preg_replace_callback(
			// The block comment grammar core's parser uses (WP_Block_Parser::next_token()).
			'/<!--\s+(?P<closer>\/)?wp:(?P<namespace>[a-z][a-z0-9_-]*\/)?(?P<name>[a-z][a-z0-9_-]*)\s+(?P<attrs>{(?:(?:[^}]+|}+(?=})|(?!}\s+\/?-->).)*+)?}\s+)?(?P<void>\/)?-->/s',
			function ( $m ) use ( $depth ) {
				$json = isset( $m['attrs'] ) ? trim( $m['attrs'] ) : '';
				if ( '' === $json || '' !== $m['closer'] ) {
					return $m[0];
				}
				// Objects stay objects, so an empty `{}` in another attribute is not written back as `[]`.
				$attrs = json_decode( $json );
				if ( ! $attrs instanceof \stdClass ) {
					return $m[0];
				}
				$changed = false;
				$new     = $this->walk_json( $attrs, $depth + 1, $changed );
				if ( ! $changed ) {
					return $m[0];
				}
				return str_replace( $json, serialize_block_attributes( $new ), $m[0] );
			},
			$s
		);
		return null === $out ? $s : $out;
	}

	/**
	 * Shortcodes with the address replaced in attribute values that are the whole address: double, single or
	 * unquoted values, Divi's %22 and curly quote entities, and WPBakery's vc_link format
	 * (url:%2Fpage%2F|title:...). Shortcode content is left to the HTML pass.
	 *
	 * @param string $s Text.
	 */
	private function rewrite_shortcodes( string $s ): string {
		$out = preg_replace_callback(
			// [[tag]] is an escaped shortcode, shown as literal text.
			'/(?<!\[)\[[a-zA-Z][\w-]*\s[^\[\]]*\](?!\])/',
			function ( $tag ) {
				return (string) preg_replace_callback(
					'/([\w-]+)(\s*=\s*)(?:"([^"]*)"|\'([^\']*)\'|(&#822[01];|&#8243;|%22)(.*?)(&#822[01];|&#8243;|%22)|([^\s"\'\]]+))/',
					function ( $m ) {
						$quote = '';
						$close = '';
						if ( isset( $m[8] ) ) { // The last group: set only when the unquoted form matched.
							$value = $m[8];
						} elseif ( isset( $m[5] ) && '' !== $m[5] ) {
							$quote = $m[5];
							$close = $m[7];
							$value = $m[6];
						} elseif ( isset( $m[4] ) && '' !== $m[4] ) {
							$quote = "'";
							$close = "'";
							$value = $m[4];
						} else {
							$quote = '"';
							$close = '"';
							$value = $m[3];
						}
						$new = $this->rewrite_attribute( $value );
						if ( null === $new ) {
							return $m[0];
						}
						// Written raw: the shortcode escapes its own output, and esc_attr() here would turn & into &amp;
						// before that. A value that would end the attribute or the shortcode early is left alone.
						$stops = array_filter( array( ']', '' === $close ? ' ' : $close, '' === $close ? '"' : '', '' === $close ? "'" : '' ) );
						foreach ( $stops as $stop ) {
							if ( false !== strpos( $new, $stop ) ) {
								return $m[0];
							}
						}
						return $m[1] . $m[2] . $quote . $new . $close;
					},
					$tag[0]
				);
			},
			$s
		);
		return null === $out ? $s : $out;
	}

	/**
	 * One shortcode attribute value with the address replaced, or null when it does not hold the address.
	 *
	 * @param string $value Attribute value.
	 */
	private function rewrite_attribute( string $value ): ?string {
		$plain = html_entity_decode( $value, ENT_QUOTES | ENT_HTML5 );
		$whole = $this->decide( $plain );
		if ( null !== $whole ) {
			return $whole;
		}
		if ( false === strpos( $value, 'url:' ) ) {
			return null;
		}
		$parts   = explode( '|', $value );
		$changed = false;
		foreach ( $parts as $i => $part ) {
			if ( 0 !== strpos( $part, 'url:' ) ) {
				continue;
			}
			$url = rawurldecode( substr( $part, 4 ) );
			$new = $this->decide( $url );
			if ( null !== $new ) {
				$parts[ $i ] = 'url:' . rawurlencode( $new );
				$changed     = true;
			}
		}
		return $changed ? implode( '|', $parts ) : null;
	}

	/**
	 * Serialized data, rewritten inside and serialized again. Values holding objects are left alone.
	 *
	 * @param string $s     Serialized string.
	 * @param int    $depth Nesting depth.
	 */
	private function rewrite_serialized( string $s, int $depth ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize,WordPress.PHP.NoSilencedErrors.Discouraged -- classes are never instantiated; broken data is left alone.
		$data = @unserialize( trim( $s ), array( 'allowed_classes' => false ) );
		if ( false === $data || self::holds_object( $data ) ) {
			return $s;
		}
		$out = $this->walk( $data, $depth + 1 );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- stored the way WordPress stores it.
		return $out === $data ? $s : serialize( $out );
	}

	/**
	 * The address to write for one matched raw address: the new address, keeping the old fragment (#team)
	 * when the new address has none.
	 *
	 * @param string $raw Matched raw address.
	 */
	public function replacement( string $raw ): string {
		$raw  = trim( $raw );
		$hash = strpos( $raw, '#' );
		if ( false === $hash || false !== strpos( $this->new, '#' ) ) {
			return $this->new;
		}
		return $this->new . substr( $raw, $hash );
	}

	/**
	 * JSON with the address replaced, or null when the string is not JSON. When decoding and encoding again
	 * gives back exactly the same text, the decoded data is rewritten (which also reaches HTML and serialized
	 * data inside it) and encoded with the original escaping. Otherwise re-encoding would alter other content
	 * (big numbers, 1.0, unicode, pretty printing), so only string tokens that are exactly the address change.
	 *
	 * @param string $s     String.
	 * @param int    $depth Nesting depth.
	 */
	private function rewrite_json( string $s, int $depth ): ?string {
		$data = json_decode( $s );
		if ( null === $data || JSON_ERROR_NONE !== json_last_error() || ! ( is_array( $data ) || is_object( $data ) ) ) {
			return null;
		}
		$flags = 0;
		if ( false === strpos( $s, '\\/' ) ) {
			$flags |= JSON_UNESCAPED_SLASHES;
		}
		if ( ! preg_match( '/\\\\u[0-9a-fA-F]{4}/', $s ) ) {
			$flags |= JSON_UNESCAPED_UNICODE;
		}
		if ( wp_json_encode( $data, $flags ) !== $s ) {
			return $this->rewrite_json_tokens( $s );
		}
		$changed = false;
		$out     = $this->walk_json( $data, $depth + 1, $changed );
		if ( ! $changed ) {
			return $s;
		}
		$encoded = wp_json_encode( $out, $flags );
		return false === $encoded ? $s : $encoded;
	}

	/**
	 * JSON text with every string token that is exactly the address replaced, the rest left byte for byte.
	 *
	 * @param string $s JSON text.
	 */
	private function rewrite_json_tokens( string $s ): string {
		$out = preg_replace_callback(
			'/"(?:[^"\\\\]++|\\\\.)*+"/s',
			function ( $m ) {
				$value = json_decode( $m[0] );
				$new   = is_string( $value ) ? $this->decide( $value ) : null;
				if ( null === $new ) {
					return $m[0];
				}
				$flags = false === strpos( $m[0], '\\/' ) ? JSON_UNESCAPED_SLASHES : 0;
				if ( ! preg_match( '/\\\\u[0-9a-fA-F]{4}/', $m[0] ) ) {
					$flags |= JSON_UNESCAPED_UNICODE;
				}
				$token = wp_json_encode( $new, $flags );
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
			$out     = $this->rewrite_string( $node, $depth );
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
	 * Whether unserialized data holds an object anywhere.
	 *
	 * @param mixed $data Data.
	 */
	private static function holds_object( $data ): bool {
		if ( is_object( $data ) ) {
			return true;
		}
		if ( is_array( $data ) ) {
			foreach ( $data as $v ) {
				if ( self::holds_object( $v ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Whether a whole string is written as an address: absolute, protocol relative or root relative, followed by
	 * nothing but a fragment. A bare word is a slug or a label even when it would resolve to the address, and a
	 * value that goes on after the address (text after a `#`) is content that starts with a link.
	 *
	 * @param string $s String.
	 */
	private function looks_like_url( string $s ): bool {
		$s = trim( $s );
		return '' !== $s && ( '/' === $s[0] || 1 === preg_match( '#^https?://#i', $s ) ) && UrlNormalizer::ends_in_a_fragment_only( $s );
	}

	/**
	 * Whether a raw address points at the address being replaced.
	 *
	 * @param string $raw Raw address.
	 */
	private function same( string $raw ): bool {
		$n = $this->normalizer->normalize( $raw, $this->base );
		return null !== $n && $n === $this->target;
	}
}
