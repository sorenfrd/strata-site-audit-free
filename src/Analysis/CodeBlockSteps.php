<?php
/**
 * "Delete lines 27-98" steps for findings that name a block of code.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

use Strata\Adapters\Code\CodeAccess;
use Strata\Admin\EditorJump;
use Strata\Domain\Finding;

/**
 * Builds the steps that tell a person exactly which lines to delete, and, where Strata can edit the code,
 * carry the one-click remove-code-block action with the block as its args. Reads only the finding, and whether
 * the person may use a link into the Theme or Plugin File Editor or change a network snippet.
 */
final class CodeBlockSteps {
	const FIXER = 'remove-code-block';

	/**
	 * The block an entry names, or null.
	 *
	 * @param array<string,mixed> $e Side, copy, loser or evidence.
	 * @return array{0:int,1:int}|null
	 */
	public static function block( array $e ): ?array {
		$start = (int) ( $e['start_line'] ?? 0 );
		$end   = (int) ( $e['end_line'] ?? 0 );
		return $start > 0 && $end >= $start ? array( $start, $end ) : null;
	}

	/**
	 * "Delete lines 27-98" or "Delete line 41".
	 *
	 * @param int $start First line.
	 * @param int $end   Last line.
	 */
	public static function label( int $start, int $end ): string {
		return $start === $end
			/* translators: %s: line number. */
			? sprintf( __( 'Delete line %s', 'strata-site-audit' ), CodeBlocks::range_text( $start, $end ) )
			/* translators: %s: line numbers, such as 27-98. */
			: sprintf( __( 'Delete lines %s', 'strata-site-audit' ), CodeBlocks::range_text( $start, $end ) );
	}

	/**
	 * How to remove one copy by its lines, as a short phrase and a step; null when the entry names no block.
	 * Code Strata can edit gets the one-click action; theme files never do.
	 *
	 * @param array<string,mixed> $s    Side or entry with unit_id, source, label, edit_url and the block.
	 * @param bool                $args Whether the action names the block; false for a finding's own single block.
	 * @return array{how:string,step:array<string,mixed>}|null
	 */
	public static function removal( array $s, bool $args = true ): ?array {
		$block = self::block( $s );
		if ( null === $block ) {
			return null;
		}
		$unit   = (string) ( $s['unit_id'] ?? '' );
		$source = (string) ( $s['source'] ?? explode( ':', $unit, 2 )[0] );
		$label  = (string) ( $s['label'] ?? $s['unit_label'] ?? $unit );
		$url    = isset( $s['edit_url'] ) && is_string( $s['edit_url'] ) && '' !== $s['edit_url'] ? $s['edit_url'] : null;
		$what   = self::label( $block[0], $block[1] );
		$lines  = CodeBlocks::range_text( $block[0], $block[1] );
		// The link opens the code's own editor at these lines, where Strata can target it.
		$url = null === $url ? null : ( EditorJump::url( $source, $url, $block[0], $block[1] ) ?? $url );
		if ( 'theme' === $source ) {
			/* translators: 1: "Delete lines 27-98", 2: theme file. */
			$how  = sprintf( __( '%1$s from %2$s', 'strata-site-audit' ), $what, $label );
			$text = $block[0] === $block[1]
				/* translators: 1: theme file, 2: line number. */
				? sprintf( __( 'Strata never edits theme files: open %1$s and delete line %2$s.', 'strata-site-audit' ), $label, $lines )
				/* translators: 1: theme file, 2: line numbers, such as 27-98. */
				: sprintf( __( 'Strata never edits theme files: open %1$s and delete lines %2$s.', 'strata-site-audit' ), $label, $lines );
			$step = array( 'text' => $text );
			// No link to an editor that is off or closed to this person.
			if ( null !== $url && ! EditorJump::closed( $source ) ) {
				$step['url'] = $url;
			}
			return array(
				'how'  => $how,
				'step' => $step,
			);
		}
		$where = 'customizer' === $source
			? __( 'Additional CSS', 'strata-site-audit' )
			/* translators: 1: name of the code, 2: plugin or builder it lives in. */
			: sprintf( __( '"%1$s" in %2$s', 'strata-site-audit' ), $label, ( 0 === strpos( $source, 'elementor-' ) ) ? 'Elementor' : Recommendations::source_label( $source ) );
		/* translators: 1: "Delete lines 27-98", 2: where the code lives. */
		$how = sprintf( __( '%1$s from %2$s', 'strata-site-audit' ), $what, $where );
		if ( '' !== $unit && CodeBlocks::writable( $source ) && null !== CodeAccess::refusal( $unit ) ) {
			// A screen they cannot open: no link, and someone else does it.
			return array(
				'how'  => $how,
				'step' => array(
					/* translators: %s: line numbers, such as 27-98. */
					'text' => sprintf( __( 'Ask someone who can manage snippets, such as a network admin, to delete lines %s.', 'strata-site-audit' ), $lines ),
				),
			);
		}
		if ( ! CodeBlocks::writable( $source ) || '' === $unit ) {
			$step = array(
				/* translators: 1: where the code lives, 2: line numbers, such as 27-98. */
				'text' => sprintf( __( 'Open %1$s and delete lines %2$s.', 'strata-site-audit' ), $where, $lines ),
			);
			if ( null !== $url ) {
				$step['url'] = $url;
			}
			return array(
				'how'  => $how,
				'step' => $step,
			);
		}
		$step = array(
			/* translators: 1: "Delete lines 27-98", 2: where the code lives. */
			'text'   => sprintf( __( '%1$s from %2$s. Strata can do this for you, and you can undo it.', 'strata-site-audit' ), $what, $where ),
			'action' => array(
				'fixer' => self::FIXER,
				'label' => $what,
			),
		);
		if ( $args ) {
			$step['action']['args'] = array(
				'unit_id'    => $unit,
				'start_line' => $block[0],
				'end_line'   => $block[1],
			);
		}
		if ( null !== $url ) {
			$step['url'] = $url;
		}
		return array(
			'how'  => $how,
			'step' => $step,
		);
	}

	/**
	 * Steps for the CSS rules whose copies or losing declarations are listed with their lines: delete each
	 * losing declaration, or every copy of a duplicate rule but the one the keep order keeps.
	 *
	 * @param Finding $f Finding.
	 * @return array<int,array<string,mixed>>
	 */
	public static function css_steps( Finding $f ): array {
		$e     = $f->evidence;
		$steps = array();
		if ( 'overridden-declaration' === $f->rule ) {
			foreach ( (array) ( $e['losers'] ?? array() ) as $loser ) {
				$r = is_array( $loser ) ? self::removal( $loser ) : null;
				if ( null !== $r ) {
					$steps[] = $r['step'];
				}
			}
		} elseif ( 'duplicate-rule' === $f->rule ) {
			$copies = array_values( array_filter( (array) ( $e['copies'] ?? array() ), 'is_array' ) );
			if ( count( $copies ) > 1 ) {
				$keep = SourceRank::keep_index( $copies );
				foreach ( $copies as $i => $copy ) {
					$r = $i === $keep ? null : self::removal( $copy );
					if ( null !== $r ) {
						$steps[] = $r['step'];
					}
				}
			}
		}
		return $steps;
	}
}
