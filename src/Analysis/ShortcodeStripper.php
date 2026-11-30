<?php
/**
 * Removes one shortcode tag from stored values.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

/**
 * Removes every use of one shortcode tag from a stored value and keeps the text it enclosed. Works on plain
 * strings, block markup (comments are never touched), PHP-serialized options and Elementor JSON. Text inside
 * code-like elements and HTML comments, escaped [[tag]] and other tags are left as they are. A value that
 * PCRE cannot handle comes back unchanged.
 */
final class ShortcodeStripper {
	/** Nesting depth of serialized strings inside each other that is still followed. */
	const MAX_DEPTH = 8;

	/**
	 * Tag name.
	 *
	 * @var string
	 */
	private $tag;

	/**
	 * Constructor.
	 *
	 * @param string $tag Shortcode tag, case sensitive as in WordPress.
	 */
	public function __construct( string $tag ) {
		$this->tag = $tag;
	}

	/**
	 * The value with the tag removed. Unchanged values come back identical.
	 *
	 * Elementor JSON that PHP cannot write back byte for byte is changed token by token (see replace_tokens()).
	 * When the tokens to change cannot be told from other tokens of the value, the value comes back unchanged
	 * and $unsure is set: it holds the tag, and nothing can take it out safely.
	 *
	 * @param string    $raw       Stored value.
	 * @param bool      $elementor Whether the value is Elementor JSON.
	 * @param bool|null $unsure    Set to whether the value holds the tag where it cannot be removed safely.
	 * @param-out bool  $unsure
	 */
	public function strip( string $raw, bool $elementor = false, ?bool &$unsure = null ): string {
		$unsure = false;
		if ( '' === $this->tag || ( ! $elementor && false === strpos( $raw, '[' . $this->tag ) && false === strpos( $raw, '[/' . $this->tag ) ) ) {
			return $raw;
		}
		return $elementor ? $this->strip_elementor( $raw, $unsure ) : $this->strip_value( $raw, 0 );
	}

	/**
	 * Whether stripping would change the value.
	 *
	 * @param string $raw       Stored value.
	 * @param bool   $elementor Whether the value is Elementor JSON.
	 */
	public function touches( string $raw, bool $elementor = false ): bool {
		return $this->strip( $raw, $elementor ) !== $raw;
	}

