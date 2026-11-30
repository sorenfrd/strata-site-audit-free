<?php
/**
 * Delete the lines of one block of code from a snippet, a CSS box or a widget.
 *
 * @package Strata
 */

namespace Strata\Fixes\Fixers;

defined( 'ABSPATH' ) || exit;

use Strata\Adapters\Code\CodeAccess;
use Strata\Analysis\CodeBlocks;
use Strata\Contracts\CodeSourceAdapter;
use Strata\Contracts\OfferableFixer;
use Strata\Contracts\WritableCodeSource;
use Strata\Domain\Finding;
use Strata\Domain\FixResult;
use Strata\Fixes\PlaceSnapshot;
use Strata\Repository\AssetRepository;

/**
 * Deletes exactly the lines of a block the finding names (its evidence carries `start_line`, `end_line`, the
 * unit and a fingerprint of the unit's code at scan time) from code stored in the database. It never touches
 * a file: theme files are refused. It refuses when the code changed since the scan, so the lines can never
 * point at something else. The whole previous value is kept for Undo, which puts it back unless the code
 * was edited since. A unit left empty stays, empty.
 *
 * Args: `unit_id`, `start_line` and `end_line` pick one block of the finding; without them the finding must
 * name exactly one block.
 */
class RemoveCodeBlockFixer implements OfferableFixer {
	const TYPE = 'remove-code-block';

	/** @var array<string,CodeSourceAdapter> */
	private $adapters = array();

	/** @var AssetRepository */
	private $assets;

	/**
	 * What the last snapshot read: the block, the adapter and the code before the change.
	 *
	 * @var array<string,mixed>|null
	 */
	private $pending = null;

	/**
	 * @param CodeSourceAdapter[]  $adapters Code sources.
	 * @param AssetRepository|null $assets   Where the scan kept each unit's source text.
	 */
	public function __construct( array $adapters, ?AssetRepository $assets = null ) {
		foreach ( $adapters as $a ) {
			$this->adapters[ $a->id() ] = $a;
		}
		$this->assets = $assets ?? new AssetRepository();
	}

	/** Type. */
	public function type(): string {
		return self::TYPE;
	}

	/**
	 * Every block the finding's evidence names: entries with start_line and end_line, taking the unit and
	 * the fingerprint from the entry or, when it has none, from the evidence itself.
	 *
	 * @param Finding $f Finding.
	 * @return array<int,array{unit_id:string,start_line:int,end_line:int,code_hash:string,label:string}>
	 */
	public static function blocks( Finding $f ): array {
		$out  = array();
		$seen = array();
		$top  = $f->evidence;
		$walk = static function ( $node, int $depth ) use ( &$walk, &$out, &$seen, $top ) {
			if ( ! is_array( $node ) || $depth > 4 ) {
				return;
			}
			$start = (int) ( $node['start_line'] ?? 0 );
			$end   = (int) ( $node['end_line'] ?? 0 );
			$unit  = (string) ( $node['unit_id'] ?? $top['unit_id'] ?? '' );
			if ( $start > 0 && $end >= $start && '' !== $unit ) {
				$key = $unit . '|' . $start . '|' . $end;
				if ( ! isset( $seen[ $key ] ) ) {
					$seen[ $key ] = true;
					$out[]        = array(
						'unit_id'    => $unit,
						'start_line' => $start,
						'end_line'   => $end,
						'code_hash'  => (string) ( $node['code_hash'] ?? $top['code_hash'] ?? '' ),
						'label'      => (string) ( $node['label'] ?? $node['unit_label'] ?? $top['label'] ?? $top['unit_label'] ?? $unit ),
					);
				}
			}
			foreach ( $node as $child ) {
				$walk( $child, $depth + 1 );
			}
		};
		$walk( $f->evidence, 0 );
		return $out;
	}

