<?php
/**
 * Where each CSS rule and declaration starts and ends.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

/**
 * A light scan of CSS for block boundaries only: every `{ }` block with its prelude, and every declaration
 * inside one, as byte offsets. Comments, strings and parentheses (url(data:...;base64,...)) are skipped, so
 * their braces and semicolons do not count. A brace in an unquoted url() is part of the address, and the
 * block a custom property has for a value (`--x: { ... }`) is a value up to its matching brace: neither is a
 * block. The values themselves are read by the real parser, which cannot read those two (see unread_values()).
 *
 * @internal Used by CssAnalyzer.
 */
final class CssStructure {
	/** @var string */
	private $css;

	/** @var int[] Offset of the first byte of every line. */
	private $starts = array();

	/**
	 * Blocks in the order they open: start (prelude), end (closing brace, or the last character for a block
	 * left open), parent index or -1, whether the prelude is an at-rule, number of child blocks, the
	 * declarations or statements directly inside as [start, end, property], and whether it was left open.
	 *
	 * @var array<int,array{start:int,end:int,parent:int,at:bool,children:int,decls:array<int,array{0:int,1:int,2:string}>,open:bool}>
	 */
	private $nodes = array();

	/**
	 * The CSS as written, when this is the structure of a copy with blocks blanked (see without()); else the
	 * same text as $css. Lines to delete are judged against it, so blanked code still counts as code.
	 *
	 * @var string
	 */
	private $written;

	/**
	 * Byte ranges blanked in $css, as [start, end], sorted by start with none overlapping (see without()).
	 *
	 * @var array<int,array{0:int,1:int}>
	 */
	private $hidden = array();

	/**
	 * Byte ranges of the statements whose value holds a brace that is no block, as [start, end] (see
	 * unread_values()).
	 *
	 * @var array<int,array{0:int,1:int}>
	 */
	private $values = array();

	/**
	 * Offset of every opening brace that is closed => offset of its closing brace; null until asked (see
	 * block_end()).
	 *
	 * @var array<int,int>|null
	 */
	private $pairs = null;

	/**
	 * @param string $css CSS.
	 */
	public function __construct( string $css ) {
		$this->css     = $css;
		$this->written = $css;
		$this->starts  = CodeBlocks::line_starts( $css );
		$this->scan();
	}

	/**
	 * The CSS this structure was read from.
	 */
	public function css(): string {
		return $this->css;
	}

	/**
	 * Whether a byte range holds blanked code. The blanked ranges are sorted and do not overlap, so the only
	 * one that can reach into the range is the last one that starts at or before its end: a binary search,
	 * where a scan of every range for every rule and declaration took over a second on a 256 KB unit.
	 *
	 * @param int $start First byte.
	 * @param int $end   Last byte.
	 */
	private function hides( int $start, int $end ): bool {
		$low  = 0;
		$high = count( $this->hidden ) - 1;
		$last = -1;
		while ( $low <= $high ) {
			$mid = ( $low + $high ) >> 1;
			if ( $this->hidden[ $mid ][0] <= $end ) {
				$last = $mid;
				$low  = $mid + 1;
			} else {
				$high = $mid - 1;
			}
		}
		return $last >= 0 && $this->hidden[ $last ][1] >= $start;
	}

	/**
	 * The statements whose value holds a brace that is no block: a declaration (or an @import) with a brace in
	 * an unquoted url(), and a custom property whose value is a block. Each as [first byte, last byte], its
	 * closing semicolon included. The CSS is valid, but the parser cannot read such a value, so CssAnalyzer
	 * blanks these as it blanks nested rules (see without()).
	 *
	 * @return array<int,array{0:int,1:int}>
	 */
	public function unread_values(): array {
		return $this->values;
	}

	/**
	 * Whether a block holds blanked blocks: a rule with nested rules inside it.
	 *
	 * @param int $index Block index.
	 */
	public function holds_hidden( int $index ): bool {
		$node = $this->nodes[ $index ] ?? null;
		return null !== $node && $this->hides( $node['start'], $node['end'] );
	}