	/**
	 * A serialized widget option with the tag removed from the named field of the named widgets only. Other
	 * widgets and fields (titles, widgets that are not placed) are never touched. Anything that is not
	 * serialized array data comes back unchanged.
	 *
	 * @param string             $raw    Stored option value.
	 * @param array<int,string> $fields Widget number => field name.
	 */
	public function strip_widgets( string $raw, array $fields ): string {
		if ( '' === $this->tag || ! is_serialized( $raw ) ) {
			return $raw;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize,WordPress.PHP.NoSilencedErrors.Discouraged -- classes are never instantiated; broken data is left alone.
		$data = @unserialize( trim( $raw ), array( 'allowed_classes' => false ) );
		if ( ! is_array( $data ) || self::holds_object( $data ) ) {
			return $raw;
		}
		$out = $data;
		foreach ( $fields as $number => $field ) {
			if ( isset( $out[ $number ][ $field ] ) && is_string( $out[ $number ][ $field ] ) ) {
				$out[ $number ][ $field ] = $this->strip_value( $out[ $number ][ $field ], 1 );
			}
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- stored the way WordPress stores it.
		return $out === $data ? $raw : serialize( $out );
	}

	/**
	 * Whether strip_widgets() would change the value.
	 *
	 * @param string             $raw    Stored option value.
	 * @param array<int,string> $fields Widget number => field name.
	 */
	public function touches_widgets( string $raw, array $fields ): bool {
		return $this->strip_widgets( $raw, $fields ) !== $raw;
	}

	/**
	 * A string that may be serialized data or text.
	 *
	 * @param string $s     String.
	 * @param int    $depth Nesting depth.
	 */
	private function strip_value( string $s, int $depth ): string {
		if ( $depth < self::MAX_DEPTH && is_serialized( $s ) ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize,WordPress.PHP.NoSilencedErrors.Discouraged -- classes are never instantiated; broken data is left alone.
			$data = @unserialize( trim( $s ), array( 'allowed_classes' => false ) );
			if ( false === $data || self::holds_object( $data ) ) {
				return $s;
			}
			$out = $this->walk( $data, $depth + 1 );
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- stored the way WordPress stores it.
			return $out === $data ? $s : serialize( $out );
		}
		return $this->strip_string( $s );
	}

	/**
	 * Strings in arrays are stripped, everything else passes through.
	 *
	 * @param mixed $value Value.
	 * @param int   $depth Nesting depth.
	 * @return mixed
	 */
	private function walk( $value, int $depth ) {
		if ( is_string( $value ) ) {
			return $this->strip_value( $value, $depth );
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $k => $v ) {
				$value[ $k ] = $this->walk( $v, $depth );
			}
		}
		return $value;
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
	 * Plain text or markup: every opening tag and closing tag of this tag outside protected regions is cut
	 * out, so the text between them stays whatever the pairing. One left to right scan. An escaped form
	 * (double brackets around the tag) stays. When PCRE fails the value comes back unchanged.
	 *
	 * @param string $s Text.
	 */
	private function strip_string( string $s ): string {
		$open  = '[' . $this->tag;
		$close = '[/' . $this->tag . ']';
		if ( false === strpos( $s, $open ) && false === strpos( $s, $close ) ) {
			return $s;
		}
		$b = ShortcodeFinder::protect( $s );
		if ( null === $b ) {
			return $s;
		}
		$olen = strlen( $open );
		$clen = strlen( $close );
		$n    = strlen( $b );
		$out  = '';
		$pos  = 0;
		$i    = 0;
		$keep = -1; // Closing tag that ends an escaped enclosing form.
		$next = -1; // Offset of the next closing tag after the last look, false when none.
		$end  = -1; // Offset of the next ] after the last look.
		while ( true ) {
			$i = strpos( $b, '[', $i );
			if ( false === $i ) {
				break;
			}
			if ( 0 === substr_compare( $b, $close, $i, $clen ) ) {
				if ( $i === $keep || ( $i > 0 && '[' === $b[ $i - 1 ] ) ) {
					++$i;
					continue;
				}
				$out .= substr( $s, $pos, $i - $pos );
				$pos  = $i + $clen;
				$i    = $pos;
				continue;
			}
			$after = $i + $olen;
			if ( 0 !== substr_compare( $b, $open, $i, $olen ) || $after >= $n || 1 === preg_match( '/[\w-]/', $b[ $after ] ) ) {
				++$i;
				continue;
			}
			if ( $end < $after ) {
				$end = strpos( $b, ']', $after );
			}
			if ( false === $end ) {
				break; // No ] anywhere after, so no tag of any kind can end.
			}
			// A shortcode the site runs opens before the ]: this bracket was never closed, and the ] belongs to that
			// shortcode. The bracket is text (WordPress shows it as written and still runs the other one), so
			// removing up to that ] would take the text between and a working shortcode with it. A bracket that
			// opens no shortcode of the site (`a=[b]`) is part of the attributes, as WordPress reads them.
			if ( $this->runs_between( $b, $after, (int) $end ) ) {
				++$i;
				continue;
			}
			if ( $i > 0 && '[' === $b[ $i - 1 ] ) {
				if ( $end + 1 < $n && ']' === $b[ $end + 1 ] ) { // Escaped, no content.
					$i = $end + 1;
					continue;
				}
				if ( false !== $next && $next < $end ) {
					$next = strpos( $b, $close, $end );
				}
				if ( false !== $next && $next + $clen < $n && ']' === $b[ $next + $clen ] ) { // Escaped around content.
					$keep = $next;
					$i    = $end;
					continue;
				}
			}
			$out .= substr( $s, $pos, $i - $pos );
			$pos  = $end + 1;
			$i    = $pos;
		}
		return $out . substr( $s, $pos );
	}

	/**
	 * Whether a registered shortcode other than this tag opens between two offsets.
	 *
	 * @param string $b    Text.
	 * @param int    $from First offset looked at.
	 * @param int    $to   Offset of the closing bracket.
	 */
	private function runs_between( string $b, int $from, int $to ): bool {
		$at = strpos( $b, '[', $from );
		while ( false !== $at && $at < $to ) {
			if ( 1 === preg_match( '/\G\[([A-Za-z0-9_-]+)/', $b, $m, 0, $at ) && $m[1] !== $this->tag && shortcode_exists( $m[1] ) ) {
				return true;
			}
			$at = strpos( $b, '[', $at + 1 );
		}
		return false;
	}

	/**
	 * Elementor JSON: the editor of text-editor widgets, the shortcode of shortcode widgets and the item text of
	 * Tabs, Accordion and Toggle widgets.
	 *
	 * @param string $raw    JSON text.
	 * @param bool   $unsure Set when the settings to change cannot be told from others; the text is then unchanged.
	 */
	private function strip_elementor( string $raw, bool &$unsure ): string {
		$data = json_decode( $raw );
		if ( null === $data || JSON_ERROR_NONE !== json_last_error() || ! ( is_array( $data ) || is_object( $data ) ) ) {
			return $raw;
		}
		$changes = array();
		$out     = $this->walk_elements( $data, $changes );
		if ( array() === $changes ) {
			return $raw;
		}
		$flags = 0;
		if ( false === strpos( $raw, '\\/' ) ) {
			$flags |= JSON_UNESCAPED_SLASHES;
		}
		if ( ! preg_match( '/\\\\u[0-9a-fA-F]{4}/', $raw ) ) {
			$flags |= JSON_UNESCAPED_UNICODE;
		}
		if ( wp_json_encode( $data, $flags ) === $raw ) {
			$encoded = wp_json_encode( $out, $flags );
			return false === $encoded ? $raw : $encoded;
		}
		return $this->replace_tokens( $raw, $changes, $unsure );
	}

	/**
	 * Decoded JSON with the two settings stripped. Objects stay objects so `{}` stays `{}`.
	 *
	 * @param mixed                $node    Node.
	 * @param array<string,string> $changes Old value to new value, filled as settings change.
	 * @return mixed
	 */
	private function walk_elements( $node, array &$changes ) {
		if ( is_array( $node ) ) {
			foreach ( $node as $k => $v ) {
				$node[ $k ] = $this->walk_elements( $v, $changes );
			}
			return $node;
		}
		if ( ! ( $node instanceof \stdClass ) ) {
			return $node;
		}
		$vars = get_object_vars( $node );
		foreach ( array( 'elements', 'content' ) as $child ) {
			if ( isset( $vars[ $child ] ) ) {
				$vars[ $child ] = $this->walk_elements( $vars[ $child ], $changes );
			}
		}
		$types = array(
			'text-editor' => 'editor',
			'shortcode'   => 'shortcode',
		);
		$type  = isset( $vars['widgetType'] ) && is_string( $vars['widgetType'] ) ? $vars['widgetType'] : '';
		$key   = $types[ $type ] ?? '';
		if ( '' !== $key && isset( $vars['settings'] ) && $vars['settings'] instanceof \stdClass ) {
			$settings = get_object_vars( $vars['settings'] );
			if ( isset( $settings[ $key ] ) && is_string( $settings[ $key ] ) ) {
				$old = $settings[ $key ];
				$new = $this->strip_string( $old );
				if ( $new !== $old ) {
					$settings[ $key ]              = $new;
					$vars['settings']              = (object) $settings;
					$changes[ $key . "\0" . $old ] = $new;
				}
			}
		}
		// Tabs, Accordion and Toggle keep the text of each item in `tabs[].tab_content` and run shortcodes in it.
		if ( in_array( $type, ShortcodeFinder::ELEMENTOR_ITEM_WIDGETS, true ) && isset( $vars['settings'] ) && $vars['settings'] instanceof \stdClass ) {
			$settings = get_object_vars( $vars['settings'] );
			if ( isset( $settings['tabs'] ) && is_array( $settings['tabs'] ) ) {
				$touched = false;
				foreach ( $settings['tabs'] as $i => $item ) {
					if ( ! ( $item instanceof \stdClass ) || ! isset( $item->tab_content ) || ! is_string( $item->tab_content ) ) {
						continue;
					}
					$old = $item->tab_content;
					$new = $this->strip_string( $old );
					if ( $new !== $old ) {
						$item                              = clone $item;
						$item->tab_content                 = $new;
						$settings['tabs'][ $i ]            = $item;
						$changes[ "tab_content\0" . $old ] = $new;
						$touched                           = true;
					}
				}
				if ( $touched ) {
					$vars['settings'] = (object) $settings;
				}
			}
		}
		$copy = (object) $vars;
		return $copy;
	}

	/**
	 * JSON text with only the `"editor":`, `"shortcode":` and `"tab_content":` string tokens that changed replaced, the rest left
	 * byte for byte.
	 *
	 * A token is found by its key and its text alone, so it cannot be told from a token with the same key and
	 * text in a widget that is not read (an add-on widget that also calls a setting "editor"). A change is
	 * therefore made only when its key and text are in the JSON exactly once. When any change is not, nothing
	 * is replaced at all and $unsure is set: a value is never half changed.
	 *
	 * @param string               $raw     JSON text.
	 * @param array<string,string> $changes Key and old value to new value.
	 * @param bool                 $unsure  Set when a change could not be placed; the text is then unchanged.
	 */
	private function replace_tokens( string $raw, array $changes, bool &$unsure ): string {
		$seen = array_fill_keys( array_keys( $changes ), 0 );
		$out  = preg_replace_callback(
			'/("(editor|shortcode|tab_content)"\s*:\s*)("(?:[^"\\\\]++|\\\\.)*+")/s',
			function ( $m ) use ( $changes, &$seen ) {
				$old = json_decode( $m[3] );
				if ( ! is_string( $old ) || ! isset( $changes[ $m[2] . "\0" . $old ] ) ) {
					return $m[0];
				}
				++$seen[ $m[2] . "\0" . $old ];
				$flags = false === strpos( $m[3], '\\/' ) ? JSON_UNESCAPED_SLASHES : 0;
				if ( ! preg_match( '/\\\\u[0-9a-fA-F]{4}/', $m[3] ) ) {
					$flags |= JSON_UNESCAPED_UNICODE;
				}
				$token = wp_json_encode( $changes[ $m[2] . "\0" . $old ], $flags );
				return false === $token ? $m[0] : $m[1] . $token;
			},
			$raw
		);
		if ( null === $out ) {
			return $raw;
		}
		foreach ( $seen as $times ) {
			if ( 1 !== $times ) {
				$unsure = true;
				return $raw;
			}
		}
		return $out;
	}
}
