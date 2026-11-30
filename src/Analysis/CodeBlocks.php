<?php
/**
 * Line ranges of whole blocks of code: finding them, cutting them out and showing them.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

/**
 * Pure helpers shared by the analyzers (which record the lines of the block a finding points at), the
 * code-unit endpoint (which shows those lines) and the remove-code-block fixer (which deletes them).
 *
 * A block is only offered by its lines when deleting those lines removes exactly the block: nothing
 * else may share its first or last line, apart from whitespace and a comment after it.
 */
final class CodeBlocks {
	/**
	 * Code sources whose units live in the database, where Strata can delete lines and undo it. Theme files
	 * are never edited, and Simple Custom CSS and JS serves its code from files it writes when you save in
	 * its own editor, so a change in the database alone would not reach the site.
	 */
	const WRITABLE_SOURCES = array( 'customizer', 'elementor-css', 'elementor-custom-code', 'elementor-html', 'code-snippets', 'wpcode', 'astra-hooks' );

	/** Elements an HTML block can be: the ones that carry code. */
	const ELEMENTS = array( 'script', 'style', 'noscript', 'iframe', 'link' );

	/**
	 * Whether Strata can delete lines from a unit, by its id ("source:native") or its source id.
	 *
	 * @param string $unit_or_source Unit id or source id.
	 */
	public static function writable( string $unit_or_source ): bool {
		$source = explode( ':', $unit_or_source, 2 )[0];
		return in_array( $source, self::WRITABLE_SOURCES, true );
	}

	/**
	 * Fingerprint of a unit's code, compared before Strata deletes anything from it.
	 *
	 * @param string $code Code.
	 */
	public static function hash( string $code ): string {
		return sha1( $code );
	}

	/**
	 * 1-based line of a byte offset.
	 *
	 * @param string $code   Code.
	 * @param int    $offset Byte offset.
	 */
	public static function line_of( string $code, int $offset ): int {
		$offset = max( 0, min( $offset, strlen( $code ) ) );
		return substr_count( $code, "\n", 0, $offset ) + 1;
	}