	/**
	 * The block args pick, or the finding's only block.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 * @return array{unit_id:string,start_line:int,end_line:int,code_hash:string,label:string}|null
	 */
	private function target( Finding $f, array $args ): ?array {
		$blocks = self::blocks( $f );
		if ( isset( $args['unit_id'], $args['start_line'], $args['end_line'] ) ) {
			foreach ( $blocks as $b ) {
				if ( $b['unit_id'] === (string) $args['unit_id'] && $b['start_line'] === (int) $args['start_line'] && $b['end_line'] === (int) $args['end_line'] ) {
					return $b;
				}
			}
			return null;
		}
		$units = array_unique( array_column( $blocks, 'unit_id' ) );
		return 1 === count( $blocks ) && 1 === count( $units ) ? $blocks[0] : null;
	}

	/**
	 * The adapter that can write a unit, or null.
	 *
	 * @param string $unit_id Unit id.
	 * @return array{0:CodeSourceAdapter&WritableCodeSource,1:string}|null Adapter and native id.
	 */
	private function writer( string $unit_id ): ?array {
		$source  = explode( ':', $unit_id, 2 )[0];
		$adapter = $this->adapters[ $source ] ?? null;
		if ( ! CodeBlocks::writable( $source ) || ! $adapter instanceof WritableCodeSource ) {
			return null;
		}
		$native = (string) substr( $unit_id, strlen( $source ) + 1 );
		// A unit whose source is not what the site prints (it is compiled from it) is left for its own editor.
		if ( method_exists( $adapter, 'compiled' ) && $adapter->compiled( $native ) ) {
			return null;
		}
		return array( $adapter, $native );
	}

	/**
	 * Offered when the finding names one block in code Strata can edit and the user may change.
	 *
	 * @param Finding $f Finding.
	 */
	public function offerable( Finding $f ): bool {
		$b = $this->target( $f, array() );
		return null !== $b && null !== $this->writer( $b['unit_id'] ) && null === CodeAccess::refusal( $b['unit_id'] );
	}