	/**
	 * Every block.
	 *
	 * @return array<int,array{start:int,end:int,parent:int,at:bool,children:int,decls:array<int,array{0:int,1:int,2:string}>,open:bool}>
	 */
	public function nodes(): array {
		return $this->nodes;
	}

	/**
	 * Lines of the whole rule to delete for a block: the rule itself, or the at-rule around it when the rule is
	 * the only thing inside (going up while that holds), so `@media print { .a { top: 0 } }` on one line is still
	 * one block. [0, 0] when the rule shares a line with other code, and for a rule whose lines hold more than
	 * the rule: one that holds blanked blocks or any other block (nested rules, or the rules after a missing
	 * brace), and one left open, whose end is only where the CSS ends.
	 *
	 * @param int $index Block index.
	 * @return array{0:int,1:int}
	 */
	public function rule_lines( int $index ): array {
		$node = $this->nodes[ $index ] ?? null;
		if ( null === $node || $node['children'] > 0 || $node['open'] || $this->hides( $node['start'], $node['end'] ) ) {
			return array( 0, 0 );
		}
		$lines  = CodeBlocks::isolated( $this->written, $node['start'], $node['end'], 'css', $this->starts );
		$parent = $node['parent'];
		while ( $parent >= 0 ) {
			$p = $this->nodes[ $parent ];
			if ( ! $p['at'] || $p['open'] || 1 !== $p['children'] || array() !== $p['decls'] ) {
				break;
			}
			$outer = CodeBlocks::isolated( $this->written, $p['start'], $p['end'], 'css', $this->starts );
			if ( 0 !== $outer[0] ) {
				$lines = $outer;
			}
			$parent = $p['parent'];
		}
		return $lines;
	}

