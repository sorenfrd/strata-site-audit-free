<?php
/**
 * Edits block markup as text.
 *
 * @package Strata
 */

namespace Strata\Adapters\Builder;

defined( 'ABSPATH' ) || exit;

/**
 * Removes every block of one type from post content by cutting out its delimiters and everything between
 * them, so every other byte of the content stays exactly as it was (no parse and serialize round trip).
 */
final class BlockMarkup {
	/** Block comment delimiters, as WordPress's own block parser reads them. */
	const TOKEN = '/<!--\s+(?P<closer>\/)?wp:(?P<namespace>[a-z][a-z0-9_-]*\/)?(?P<name>[a-z][a-z0-9_-]*)\s+(?P<attrs>{(?:(?:[^}]+|}+(?=})|(?!}\s+\/?-->).)*+)?}\s+)?(?P<void>\/)?-->/s';

	/**
	 * The generic layout blocks that structure whole pages and templates: removing one type from every post
	 * would take most of the site's content with it, which is never an audit fix. core/row and core/stack are
	 * group variations; core/post-template is the inside of a query loop. Other blocks that hold blocks (a
	 * slider from a deleted plugin, for example) can be removed, with everything inside them, after a warning.
	 */
	const LAYOUT = array( 'core/group', 'core/columns', 'core/column', 'core/row', 'core/stack', 'core/cover', 'core/template-part', 'core/post-content', 'core/query', 'core/post-template' );

	/**
	 * Whether a block type is a generic layout block.
	 *
	 * @param string $name Block name.
	 */
	public static function is_layout( string $name ): bool {
		return in_array( self::full_name( strtolower( trim( $name ) ) ), self::LAYOUT, true );
	}

	/**
	 * What the blocks of this name hold: how many of them hold other blocks, and every block inside them
	 * counted by name (core blocks without "core/").
	 *
	 * @param string $content Post content.
	 * @param string $name    Block name.
	 * @return array{holders:int,counts:array<string,int>}
	 */
	public static function nested( string $content, string $name ): array {
		$out = array(
			'holders' => 0,
			'counts'  => array(),
		);
		foreach ( self::spans( $content, $name ) as $span ) {
			$inner = substr( $content, $span[2], $span[3] - $span[2] );
			if ( ! preg_match_all( self::TOKEN, $inner, $tokens, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL ) ) {
				continue;
			}
			$found = false;
			foreach ( $tokens as $t ) {
				if ( ! empty( $t['closer'] ) ) {
					continue;
				}
				$type                   = empty( $t['namespace'] ) || 'core/' === $t['namespace'] ? (string) $t['name'] : $t['namespace'] . $t['name'];
				$out['counts'][ $type ] = ( $out['counts'][ $type ] ?? 0 ) + 1;
				$found                  = true;
			}
			if ( $found ) {
				++$out['holders'];
			}
		}
		return $out;
	}

	/**
	 * Full block name with its namespace: "paragraph" is "core/paragraph".
	 *
	 * @param string $name Block name.
	 */
	public static function full_name( string $name ): string {
		return false === strpos( $name, '/' ) ? 'core/' . $name : $name;
	}

	/**
	 * How the name can start a delimiter: core blocks are usually written without "core/".
	 *
	 * @param string $name Block name.
	 * @return string[]
	 */
	public static function needles( string $name ): array {
		$full = self::full_name( $name );
		$out  = array( '<!-- wp:' . $full );
		if ( 0 === strpos( $full, 'core/' ) ) {
			$out[] = '<!-- wp:' . substr( $full, 5 );
		}
		return $out;
	}

	/**
	 * The content without the blocks, and how many were removed. A block whose closing delimiter is missing
	 * is left in place.
	 *
	 * @param string $content Post content.
	 * @param string $name    Block name.
	 * @return array{value:string,removed:int}
	 */
	public static function without( string $content, string $name ): array {
		$spans = self::spans( $content, $name );
		$value = $content;
		foreach ( array_reverse( $spans ) as $span ) {
			list( $from, $to ) = $span;
			// Blocks are separated by a blank line: take the one after the block with it.
			if ( "\n\n" === substr( $value, $to, 2 ) ) {
				$to += 2;
			}
			$value = substr( $value, 0, $from ) . substr( $value, $to );
		}
		return array(
			'value'   => $value,
			'removed' => count( $spans ),
		);
	}

	/**
	 * Every outermost block of the name: where it starts and ends, and where its inner markup starts and ends.
	 * A block whose closing delimiter is missing is left out.
	 *
	 * @param string $content Post content.
	 * @param string $name    Block name.
	 * @return array<int,array{0:int,1:int,2:int,3:int}>
	 */
	private static function spans( string $content, string $name ): array {
		$target = self::full_name( $name );
		if ( ! preg_match_all( self::TOKEN, $content, $tokens, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL ) ) {
			return array();
		}
		$spans = array();
		$depth = 0;
		$start = 0;
		$inner = 0;
		foreach ( $tokens as $t ) {
			$full = ( empty( $t['namespace'][0] ) ? 'core/' : (string) $t['namespace'][0] ) . $t['name'][0];
			if ( $full !== $target ) {
				continue;
			}
			$closer = ! empty( $t['closer'][0] );
			$void   = ! empty( $t['void'][0] );
			$begin  = (int) $t[0][1];
			$end    = $begin + strlen( $t[0][0] );
			if ( 0 === $depth ) {
				if ( $closer ) {
					continue; // A stray closer: leave it.
				}
				if ( $void ) {
					$spans[] = array( $begin, $end, $end, $end );
					continue;
				}
				$depth = 1;
				$start = $begin;
				$inner = $end;
				continue;
			}
			if ( $closer ) {
				--$depth;
				if ( 0 === $depth ) {
					$spans[] = array( $start, $end, $inner, $begin );
				}
			} elseif ( ! $void ) {
				++$depth;
			}
		}
		return $spans;
	}
}
