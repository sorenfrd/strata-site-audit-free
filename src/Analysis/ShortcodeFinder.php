<?php
/**
 * Finds shortcode tags in text, with no WordPress calls.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

/**
 * Reads shortcode tags the way WordPress's tag grammar does, minus the work of running them.
 * Pure: the same text always gives the same rows.
 */
class ShortcodeFinder {
	/** Elementor widgets that keep the text of each item in `settings.tabs[].tab_content` and run shortcodes in it. */
	const ELEMENTOR_ITEM_WIDGETS = array( 'tabs', 'accordion', 'toggle' );

	/**
	 * Tag name: WordPress's class, starting with a letter.
	 */
	private const NAME = '[A-Za-z][^<>&\/\[\]\x00-\x20=]*+';

	/**
	 * Start of a protected region: an HTML comment or a code-like element (whole tag name only).
	 */
	private const REGION_START = '#<(?:!--|(code|pre|script|style|textarea)(?=[\s/>]))#i';

	/**
	 * Data file entries.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private $entries = array();

	/**
	 * The bundled instance, once per request.
	 *
	 * @var self|null
	 */
	private static $bundled = null;

	/**
	 * Constructor.
	 *
	 * @param array<int, array<string, mixed>> $entries Entries with a tag or prefix, plugin and providers.
	 */
	public function __construct( array $entries = array() ) {
		$exact    = array();
		$prefixes = array();
		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			if ( isset( $entry['tag'] ) && is_string( $entry['tag'] ) ) {
				$exact[] = $entry;
			} elseif ( isset( $entry['prefix'] ) && is_string( $entry['prefix'] ) ) {
				$prefixes[] = $entry;
			}
		}
		$this->entries = array_merge( $exact, $prefixes );
	}

	/**
	 * Build a finder from a JSON data file. A missing or broken file gives an empty finder.
	 *
	 * @param string $path File path.
	 */
	public static function from_file( string $path ): self {
		$raw  = is_readable( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- bundled data file.
		$data = false === $raw ? null : json_decode( $raw, true );
		return new self( is_array( $data ) ? $data : array() );
	}

	/**
	 * The finder for data/shortcodes.json, read once per request.
	 */
	public static function bundled(): self {
		if ( null === self::$bundled ) {
			self::$bundled = self::from_file( STRATA_DIR . 'data/shortcodes.json' );
		}
		return self::$bundled;
	}

	/**
	 * Every opening tag in the text, in offset order.
	 *
	 * @param string $text Text to read.
	 * @return array<int, array{tag:string, offset:int, closed:bool, attrs:array<string,string>, candidate:bool}>
	 */
	public function tags( string $text ): array {
		if ( false === strpos( $text, '[' ) ) {
			return array();
		}
		$text = self::blank( $text );

		$open = preg_match_all(
			'#(?<!\[)\[(' . self::NAME . ')((?:[ \t\r\n\/=][^\[\]]*)?)\](?![\]\(])#',
			$text,
			$found,
			PREG_SET_ORDER | PREG_OFFSET_CAPTURE
		);
		if ( ! $open ) {
			return array();
		}

		// Last closing tag offset per name, so "closed" is one lookup per row.
		$last_close = array();
		$closes     = preg_match_all( '#\[/(' . self::NAME . ')\s*\]#', $text, $close, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		if ( false === $closes ) {
			$last_close = null;
		} elseif ( $closes ) {
			foreach ( $close as $m ) {
				$last_close[ $m[1][0] ] = $m[0][1];
			}
		}

		$rows = array();
		foreach ( $found as $m ) {
			$tag    = $m[1][0];
			$offset = $m[0][1];
			$attrs  = $this->attrs( $m[2][0] );
			$closed = null === $last_close
				? false !== strpos( $text, '[/' . $tag . ']', $offset )
				: isset( $last_close[ $tag ] ) && $last_close[ $tag ] > $offset;

			$rows[] = array(
				'tag'       => $tag,
				'offset'    => $offset,
				'closed'    => $closed,
				'attrs'     => $attrs,
				'candidate' => $closed || array() !== $attrs || false !== strpbrk( $tag, '_-' ) || null !== $this->entry( $tag ),
			);
		}
		return $rows;
	}

	/**
	 * Distinct tag names that show as `[tag` followed by a space, `]` or `/` in the visible text of a page.
	 *
	 * @param string $html Rendered HTML.
	 * @return string[]
	 */
	public function raw_tags( string $html ): array {
		if ( false === strpos( $html, '[' ) ) {
			return array();
		}
		$text = self::blank( $html );
		// Real HTML tags only (a letter, / or ! after <), quoted attribute values may hold >.
		$text = preg_replace( '#<[a-zA-Z/!](?:"[^"]*"|\'[^\']*\'|[^>"\'])*+>#', ' ', $text );
		if ( null === $text || ! preg_match_all( '#\[(' . self::NAME . ')(?=[\s\]/])#', $text, $m ) ) {
			return array();
		}
		return array_values( array_unique( $m[1] ) );
	}

	/**
	 * The data file entry for a tag: exact tags first, then prefixes.
	 *
	 * @param string $tag Tag name.
	 * @return array{plugin:string, providers:string[]}|null
	 */
	public function entry( string $tag ): ?array {
		foreach ( $this->entries as $entry ) {
			if ( isset( $entry['tag'] ) ? $entry['tag'] === $tag : ( '' !== $entry['prefix'] && 0 === strpos( $tag, $entry['prefix'] ) ) ) {
				$providers = isset( $entry['providers'] ) && is_array( $entry['providers'] ) ? $entry['providers'] : array();
				return array(
					'plugin'    => isset( $entry['plugin'] ) ? (string) $entry['plugin'] : '',
					'providers' => array_values( array_map( 'strval', $providers ) ),
				);
			}
		}
		return null;
	}

	/**
	 * Replace protected regions with spaces of the same length, so offsets stay true. When a regex call
	 * fails, the text comes back as it was (the readers here only look for tags).
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function blank( string $text ): string {
		$out = self::protect( $text );
		return null === $out ? $text : $out;
	}

	/**
	 * Replace protected regions with spaces of the same length, so offsets stay true. One pass, no
	 * backtracking over regions: each closer is found with stripos, and an unclosed opener blanks to
	 * the end of the text, as a browser reads it. Null when a regex call fails, so callers that change
	 * data can leave it alone.
	 *
	 * @param string $text Text.
	 * @return string|null
	 */
	public static function protect( string $text ): ?string {
		$out = '';
		$pos = 0;
		$len = strlen( $text );
		while ( $pos < $len ) {
			$found = preg_match( self::REGION_START, $text, $m, PREG_OFFSET_CAPTURE, $pos );
			if ( false === $found ) {
				return null;
			}
			if ( ! $found ) {
				break;
			}
			$start = $m[0][1];
			$end   = self::region_end( $text, $start + strlen( $m[0][0] ), isset( $m[1] ) ? $m[1][0] : '' );
			$out  .= substr( $text, $pos, $start - $pos ) . str_repeat( ' ', $end - $start );
			$pos   = $end;
		}
		return $out . substr( $text, $pos );
	}

	/**
	 * Offset just past the closer of a region that starts before $from.
	 *
	 * @param string $text Text.
	 * @param int    $from Offset after the opener name.
	 * @param string $name Element name, or '' for a comment.
	 */
	private static function region_end( string $text, int $from, string $name ): int {
		$len = strlen( $text );
		if ( '' === $name ) {
			$at = strpos( $text, '-->', $from );
			return false === $at ? $len : $at + 3;
		}
		$needle = '</' . $name;
		$at     = stripos( $text, $needle, $from );
		while ( false !== $at ) {
			$next = $at + strlen( $needle );
			if ( $next >= $len || false !== strpos( " \t\r\n\f>/", $text[ $next ] ) ) {
				$gt = strpos( $text, '>', $next );
				return false === $gt ? $len : $gt + 1;
			}
			$at = stripos( $text, $needle, $next );
		}
		return $len;
	}

	/**
	 * The name=value pairs in an attribute string (double, single or unquoted values).
	 *
	 * @param string $raw Text after the tag name.
	 * @return array<string,string>
	 */
	private function attrs( string $raw ): array {
		$attrs = array();
		if ( '' === $raw || ! preg_match_all( '#([\w-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s\'"]+))#', $raw, $m, PREG_SET_ORDER ) ) {
			return $attrs;
		}
		foreach ( $m as $pair ) {
			$value = '' !== ( $pair[2] ?? '' ) ? $pair[2] : ( '' !== ( $pair[3] ?? '' ) ? $pair[3] : ( $pair[4] ?? '' ) );
			if ( ! isset( $attrs[ $pair[1] ] ) ) {
				$attrs[ $pair[1] ] = $value;
			}
		}
		return $attrs;
	}
}