	/**
	 * Why the block cannot be deleted now, or null when it can. Reads the unit once and keeps what it read
	 * for the snapshot.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function refusal( Finding $f, array $args ): ?string {
		$this->pending = null;
		$b             = $this->target( $f, $args );
		if ( null === $b ) {
			return __( 'Strata cannot tell which lines to delete. Run a new scan and try again.', 'strata-site-audit' );
		}
		// The theme rule is about reading; Strata never writes theme files, and the writer check below says so.
		$why = 0 === strpos( $b['unit_id'], 'theme:' ) ? null : CodeAccess::refusal( $b['unit_id'] );
		if ( null !== $why ) {
			return CodeAccess::change_message( $why, $b['unit_id'] );
		}
		$lines  = CodeBlocks::range_text( $b['start_line'], $b['end_line'] );
		$writer = $this->writer( $b['unit_id'] );
		if ( null === $writer ) {
			if ( 0 === strpos( $b['unit_id'], 'theme:' ) ) {
				/* translators: %s: line numbers, such as 27-98. */
				return sprintf( __( 'Strata never edits theme files: open the file and delete lines %s.', 'strata-site-audit' ), $lines );
			}
			/* translators: %s: line numbers, such as 27-98. */
			return sprintf( __( 'Strata cannot edit where this code is stored. Open it in its own editor and delete lines %s.', 'strata-site-audit' ), $lines );
		}
		list( $adapter, $native ) = $writer;
		$unit                     = $adapter->get_unit( $native );
		if ( null === $unit ) {
			return __( 'This code no longer exists, so nothing was deleted.', 'strata-site-audit' );
		}
		if ( null !== $unit->file ) {
			/* translators: %s: line numbers, such as 27-98. */
			return sprintf( __( 'Strata never edits files: open the file and delete lines %s.', 'strata-site-audit' ), $lines );
		}
		$changed = __( 'This code changed after the scan, so Strata deleted nothing. Run a new scan to see the current lines.', 'strata-site-audit' );
		$before  = $adapter->read_code( $native );
		if ( null === $before || '' === $b['code_hash'] ) {
			return $changed;
		}
		if ( CodeBlocks::hash( $unit->code ) !== $b['code_hash'] || CodeBlocks::count_lines( $before ) !== CodeBlocks::count_lines( $unit->code ) ) {
			// Edited since the scan (often by an earlier fix in the same unit): find the block by its exact text.
			$moved = $this->relocate( $b, $before, $unit->code );
			if ( is_string( $moved ) ) {
				return $moved;
			}
			$b = $moved;
		}
		$after = CodeBlocks::remove_lines( $before, $b['start_line'], $b['end_line'] );
		if ( null === $after ) {
			return $changed;
		}
		$this->pending = array(
			'block'   => $b,
			'adapter' => $adapter,
			'native'  => $native,
			'label'   => $unit->label,
			'before'  => $before,
			'after'   => $after,
		);
		return null;
	}

	/**
	 * The block at the lines where its exact text, as the scan saw it, is now; or why it cannot be found. The
	 * scan's copy of the unit must still match the fingerprint in the finding, the block must hold more than
	 * blank lines, and its text must appear exactly once in the scan's copy and exactly once in the current code.
	 *
	 * @param array{unit_id:string,start_line:int,end_line:int,code_hash:string,label:string} $b       Block.
	 * @param string                                                                          $current Code now.
	 * @param string                                                                          $shown   The unit's code now as the scan would read it (same lines), when it differs from what is stored.
	 * @return array{unit_id:string,start_line:int,end_line:int,code_hash:string,label:string}|string
	 */
	private function relocate( array $b, string $current, string $shown = '' ) {
		$scanned = $this->assets->scanned_code( $b['unit_id'], $b['code_hash'] );
		$text    = null === $scanned ? null : CodeBlocks::slice( $scanned, $b['start_line'], $b['end_line'] );
		if ( null === $text || '' === trim( $text ) ) {
			return __( 'This code changed after the scan, and Strata no longer has the copy the scan saw, so it cannot find the lines again. Nothing was deleted. Run a new scan to see the current lines.', 'strata-site-audit' );
		}
		// The scan saw this text more than once: if one copy is gone, Strata cannot tell whether the one left is
		// the copy the finding names or the copy the user kept.
		if ( count( CodeBlocks::find_lines( $scanned, $text ) ) > 1 ) {
			return __( 'This code changed since the scan and Strata cannot tell which copy to delete. Scan again.', 'strata-site-audit' );
		}
		$found = CodeBlocks::find_lines( $current, $text );
		// Some sources store their code with a placeholder the scan replaces (Elementor's "selector"): the text
		// the scan saw is then never in the stored code. The unit as it reads now has the same lines as the
		// stored code, so the block's place in it is its place in what is stored.
		if ( array() === $found && '' !== $shown && $shown !== $current && CodeBlocks::count_lines( $shown ) === CodeBlocks::count_lines( $current ) ) {
			$found = CodeBlocks::find_lines( $shown, $text );
		}
		if ( array() === $found ) {
			return __( 'The lines this finding names are no longer in the code: they were edited or deleted after the scan. Nothing was deleted. Run a new scan to see the current lines.', 'strata-site-audit' );
		}
		if ( count( $found ) > 1 ) {
			return sprintf(
				/* translators: %d: how many times the lines appear. */
				__( 'The code changed after the scan, and the lines this finding names now appear %d times, so Strata cannot tell which to delete. Nothing was deleted. Run a new scan.', 'strata-site-audit' ),
				count( $found )
			);
		}
		$length          = $b['end_line'] - $b['start_line'];
		$b['start_line'] = $found[0];
		$b['end_line']   = $found[0] + $length;
		return $b;
	}

	/**
	 * Checked in refusal().
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function can_apply( Finding $f, array $args ): bool {
		return true;
	}

	/**
	 * The whole value before the change.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 * @return array<string,mixed>
	 */
	public function snapshot( Finding $f, array $args ): array {
		if ( null === $this->pending && null !== $this->refusal( $f, $args ) ) {
			return array();
		}
		$p = (array) $this->pending;
		return array(
			'unit_id'    => $p['block']['unit_id'],
			'native_id'  => $p['native'],
			'source'     => $p['adapter']->id(),
			'label'      => $p['label'],
			'start_line' => $p['block']['start_line'],
			'end_line'   => $p['block']['end_line'],
			'before'     => PlaceSnapshot::encode( $p['before'] ),
			'encoding'   => PlaceSnapshot::ENCODING,
			'finding_id' => $f->id,
		);
	}

	/**
	 * Deletes the lines.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function apply( Finding $f, array $args ): FixResult {
		$p             = $this->pending;
		$this->pending = null;
		if ( null === $p ) {
			return new FixResult( false, __( 'Strata could not keep a copy of the code for Undo, so nothing was changed.', 'strata-site-audit' ) );
		}
		/** @var WritableCodeSource&CodeSourceAdapter $adapter */
		$adapter = $p['adapter'];
		if ( ! $adapter->write_code( $p['native'], $p['after'] ) ) {
			/* translators: %s: name of the code. */
			return new FixResult( false, sprintf( __( 'WordPress did not save the change to "%s".', 'strata-site-audit' ), $p['label'] ) );
		}
		self::after_write( $adapter->id() );
		$now     = $adapter->read_code( $p['native'] );
		$lines   = CodeBlocks::range_text( $p['block']['start_line'], $p['block']['end_line'] );
		$message = $p['block']['start_line'] === $p['block']['end_line']
			/* translators: 1: line number, 2: name of the code. */
			? sprintf( __( 'Deleted line %1$s from "%2$s".', 'strata-site-audit' ), $lines, $p['label'] )
			/* translators: 1: line numbers, such as 27-98, 2: name of the code. */
			: sprintf( __( 'Deleted lines %1$s from "%2$s".', 'strata-site-audit' ), $lines, $p['label'] );
		if ( '' === trim( (string) $now ) ) {
			$message .= ' ' . __( 'It is now empty.', 'strata-site-audit' );
		}
		$result = new FixResult( true, $message, array( 'written' => PlaceSnapshot::fingerprint( $now ) ) );
		// Other copies of a conflict may still be listed for deletion: the finding stays open for them.
		$others            = array_diff( array_unique( array_column( self::blocks( $f ), 'unit_id' ) ), array( $p['block']['unit_id'] ) );
		$result->keep_open = count( $others ) >= 2;
		return $result;
	}

	/**
	 * Puts the code back, unless it was edited after the fix.
	 *
	 * @param array<string,mixed> $snapshot Snapshot.
	 */
	public function undo( array $snapshot ): FixResult {
		$adapter = $this->adapters[ (string) ( $snapshot['source'] ?? '' ) ] ?? null;
		$before  = PlaceSnapshot::decode( $snapshot );
		if ( ! $adapter instanceof WritableCodeSource || null === $before ) {
			return new FixResult( false, __( 'Strata cannot put this code back.', 'strata-site-audit' ) );
		}
		$native = (string) $snapshot['native_id'];
		$why    = CodeAccess::refusal( (string) $snapshot['source'] . ':' . $native );
		if ( null !== $why ) {
			return new FixResult( false, CodeAccess::change_message( $why, (string) $snapshot['source'] . ':' . $native ) );
		}
		$current = $adapter->read_code( $native );
		if ( null === $current ) {
			return new FixResult( false, __( 'This code no longer exists, so it was not put back.', 'strata-site-audit' ) );
		}
		if ( PlaceSnapshot::fingerprint( $current ) !== (string) ( $snapshot['written'] ?? '' ) ) {
			/* translators: %s: name of the code. */
			return new FixResult( false, sprintf( __( '"%s" was edited after the lines were deleted, so Strata left it as it is.', 'strata-site-audit' ), (string) ( $snapshot['label'] ?? '' ) ) );
		}
		if ( ! $adapter->write_code( $native, $before ) ) {
			/* translators: %s: name of the code. */
			return new FixResult( false, sprintf( __( 'WordPress did not save "%s".', 'strata-site-audit' ), (string) ( $snapshot['label'] ?? '' ) ) );
		}
		self::after_write( (string) $snapshot['source'] );
		/* translators: %s: name of the code. */
		return new FixResult( true, sprintf( __( 'The deleted lines are back in "%s".', 'strata-site-audit' ), (string) ( $snapshot['label'] ?? '' ) ) );
	}

	/**
	 * Elementor builds CSS files from its data: clear them after a change.
	 *
	 * @param string $source Source id.
	 */
	private static function after_write( string $source ): void {
		if ( 0 === strpos( $source, 'elementor-' ) ) {
			RemoveGlobalFixer::clear_elementor_cache();
		}
	}
}