	/**
	 * Whether the lines of a block are safe to offer for deletion after a syntax error. They are not when the
	 * block sits inside a style rule (the parser read it as nested, which is how a missing closing brace shows
	 * up), or when it was left open and other blocks follow inside it: deleting its lines would delete them too.
	 *
	 * @param int $index Block index.
	 */
	public function deletable( int $index ): bool {
		$node = $this->nodes[ $index ] ?? null;
		if ( null === $node || ( $node['open'] && $node['children'] > 0 ) ) {
			return false;
		}
		for ( $parent = $node['parent']; $parent >= 0; $parent = $this->nodes[ $parent ]['parent'] ) {
			if ( ! $this->nodes[ $parent ]['at'] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a block was left open at the end of the CSS, which is how a missing closing brace shows up.
	 */
	public function any_open(): bool {
		foreach ( $this->nodes as $node ) {
			if ( $node['open'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Length of the CSS up to the end of its last top-level block that was closed: what is left of a copy cut
	 * short once the block the cut fell in, and anything after it, is dropped. 0 when no block was closed.
	 */
	public function closed_length(): int {
		$end = -1;
		foreach ( $this->nodes as $node ) {
			if ( -1 === $node['parent'] && ! $node['open'] ) {
				$end = max( $end, $node['end'] );
			}
		}
		return $end + 1;
	}

	/**
	 * The blocks that sit directly inside a style rule. With every block closed that is native CSS nesting
	 * (`.card { &:hover { } .title { } @media print { } }`); the blocks inside them are within their span.
	 *
	 * @return int[] Block indexes.
	 */
	public function nested(): array {
		$out = array();
		foreach ( $this->nodes as $i => $node ) {
			if ( $node['parent'] >= 0 && ! $this->nodes[ $node['parent'] ]['at'] ) {
				$out[] = $i;
			}
		}
		return $out;
	}

	/**
	 * The structure of this CSS with some blocks blanked: every character of a block becomes a space and line
	 * breaks stay, so what is left keeps its offsets and its lines. The new structure remembers the CSS as
	 * written and what was blanked: a rule that holds a blanked block offers no lines, and a declaration
	 * offers its lines only when the written lines hold nothing else. Byte ranges are blanked the same way
	 * (the statements of unread_values()).
	 *
	 * @param int[]                         $indexes Block indexes.
	 * @param array<int,array{0:int,1:int}> $ranges  Byte ranges to blank as well, as [start, end].
	 */
	public function without( array $indexes, array $ranges = array() ): CssStructure {
		$css = $this->css;
		foreach ( $indexes as $i ) {
			$node = $this->nodes[ $i ] ?? null;
			if ( null !== $node ) {
				$ranges[] = array( $node['start'], $node['end'] );
			}
		}
		foreach ( $ranges as $range ) {
			$length = $range[1] - $range[0] + 1;
			$css    = substr_replace( $css, (string) preg_replace( '/[^\r\n]/', ' ', substr( $css, $range[0], $length ) ), $range[0], $length );
		}
		// Sorted, and merged where one holds or overlaps another (a nested rule inside a nested rule), for hides().
		usort(
			$ranges,
			static function ( array $a, array $b ): int {
				return $a[0] <=> $b[0];
			}
		);
		$hidden = array();
		foreach ( $ranges as $range ) {
			$last = count( $hidden ) - 1;
			if ( $last >= 0 && $range[0] <= $hidden[ $last ][1] ) {
				$hidden[ $last ][1] = max( $hidden[ $last ][1], $range[1] );
			} else {
				$hidden[] = array( $range[0], $range[1] );
			}
		}
		$blanked          = new CssStructure( $css );
		$blanked->written = $this->written;
		$blanked->hidden  = $hidden;
		return $blanked;
	}

	/**
	 * Lines of one declaration of a block, or [0, 0] when other code shares them: read in the CSS as written,
	 * so a nested rule on the same line counts, and never for a declaration that runs across a blanked block.
	 *
	 * @param int $index Block index.
	 * @param int $decl  Declaration index within the block.
	 * @return array{0:int,1:int}
	 */
	public function decl_lines( int $index, int $decl ): array {
		$d = $this->nodes[ $index ]['decls'][ $decl ] ?? null;
		if ( null === $d || $this->hides( $d[0], $d[1] ) ) {
			return array( 0, 0 );
		}
		return CodeBlocks::isolated( $this->written, $d[0], $d[1], 'css', $this->starts );
	}

	/**
	 * Line a block starts on.
	 *
	 * @param int $index Block index.
	 */
	public function line( int $index ): int {
		return $this->line_at( $this->nodes[ $index ]['start'] );
	}

	/**
	 * Line a declaration starts on.
	 *
	 * @param int $index Block index.
	 * @param int $decl  Declaration index within the block.
	 */
	public function decl_line( int $index, int $decl ): int {
		return $this->line_at( $this->nodes[ $index ]['decls'][ $decl ][0] );
	}

	/**
	 * The innermost block that is not an at-rule and spans a line, or -1. A line after the end of the CSS
	 * (where a parser reports a rule left open) belongs to the innermost rule left open.
	 *
	 * @param int $line Line.
	 */
	public function rule_at_line( int $line ): int {
		$best = -1;
		$open = -1;
		foreach ( $this->nodes as $i => $n ) {
			if ( $n['at'] ) {
				continue;
			}
			if ( $this->line_at( $n['start'] ) <= $line && $this->line_at( $n['end'] ) >= $line ) {
				$best = $i; // Later blocks that span the line are nested deeper.
			}
			if ( $n['open'] ) {
				$open = $i;
			}
		}
		return -1 === $best && $line > $this->line_at( strlen( rtrim( $this->css ) ) ) ? $open : $best;
	}

	/**
	 * 1-based line of an offset.
	 *
	 * @param int $offset Byte offset.
	 */
	private function line_at( int $offset ): int {
		return CodeBlocks::line_in( $this->starts, max( 0, min( $offset, strlen( $this->css ) ) ) );
	}

	/**
	 * Walks the CSS once.
	 */
	private function scan(): void {
		$css    = $this->css;
		$len    = strlen( $css );
		$stack  = array();
		$stmt   = -1; // Offset where the current statement starts, -1 between statements.
		$last   = -1; // Offset of the last character that is not whitespace or a comment.
		$parens = 0;
		$opaque = false; // Whether the current statement holds a brace that is no block (see unread_values()).
		$i      = 0;
		while ( $i < $len ) {
			$c = $css[ $i ];
			if ( '/' === $c && '*' === ( $css[ $i + 1 ] ?? '' ) ) {
				$close = strpos( $css, '*/', $i + 2 );
				$i     = false === $close ? $len : $close + 2;
				continue;
			}
			if ( '"' === $c || "'" === $c ) {
				$stmt = $stmt < 0 ? $i : $stmt;
				$j    = $i + 1;
				while ( $j < $len && $css[ $j ] !== $c && "\n" !== $css[ $j ] ) {
					$j += '\\' === $css[ $j ] ? 2 : 1;
				}
				$last = min( $j, $len - 1 );
				$i    = $j + 1;
				continue;
			}
			if ( '\\' === $c ) {
				$stmt = $stmt < 0 ? $i : $stmt;
				$last = min( $i + 1, $len - 1 );
				$i   += 2;
				continue;
			}
			if ( '(' === $c ) {
				$close = $this->url_end( $i );
				if ( $close > 0 ) {
					// An unquoted url(): one token up to its closing parenthesis, braces and all.
					$opaque = $opaque || strcspn( $css, '{}', $i, $close - $i ) < $close - $i;
					$stmt   = $stmt < 0 ? $i : $stmt;
					$last   = $close;
					$i      = $close + 1;
					continue;
				}
				++$parens;
			} elseif ( ')' === $c && $parens > 0 ) {
				--$parens;
			} elseif ( '{' === $c ) {
				// The block a custom property has for a value (a declaration, so only inside a block) is a value
				// up to its matching brace. One that is never closed is read as before: a block left open.
				$close = array() !== $stack && $stmt >= 0 && 1 === preg_match( '/\G--[^\s:;{}()]*\s*:/', $css, $m, 0, $stmt ) ? $this->block_end( $i ) : 0;
				if ( $close > 0 ) {
					$opaque = true;
					$last   = $close;
					$i      = $close + 1;
					continue;
				}
				$parens        = 0;
				$opaque        = false;
				$start         = $stmt < 0 ? $i : $stmt;
				$this->nodes[] = array(
					'start'    => $start,
					'end'      => -1,
					'parent'   => array() === $stack ? -1 : (int) end( $stack ),
					'at'       => '@' === $css[ $start ],
					'children' => 0,
					'decls'    => array(),
					'open'     => false,
				);
				$stack[]       = count( $this->nodes ) - 1;
				$stmt          = -1;
				$last          = $i;
				++$i;
				continue;
			} elseif ( '}' === $c ) {
				$parens = 0;
				if ( array() !== $stack ) {
					$top = (int) array_pop( $stack );
					if ( $stmt >= 0 ) {
						$this->add_decl( $top, $stmt, $last );
						if ( $opaque ) {
							$this->values[] = array( $stmt, $last );
						}
					}
					$this->nodes[ $top ]['end'] = $i;
					if ( $this->nodes[ $top ]['parent'] >= 0 ) {
						++$this->nodes[ $this->nodes[ $top ]['parent'] ]['children'];
					}
				}
				$stmt   = -1;
				$last   = $i;
				$opaque = false;
				++$i;
				continue;
			} elseif ( ';' === $c && 0 === $parens ) {
				if ( array() !== $stack && $stmt >= 0 ) {
					$this->add_decl( (int) end( $stack ), $stmt, $i );
				}
				if ( $opaque && $stmt >= 0 ) {
					$this->values[] = array( $stmt, $i );
				}
				$opaque = false;
				$stmt   = -1;
				$last   = $i;
				++$i;
				continue;
			}
			if ( ! ctype_space( $c ) ) {
				$stmt = $stmt < 0 ? $i : $stmt;
				$last = $i;
			}
			++$i;
		}
		// Blocks left open run to the last character, as browsers read them.
		while ( array() !== $stack ) {
			$top = (int) array_pop( $stack );
			if ( $stmt >= 0 ) {
				$this->add_decl( $top, $stmt, $last );
				$stmt = -1;
			}
			$this->nodes[ $top ]['end']  = max( $this->nodes[ $top ]['start'], $last );
			$this->nodes[ $top ]['open'] = true;
			if ( $this->nodes[ $top ]['parent'] >= 0 ) {
				++$this->nodes[ $this->nodes[ $top ]['parent'] ]['children'];
			}
		}
	}

	/**
	 * Where an unquoted url() that opens at a parenthesis closes, or 0 when the parenthesis opens something
	 * else: another function, a quoted url("...") (its string is skipped like any string), or a url that is
	 * broken off. As CSS reads the token: no space, quote or parenthesis inside it, spaces allowed around it,
	 * so the search never runs past the value it is in.
	 *
	 * @param int $open Offset of the opening parenthesis.
	 */
	private function url_end( int $open ): int {
		$css = $this->css;
		if ( $open < 3 || 0 !== strcasecmp( substr( $css, $open - 3, 3 ), 'url' ) || ( $open > 3 && 1 === preg_match( '/[\w\x80-\xff-]/', $css[ $open - 4 ] ) ) ) {
			return 0;
		}
		$len = strlen( $css );
		$i   = $open + 1;
		$i  += strspn( $css, " \t\r\n\f", $i );
		while ( $i < $len ) {
			$c = $css[ $i ];
			if ( '\\' === $c ) {
				$i += 2;
				continue;
			}
			if ( '"' === $c || "'" === $c || '(' === $c ) {
				return 0;
			}
			if ( ')' === $c || ctype_space( $c ) ) {
				break;
			}
			++$i;
		}
		if ( $i >= $len ) {
			return 0;
		}
		$i += strspn( $css, " \t\r\n\f", $i );
		return $i < $len && ')' === $css[ $i ] ? $i : 0;
	}

	/**
	 * Where the block that opens at a brace closes, counting the blocks inside it and skipping comments,
	 * strings and escapes, or 0 when it is never closed.
	 *
	 * Every brace of the CSS is matched once, the first time this is asked: a search from each opening brace
	 * to the end of the file made thousands of unclosed `--x: {` take the square of the file's length.
	 *
	 * @param int $open Offset of the opening brace.
	 */
	private function block_end( int $open ): int {
		if ( null === $this->pairs ) {
			$this->pairs = $this->brace_pairs();
		}
		return $this->pairs[ $open ] ?? 0;
	}

	/**
	 * Every opening brace that is closed, with where: one pass, skipping comments, strings, escapes and
	 * unquoted url() tokens, as scan() reads them. A closing brace with nothing open is passed over.
	 *
	 * @return array<int,int> Offset of the opening brace => offset of its closing brace.
	 */
	private function brace_pairs(): array {
		$css   = $this->css;
		$len   = strlen( $css );
		$pairs = array();
		$open  = array();
		$i     = 0;
		while ( $i < $len ) {
			$c = $css[ $i ];
			if ( '/' === $c && '*' === ( $css[ $i + 1 ] ?? '' ) ) {
				$close = strpos( $css, '*/', $i + 2 );
				$i     = false === $close ? $len : $close + 2;
				continue;
			}
			if ( '"' === $c || "'" === $c ) {
				$j = $i + 1;
				while ( $j < $len && $css[ $j ] !== $c && "\n" !== $css[ $j ] ) {
					$j += '\\' === $css[ $j ] ? 2 : 1;
				}
				$i = $j + 1;
				continue;
			}
			if ( '\\' === $c ) {
				$i += 2;
				continue;
			}
			if ( '(' === $c ) {
				// An unquoted url() is one token, as in scan(): a comment mark or a brace in it is part of the address.
				$close = $this->url_end( $i );
				if ( $close > 0 ) {
					$i = $close + 1;
					continue;
				}
			} elseif ( '{' === $c ) {
				$open[] = $i;
			} elseif ( '}' === $c && array() !== $open ) {
				$pairs[ (int) array_pop( $open ) ] = $i;
			}
			++$i;
		}
		return $pairs;
	}

	/**
	 * Records a declaration (or a statement inside an at-rule).
	 *
	 * @param int $node  Block index.
	 * @param int $start First character.
	 * @param int $end   Last character.
	 */
	private function add_decl( int $node, int $start, int $end ): void {
		$text                            = substr( $this->css, $start, $end - $start + 1 );
		$colon                           = strpos( $text, ':' );
		$this->nodes[ $node ]['decls'][] = array( $start, $end, strtolower( trim( false === $colon ? $text : substr( $text, 0, $colon ) ) ) );
	}
}