	/**
	 * Offset of the first byte of every line, so that many offsets can be turned into lines without
	 * counting from the top each time.
	 *
	 * @param string $code Code.
	 * @return int[]
	 */
	public static function line_starts( string $code ): array {
		$starts = array( 0 );
		$offset = 0;
		while ( false !== ( $nl = strpos( $code, "\n", $offset ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			$offset   = $nl + 1;
			$starts[] = $offset;
		}
		return $starts;
	}

	/**
	 * 1-based line of a byte offset, by binary search in line_starts().
	 *
	 * @param int[] $starts Result of line_starts() for the code.
	 * @param int   $offset Byte offset.
	 */
	public static function line_in( array $starts, int $offset ): int {
		$low  = 0;
		$high = count( $starts ) - 1;
		while ( $low < $high ) {
			$mid = intdiv( $low + $high + 1, 2 );
			if ( $starts[ $mid ] <= $offset ) {
				$low = $mid;
			} else {
				$high = $mid - 1;
			}
		}
		return $low + 1;
	}

	/**
	 * First and last line of the code between two offsets (inclusive) when those lines hold nothing else:
	 * only whitespace before the start on its line, and only whitespace or a comment after the end on its
	 * line. [0, 0] otherwise.
	 *
	 * @param string $code     Code.
	 * @param int    $start    Offset of the first character of the block.
	 * @param int    $end      Offset of the last character of the block.
	 * @param string $language php, css, js or html: which comments may follow the block.
	 * @param int[]|null $starts Result of line_starts() for the code. A caller that maps many blocks of one
	 *                           code passes it; without it the lines are indexed on every call.
	 * @return array{0:int,1:int}
	 */
	public static function isolated( string $code, int $start, int $end, string $language, ?array $starts = null ): array {
		$len = strlen( $code );
		if ( $start < 0 || $end < $start || $end >= $len ) {
			return array( 0, 0 );
		}
		$starts     = $starts ?? self::line_starts( $code );
		$first      = self::line_in( $starts, $start );
		$line_start = $starts[ $first - 1 ];
		if ( '' !== trim( substr( $code, $line_start, $start - $line_start ), " \t\r\f\v" ) ) {
			return array( 0, 0 );
		}
		$i = $end + 1;
		while ( $i < $len ) {
			$c = $code[ $i ];
			if ( "\n" === $c ) {
				break;
			}
			if ( ' ' === $c || "\t" === $c || "\r" === $c || "\f" === $c || "\v" === $c ) {
				++$i;
				continue;
			}
			$rest = substr( $code, $i, 4 );
			if ( 'html' !== $language && 0 === strpos( $rest, '/*' ) ) {
				$close = strpos( $code, '*/', $i + 2 );
				$nl    = strpos( $code, "\n", $i );
				if ( false === $close || ( false !== $nl && $close > $nl ) ) {
					return array( 0, 0 );
				}
				$i = $close + 2;
				continue;
			}
			if ( ( 'php' === $language || 'js' === $language ) && 0 === strpos( $rest, '//' ) ) {
				break;
			}
			if ( 'php' === $language && '#' === $c && '[' !== ( $code[ $i + 1 ] ?? '' ) ) {
				break;
			}
			if ( 'html' === $language && '<!--' === $rest ) {
				$close = strpos( $code, '-->', $i + 4 );
				$nl    = strpos( $code, "\n", $i );
				if ( false === $close || ( false !== $nl && $close > $nl ) ) {
					return array( 0, 0 );
				}
				$i = $close + 3;
				continue;
			}
			return array( 0, 0 );
		}
		return array( $first, self::line_in( $starts, $end ) );
	}

	/**
	 * The code with lines $start to $end (1-based, inclusive) taken out and every other byte kept,
	 * line endings included. Null when the range is not inside the code.
	 *
	 * @param string $code  Code.
	 * @param int    $start First line.
	 * @param int    $end   Last line.
	 */
	public static function remove_lines( string $code, int $start, int $end ): ?string {
		$lines = self::split( $code );
		if ( $start < 1 || $end < $start || $end > count( $lines ) ) {
			return null;
		}
		array_splice( $lines, $start - 1, $end - $start + 1 );
		return implode( '', $lines );
	}

	/**
	 * The exact bytes of lines $start to $end (1-based, inclusive), line endings included, or null when the range
	 * is not inside the code.
	 *
	 * @param string $code  Code.
	 * @param int    $start First line.
	 * @param int    $end   Last line.
	 */
	public static function slice( string $code, int $start, int $end ): ?string {
		$lines = self::split( $code );
		if ( $start < 1 || $end < $start || $end > count( $lines ) ) {
			return null;
		}
		return implode( '', array_slice( $lines, $start - 1, $end - $start + 1 ) );
	}

	/**
	 * Every first line (1-based) where $block starts on a line of its own in $code, exactly as written.
	 *
	 * @param string $code  Code.
	 * @param string $block Whole lines, line endings included.
	 * @return int[]
	 */
	public static function find_lines( string $code, string $block ): array {
		$lines = self::split( $code );
		$want  = count( self::split( $block ) );
		$out   = array();
		if ( 0 === $want ) {
			return $out;
		}
		$total = count( $lines );
		for ( $i = 0; $i + $want <= $total; $i++ ) {
			if ( implode( '', array_slice( $lines, $i, $want ) ) === $block ) {
				$out[] = $i + 1;
			}
		}
		return $out;
	}

	/**
	 * Number of lines, counted the way remove_lines() counts them.
	 *
	 * @param string $code Code.
	 */
	public static function count_lines( string $code ): int {
		return count( self::split( $code ) );
	}

	/**
	 * Lines $from to $to (1-based, clipped to the code) keyed by number, without their line endings.
	 *
	 * @param string $code Code.
	 * @param int    $from First line.
	 * @param int    $to   Last line.
	 * @return array<int,string>
	 */
	public static function lines( string $code, int $from, int $to ): array {
		$all  = explode( "\n", $code );
		$out  = array();
		$last = min( $to, count( $all ) );
		for ( $n = max( 1, $from ); $n <= $last; $n++ ) {
			$out[ $n ] = rtrim( $all[ $n - 1 ], "\r" );
		}
		return $out;
	}

	/**
	 * "27-98", or "41" for one line.
	 *
	 * @param int $start First line.
	 * @param int $end   Last line.
	 */
	public static function range_text( int $start, int $end ): string {
		return $start === $end ? (string) $start : $start . '-' . $end;
	}

	/**
	 * Start and end offsets of the code-carrying element (script, style, noscript, iframe, link) that holds
	 * the offset, or null when the offset is not inside one.
	 *
	 * @param string $code   HTML.
	 * @param int    $offset Offset.
	 * @return array{0:int,1:int}|null
	 */
	public static function html_element( string $code, int $offset ): ?array {
		foreach ( self::html_elements( $code ) as $span ) {
			if ( $offset >= $span[0] && $offset <= $span[1] ) {
				return $span;
			}
		}
		return null;
	}

	/**
	 * Lines of the elements that hold a needle (a tracking id, a script address), as one block when they sit
	 * next to each other with only whitespace or HTML comments between them, else the first of them alone.
	 * [0, 0] when the needle is in no element or the block shares its lines with other markup.
	 *
	 * @param string $code   HTML.
	 * @param string $needle Text to look for.
	 * @return array{0:int,1:int}
	 */
	public static function html_block( string $code, string $needle ): array {
		if ( '' === $needle ) {
			return array( 0, 0 );
		}
		$spans = array();
		foreach ( self::html_elements( $code ) as $span ) {
			$pos = strpos( $code, $needle, $span[0] );
			if ( false !== $pos && $pos <= $span[1] ) {
				$spans[] = $span;
			}
		}
		if ( array() === $spans ) {
			return array( 0, 0 );
		}
		$start = $spans[0][0];
		$end   = $spans[0][1];
		foreach ( array_slice( $spans, 1 ) as $span ) {
			$gap = (string) preg_replace( '/<!--.*?-->/s', '', substr( $code, $end + 1, $span[0] - $end - 1 ) );
			if ( '' !== trim( $gap ) ) {
				break;
			}
			$end = $span[1];
		}
		return self::isolated( $code, $start, $end, 'html' );
	}

	/**
	 * Every code-carrying element, outermost only, as start and end offsets.
	 *
	 * @param string $code HTML.
	 * @return array<int,array{0:int,1:int}>
	 */
	private static function html_elements( string $code ): array {
		$out = array();
		if ( ! preg_match_all( '/<(script|style|noscript|iframe|link)\b[^>]*>/i', $code, $m, PREG_OFFSET_CAPTURE ) ) {
			return $out;
		}
		$after = -1;
		foreach ( $m[0] as $i => $open ) {
			$start = (int) $open[1];
			if ( $start <= $after ) {
				continue; // Inside the previous element, such as an iframe in a noscript.
			}
			$name = strtolower( (string) $m[1][ $i ][0] );
			$head = $start + strlen( (string) $open[0] ) - 1;
			if ( 'link' === $name || '/>' === substr( (string) $open[0], -2 ) ) {
				$end = $head;
			} else {
				$close = stripos( $code, '</' . $name, $head );
				if ( false === $close ) {
					continue;
				}
				$gt  = strpos( $code, '>', $close );
				$end = false === $gt ? strlen( $code ) - 1 : $gt;
			}
			$out[] = array( $start, $end );
			$after = $end;
		}
		return $out;
	}

	/**
	 * Lines with their endings.
	 *
	 * @param string $code Code.
	 * @return string[]
	 */
	private static function split( string $code ): array {
		if ( '' === $code ) {
			return array();
		}
		return (array) preg_split( '/(?<=\n)/', $code, -1, PREG_SPLIT_NO_EMPTY );
	}
}
