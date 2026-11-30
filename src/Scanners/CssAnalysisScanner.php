<?php
/**
 * CSS analysis scanner.
 *
 * @package Strata
 */

namespace Strata\Scanners;

defined( 'ABSPATH' ) || exit;

use Strata\Analysis\CodeBlocks;
use Strata\Analysis\CssAnalyzer;
use Strata\Contracts\ResumableFinalize;
use Strata\Contracts\Scanner;
use Strata\Domain\Asset;
use Strata\Domain\Finding;
use Strata\Domain\ScanContext;
use Strata\Domain\WorkItem;

/**
 * Parses every CSS source into rules and compares them across sources.
 */
class CssAnalysisScanner implements Scanner, ResumableFinalize {
	const ID = 'css-analysis';

	/**
	 * Approximate front-end load order of CSS sources; later wins when importance and specificity tie.
	 */
	const LOAD_ORDER = array( 'theme:parent', 'theme:child', 'simple-css-js', 'wpcode', 'code-snippets', 'customizer', 'elementor-css:kit', 'elementor-css:page', 'elementor-css:element' );

	/** @var CssAnalyzer */
	private $analyzer;

	/**
	 * @param CssAnalyzer $analyzer Analyzer.
	 */
	public function __construct( CssAnalyzer $analyzer ) {
		$this->analyzer = $analyzer;
	}

	/**
	 * Scanner id.
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * Modules this one reads from.
	 *
	 * @return string[]
	 */
	public function requires(): array {
		return \Strata\Engine\ModuleCatalog::requires( self::ID );
	}

	/**
	 * One item per CSS code unit.
	 *
	 * @param ScanContext $ctx Context.
	 * @return iterable<array<string,mixed>>
	 */
	public function discover( ScanContext $ctx ): iterable {
		// Listing rows narrowed to CSS in SQL: no PHP unit and no PHP facts are read.
		foreach ( $ctx->assets()->code_unit_rows( $ctx->scan_id(), 'css' ) as $row ) {
			if ( ! empty( $row['meta']['enabled'] ) && ! self::is_editor_only( $row['key'] ) ) {
				yield array( 'asset_id' => $row['id'] );
			}
		}
	}

	/**
	 * Parses one unit.
	 *
	 * @param WorkItem    $item Item.
	 * @param ScanContext $ctx  Context.
	 */
	public function process( WorkItem $item, ScanContext $ctx ): void {
		$unit = $ctx->assets()->get( (int) $item->payload['asset_id'] );
		if ( null === $unit ) {
			return;
		}
		$source   = (string) ( $unit->meta['source'] ?? $unit->source );
		$location = (string) ( $unit->meta['location'] ?? '' );
		$code     = $ctx->assets()->code_of( $ctx->scan_id(), $unit->key );
		$hash     = (string) ( $unit->meta['code_hash'] ?? CodeBlocks::hash( $code ) );
		// A unit longer than the code inventory stores is analysed as the first part of a longer source: no
		// syntax error for where the copy ends, and no lines to delete (see CssAnalyzer::parse()).
		$parsed = $this->analyzer->parse( $code, $unit->key, ! empty( $unit->meta['truncated'] ) );
		// One asset per unit holding its rules as compact tuples; a theme can have tens of thousands
		// of declarations, and one row each made the table and finalize() grow with every scan. The eighth
		// field holds the lines to delete and whether the rule holds nested rules (see expand()).
		$rules = array();
		foreach ( $parsed['rules'] as $r ) {
			$rules[] = array( $r->selector, $r->property, $r->value, $r->important ? 1 : 0, $r->media, $r->line, $r->specificity, array( $r->block_start, $r->block_end, $r->decl_start, $r->decl_end, $r->rule_line, $r->selectors, $r->declarations, $r->nested ? 1 : 0 ) );
		}
		$ctx->assets()->add(
			$ctx->scan_id(),
			new Asset(
				'css_rules',
				$source,
				'rules:' . $unit->key,
				$unit->label,
				array(
					'unit_id'    => $unit->key,
					'unit_label' => $unit->label,
					'source'     => $source,
					'location'   => $location,
					'count'      => count( $rules ),
					'rules'      => $rules,
					'code_hash'  => $hash,
					'cut'        => ! empty( $unit->meta['truncated'] ),
				)
			)
		);
		$meta        = $unit->meta;
		$meta['css'] = array(
			'rules'           => count( $parsed['rules'] ),
			'declarations'    => $parsed['declarations'],
			'important_ratio' => $parsed['important_ratio'],
			'errors'          => $parsed['errors'],
		);
		$ctx->assets()->update_meta( (int) $unit->id, $meta );

		$base = array(
			'key'       => $unit->key,
			'unit_id'   => $unit->key,
			'label'     => $unit->label,
			'source'    => $source,
			'edit_url'  => $unit->meta['edit_url'] ?? null,
			'code_hash' => $hash,
		);
		if ( $parsed['errors'] ) {
			$ctx->report(
				new Finding(
					self::ID,
					'invalid-css',
					'warning',
					/* translators: %s: CSS source label. */
					sprintf( __( 'CSS syntax error in %s', 'strata-site-audit' ), $unit->label ),
					$base + array(
						'line'    => (int) $parsed['errors'][0]['line'],
						'message' => (string) $parsed['errors'][0]['message'],
					) + ( empty( $parsed['errors'][0]['start_line'] ) ? array() : array(
						'start_line' => (int) $parsed['errors'][0]['start_line'],
						'end_line'   => (int) $parsed['errors'][0]['end_line'],
					) ),
					(int) $unit->id,
					// The broken rule has lines of its own and Strata can edit where it is stored: offer to delete it.
					! empty( $parsed['errors'][0]['start_line'] ) && CodeBlocks::writable( $source ) ? 'remove-code-block' : null
				)
			);
		}
		if ( $parsed['declarations'] >= 10 && $parsed['important_ratio'] > 0.2 ) {
			$ctx->report(
				new Finding(
					self::ID,
					'important-heavy',
					'notice',
					/* translators: 1: percentage, 2: CSS source label. */
					sprintf( __( '%1$d%% of declarations use !important in %2$s', 'strata-site-audit' ), (int) round( $parsed['important_ratio'] * 100 ), $unit->label ),
					$base + array(
						'ratio'        => $parsed['important_ratio'],
						'declarations' => $parsed['declarations'],
					),
					(int) $unit->id
				)
			);
		}
	}

	/** Kind of the assets that hold the pass over every rule: its saved state and its results. */
	const PASS_KIND = 'css_pass';

	/** @var int css_rules assets (one per unit) read per chunk of a finalize step. */
	protected $chunk = 50;

	/**
	 * Cross-source duplicates and overrides, all in one call: the steps run without a deadline. ScanRunner
	 * calls finalize_step() instead.
	 *
	 * @param ScanContext $ctx Context.
	 */
	public function finalize( ScanContext $ctx ): void {
		$deadline = $ctx->deadline();
		$ctx->set_deadline( null );
		try {
			$cursor = 0;
			do {
				$cursor = $this->finalize_step( $ctx, $cursor );
			} while ( null !== $cursor );
		} finally {
			$ctx->set_deadline( $deadline );
		}
	}

	/**
	 * One finalize step, until the batch deadline. Reads every unit's rules once, a chunk of units at a time,
	 * into the maps the findings need (state saved between steps), then reports duplicate and overridden
	 * rules and stores the equal-importance fights (for the Conflicts scanner) and the unit and selector pairs
	 * (for the Pro unused selector check), so neither reads every rule again.
	 *
	 * The saved state holds its own position (the last css_rules asset id read, -1 once every unit is read)
	 * and a done mark after the findings, and a step resumes from that, not from the runner's cursor: the
	 * host can kill a request after the state was saved and before the runner saved its cursor, and the
	 * replayed step must not read a chunk twice. The runner's cursor only says whether to start over (0).
	 *
	 * @param ScanContext $ctx    Context.
	 * @param int         $cursor 0 to start; otherwise what the previous step returned.
	 * @throws \RuntimeException When the state cannot be saved (the database refused the row).
	 */
	public function finalize_step( ScanContext $ctx, int $cursor ): ?int {
		$state = 0 === $cursor ? null : $this->load_pass( $ctx, 'state' );
		if ( null !== $state && ! empty( $state['done'] ) ) {
			return null; // A replay of the step that finished.
		}
		if ( null === $state || ! isset( $state['cursor'] ) ) {
			$state = self::empty_pass();
		}
		$position = (int) $state['cursor'];
		$handled  = 0;
		while ( $position >= 0 ) {
			if ( ( $handled > 0 || ! $ctx->must_progress() ) && $this->out_of_time( $ctx ) ) {
				return $this->pause( $ctx, $state, $position, $handled, $cursor );
			}
			++$handled;
			$units = $ctx->assets()->page_by_kind( $ctx->scan_id(), 'css_rules', $position, $this->chunk );
			if ( array() === $units ) {
				$position = -1;
				break;
			}
			foreach ( $units as $unit ) {
				self::add_to_pass( $state, self::expand( $unit ) );
				$position = (int) $unit->id;
			}
		}
		if ( ( $handled > 0 || ! $ctx->must_progress() ) && $this->out_of_time( $ctx ) ) {
			return $this->pause( $ctx, $state, $position, $handled, $cursor );
		}
		$groups = self::filter_groups( $state['groups'] );
		$this->report_duplicates( $ctx, $state['blocks'], $state['origins'], (array) ( $state['units'] ?? array() ), (array) ( $state['spans'] ?? array() ) );
		$this->report_overrides( $ctx, $groups );
		$this->store_pass( $ctx, 'fights', array( 'fights' => self::fights_of( $groups ) ) );
		$this->store_pass( $ctx, 'selectors', array( 'pairs' => array_values( $state['pairs'] ) ) );
		$this->store_pass(
			$ctx,
			'state',
			array(
				'done'   => true,
				'cursor' => -1,
			)
		);
		return null;
	}

	/**
	 * Stops a step for time: saves the state with its position when the step did work, and returns the
	 * cursor for the runner.
	 *
	 * @param ScanContext          $ctx      Context.
	 * @param array<string, mixed> $state    Pass state.
	 * @param int                  $position Last css_rules asset id read, or -1 once every unit is read.
	 * @param int                  $handled  Chunks this step read.
	 * @param int                  $cursor   Cursor the step was given.
	 */
	private function pause( ScanContext $ctx, array $state, int $position, int $handled, int $cursor ): int {
		if ( 0 === $handled ) {
			return $cursor;
		}
		$state['cursor'] = $position;
		$this->store_pass( $ctx, 'state', $state );
		return $position;
	}

	/**
	 * Whether the batch deadline has passed.
	 *
	 * @param ScanContext $ctx Context.
	 */
	protected function out_of_time( ScanContext $ctx ): bool {
		$deadline = $ctx->deadline();
		return null !== $deadline && microtime( true ) >= $deadline;
	}

	/**
	 * The maps of the pass over every rule, empty.
	 *
	 * @return array{cursor: int, blocks: array<string, array<string, string[]>>, origins: array<string, string>, groups: array<string, array<string, mixed>>, pairs: array<string, array<string, mixed>>, units: array<string, array<int, string>>, spans: array<string, array<string, array<int, int>>>}
	 */
	private static function empty_pass(): array {
		return array(
			'cursor'  => 0,
			'blocks'  => array(),
			'origins' => array(),
			'groups'  => array(),
			'pairs'   => array(),
			'units'   => array(),
			'spans'   => array(),
		);
	}

	/**
	 * Adds expanded rules to the pass: declaration blocks per media and selector, each unit's origin, the
	 * per-property groups (see groups()) and the first line of each unit and selector pair.
	 *
	 * @param array<string, mixed>          $state Pass state.
	 * @param iterable<array<string,mixed>> $rules Expanded rules (see rules()).
	 */
	private static function add_to_pass( array &$state, iterable $rules ): void {
		foreach ( $rules as $m ) {
			$scope                             = self::reach( $m ) . $m['media'] . '|' . $m['selector'];
			$state['origins'][ $m['unit_id'] ] = self::origin( $m );
			$state['units'][ $m['unit_id'] ]   = array( (string) $m['unit_label'], (string) $m['source'], (string) ( $m['location'] ?? '' ), (string) ( $m['code_hash'] ?? '' ), empty( $m['cut'] ) ? '' : '1' );
			// A rule that holds nested rules is more than its own declarations, and the nested rules are not
			// read: it is never called a copy of another rule. Its own declarations are still compared below.
			if ( empty( $m['nested'] ) ) {
				$state['blocks'][ $scope ][ $m['unit_id'] ][] = $m['property'] . ':' . self::norm( (string) $m['value'] ) . ( $m['important'] ? '!' : '' );
				self::add_span( $state, $scope, $m );
			}
			self::add_to_groups( $state['groups'], $m );
			$selector = trim( (string) $m['selector'] );
			$key      = (string) $m['unit_id'] . '|' . $selector;
			if ( '' !== $selector && ! isset( $state['pairs'][ $key ] ) ) {
				$whole                  = 1 === (int) $m['selectors'];
				$state['pairs'][ $key ] = array(
					'selector'   => $selector,
					'unit_id'    => (string) $m['unit_id'],
					'unit_label' => (string) $m['unit_label'],
					'line'       => (int) $m['line'],
					'start_line' => $whole ? (int) $m['block_start'] : 0,
					'end_line'   => $whole ? (int) $m['block_end'] : 0,
					'code_hash'  => (string) ( $m['code_hash'] ?? '' ),
				);
			}
		}
	}

	/**
	 * Records which rule of a unit a media and selector pair comes from, for the lines of a duplicate copy:
	 * [block start, block end, rule line, selectors, declarations, declarations seen]. A pair spread over
	 * two rules of one unit gets no lines (block start -1).
	 *
	 * @param array<string, mixed> $state Pass state.
	 * @param string               $scope media|selector, after the unit's reach().
	 * @param array<string, mixed> $m     Expanded rule.
	 */
	private static function add_span( array &$state, string $scope, array $m ): void {
		$unit = (string) $m['unit_id'];
		$span = $state['spans'][ $scope ][ $unit ] ?? null;
		if ( null === $span ) {
			$state['spans'][ $scope ][ $unit ] = array( (int) $m['block_start'], (int) $m['block_end'], (int) $m['rule_line'], (int) $m['selectors'], (int) $m['declarations'], 1 );
			return;
		}
		if ( $span[2] !== (int) $m['rule_line'] ) {
			$span[0] = -1;
		}
		++$span[5];
		$state['spans'][ $scope ][ $unit ] = $span;
	}

	/**
	 * A stored part of the pass, or null when the scan has none.
	 *
	 * @param ScanContext $ctx  Context.
	 * @param string      $part state, fights or selectors.
	 * @return array<string, mixed>|null
	 */
	private function load_pass( ScanContext $ctx, string $part ): ?array {
		return self::stored( $ctx, $part );
	}

	/**
	 * A stored part of the pass for the context's scan, or null when it has none.
	 *
	 * @param ScanContext $ctx  Context.
	 * @param string      $part state, fights or selectors.
	 * @return array<string, mixed>|null
	 */
	private static function stored( ScanContext $ctx, string $part ): ?array {
		$asset = $ctx->assets()->find( $ctx->scan_id(), self::PASS_KIND, 'pass:' . $part );
		return null === $asset || array() === $asset->meta ? null : $asset->meta;
	}

	/**
	 * Saves a part of the pass, replacing what was stored. Throws when the database refuses the row (a very
	 * large state over MySQL's max_allowed_packet, for example), so the step reports an error instead of
	 * going on as if it had been saved.
	 *
	 * @param ScanContext          $ctx   Context.
	 * @param string               $part  state, fights or selectors.
	 * @param array<string, mixed> $value Value.
	 * @throws \RuntimeException When the row cannot be written.
	 */
	private function store_pass( ScanContext $ctx, string $part, array $value ): void {
		$key = 'pass:' . $part;
		$id  = $ctx->assets()->find_id( $ctx->scan_id(), self::PASS_KIND, $key );
		if ( 0 === $id ) {
			$id = $ctx->assets()->add( $ctx->scan_id(), new Asset( self::PASS_KIND, self::ID, $key, $part, array() ) );
		}
		if ( 0 === $id || ! $ctx->assets()->update_meta( $id, $value ) ) {
			/* translators: %s: part of the CSS analysis, such as state or fights. */
			throw new \RuntimeException( sprintf( __( 'The CSS analysis could not save its %s.', 'strata-site-audit' ), $part ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text: the admin shows it as text.
		}
	}

	/**
	 * Duplicate rule findings: the same declarations for the same media and selector in units of different
	 * origins that apply to the same pages (see reach()).
	 *
	 * Each copy is listed with the lines of its rule when the rule holds only that selector and those
	 * declarations, so deleting it removes exactly the copy.
	 *
	 * @param ScanContext                                   $ctx     Context.
	 * @param array<string, array<string, string[]>>        $blocks  Declarations by media|selector and unit.
	 * @param array<string, string>                         $origins Origin by unit.
	 * @param array<string, array<int, string>>             $unit_info Label, source, location, code hash and '1' for a unit read only in part, by unit.
	 * @param array<string, array<string, array<int, int>>> $spans   Rule lines by media|selector and unit (see add_span()).
	 */
	private function report_duplicates( ScanContext $ctx, array $blocks, array $origins, array $unit_info = array(), array $spans = array() ): void {
		foreach ( $blocks as $scope => $units ) {
			if ( count( $units ) < 2 ) {
				continue;
			}
			$by_block = array();
			foreach ( $units as $unit_id => $decls ) {
				sort( $decls );
				$by_block[ implode( ';', $decls ) ][] = (string) $unit_id;
			}
			foreach ( $by_block as $block => $ids ) {
				$distinct = array_unique(
					array_map(
						static function ( $id ) use ( $origins ) {
							return $origins[ $id ];
						},
						$ids
					)
				);
				if ( count( $distinct ) < 2 ) {
					continue;
				}
				list( $media, $selector ) = explode( '|', (string) preg_replace( '/^doc:[^|]*\|/', '', (string) $scope ), 2 );
				$copies                   = array();
				// A unit read only in part may set the selector again in the part not read, so its copy may not
				// be the same rule after all: no copy, of any unit, is offered for deletion beside it.
				$partial = false;
				foreach ( $ids as $id ) {
					$partial = $partial || ! empty( $unit_info[ $id ][4] );
				}
				foreach ( $ids as $id ) {
					$info     = $unit_info[ $id ] ?? array( $id, '', '', '' );
					$span     = $spans[ $scope ][ $id ] ?? array( 0, 0, 0, 1, 0, 0 );
					$whole    = ! $partial && $span[0] > 0 && 1 === $span[3] && $span[4] === $span[5];
					$copies[] = array(
						'unit_id'    => $id,
						'label'      => $info[0],
						'source'     => $info[1],
						'location'   => $info[2],
						'line'       => $span[2],
						'start_line' => $whole ? $span[0] : 0,
						'end_line'   => $whole ? $span[1] : 0,
						'code_hash'  => $info[3],
					);
				}
				$ctx->report(
					new Finding(
						self::ID,
						'duplicate-rule',
						'notice',
						/* translators: %s: selector. */
						sprintf( __( 'The same %s rule is written in more than one place', 'strata-site-audit' ), $selector ),
						array(
							'key'      => sha1( $scope . '|' . $block ),
							'selector' => $selector,
							'media'    => $media,
							'units'    => $ids,
							'copies'   => $copies,
						),
						null,
						null,
						count( $ids )
					)
				);
			}
		}
	}

	/**
	 * Overridden declaration findings: groups where exactly one unit uses !important.
	 *
	 * @param ScanContext                              $ctx    Context.
	 * @param array<int,array<string,mixed>> $groups Groups (see groups()).
	 */
	private function report_overrides( ScanContext $ctx, array $groups ): void {
		// Which selectors each losing declaration is dead for, per rule, so a loser can say whether its
		// declaration, or its whole rule, never applies.
		$dead = array();
		foreach ( $groups as $g ) {
			$important = array_filter(
				$g['entries'],
				static function ( $e ) {
					return $e['important'];
				}
			);
			if ( 1 !== count( $important ) ) {
				continue;
			}
			$winner = reset( $important );
			foreach ( $g['entries'] as $e ) {
				if ( $e['unit_id'] !== $winner['unit_id'] ) {
					$dead[ $e['unit_id'] . '|' . ( $e['b'][4] ?? 0 ) ][ $g['property'] . '|' . $e['line'] ][ $g['selector'] ] = true;
				}
			}
		}
		foreach ( $groups as $g ) {
			$important = array_filter(
				$g['entries'],
				static function ( $e ) {
					return $e['important'];
				}
			);
			if ( 1 !== count( $important ) ) {
				continue;
			}
			$winner = reset( $important );
			$losers = array_values(
				array_filter(
					$g['entries'],
					static function ( $e ) use ( $winner ) {
						return $e['unit_id'] !== $winner['unit_id'];
					}
				)
			);
			unset( $winner['b'] );
			foreach ( $losers as $i => $e ) {
				$losers[ $i ] = self::dead_block( $e, (string) $g['property'], $dead[ $e['unit_id'] . '|' . ( $e['b'][4] ?? 0 ) ] ?? array() );
			}
			$ctx->report(
				new Finding(
					self::ID,
					'overridden-declaration',
					'notice',
					/* translators: 1: property, 2: selector. */
					sprintf( __( '%1$s on %2$s is overridden by an !important rule elsewhere', 'strata-site-audit' ), $g['property'], $g['selector'] ),
					array(
						'key'      => sha1( ( $g['reach'] ?? '' ) . $g['media'] . '|' . $g['selector'] . '|' . $g['property'] ),
						'selector' => $g['selector'],
						'property' => $g['property'],
						'media'    => $g['media'],
						'winner'   => $winner,
						'losers'   => $losers,
					),
					null,
					null,
					count( $g['entries'] )
				)
			);
		}
	}

	/**
	 * A losing entry with the lines to delete: the whole rule when every declaration in it is dead for every
	 * selector it has, else the declaration's own lines when it is dead for every selector, else none.
	 *
	 * @param array<string, mixed>               $e        Group entry.
	 * @param string                             $property Property of the entry's group.
	 * @param array<string, array<string, bool>> $dead     Dead selectors by property|line, for the entry's rule.
	 * @return array<string, mixed>
	 */
	private static function dead_block( array $e, string $property, array $dead ): array {
		$b = (array) ( $e['b'] ?? array() );
		unset( $e['b'] );
		$selectors = max( 1, (int) ( $b[5] ?? 1 ) );
		$full      = 0;
		foreach ( $dead as $sel ) {
			if ( count( $sel ) >= $selectors ) {
				++$full;
			}
		}
		$mine  = count( $dead[ $property . '|' . $e['line'] ] ?? array() ) >= $selectors;
		$whole = $mine && $full >= (int) ( $b[6] ?? 1 ) && (int) ( $b[0] ?? 0 ) > 0;
		if ( $whole ) {
			$e['start_line'] = (int) $b[0];
			$e['end_line']   = (int) $b[1];
		} elseif ( $mine && (int) ( $b[2] ?? 0 ) > 0 ) {
			$e['start_line'] = (int) $b[2];
			$e['end_line']   = (int) $b[3];
		} else {
			$e['start_line'] = 0;
			$e['end_line']   = 0;
		}
		$e['whole_rule'] = $whole;
		return $e;
	}

	/**
	 * Every rule of the scan, one unit at a time, expanded to the keyed shape the analysis reads
	 * (selector, property, value, important, media, line, specificity, unit_id, unit_label, source, location,
	 * code_hash, and the lines to delete: block_start/block_end for the whole rule, decl_start/decl_end for the
	 * declaration, rule_line, selectors and declarations of its rule, and nested when it holds nested rules).
	 * Units are read in pages so no more than one unit's rules are decoded at once.
	 *
	 * @param ScanContext $ctx Context.
	 * @return iterable<array<string,mixed>>
	 */
	public static function rules( ScanContext $ctx ): iterable {
		foreach ( $ctx->assets()->each_by_kind( $ctx->scan_id(), 'css_rules' ) as $unit ) {
			yield from self::expand( $unit );
		}
	}

	/**
	 * One css_rules asset's rules in the keyed shape of rules().
	 *
	 * @param Asset $unit css_rules asset.
	 * @return iterable<array<string,mixed>>
	 */
	private static function expand( Asset $unit ): iterable {
		$m = $unit->meta;
		foreach ( (array) ( $m['rules'] ?? array() ) as $t ) {
			$b = isset( $t[7] ) && is_array( $t[7] ) ? $t[7] : array();
			yield array(
				'selector'     => (string) ( $t[0] ?? '' ),
				'property'     => (string) ( $t[1] ?? '' ),
				'value'        => (string) ( $t[2] ?? '' ),
				'important'    => ! empty( $t[3] ),
				'media'        => (string) ( $t[4] ?? '' ),
				'line'         => (int) ( $t[5] ?? 0 ),
				'specificity'  => $t[6] ?? array( 0, 0, 0 ),
				'unit_id'      => (string) ( $m['unit_id'] ?? '' ),
				'unit_label'   => (string) ( $m['unit_label'] ?? ( $m['unit_id'] ?? '' ) ),
				'source'       => (string) ( $m['source'] ?? $unit->source ),
				'location'     => (string) ( $m['location'] ?? '' ),
				'code_hash'    => (string) ( $m['code_hash'] ?? '' ),
				'cut'          => ! empty( $m['cut'] ),
				'block_start'  => (int) ( $b[0] ?? 0 ),
				'block_end'    => (int) ( $b[1] ?? 0 ),
				'decl_start'   => (int) ( $b[2] ?? 0 ),
				'decl_end'     => (int) ( $b[3] ?? 0 ),
				'rule_line'    => (int) ( $b[4] ?? 0 ),
				'selectors'    => (int) ( $b[5] ?? 1 ),
				'declarations' => (int) ( $b[6] ?? 1 ),
				'nested'       => ! empty( $b[7] ),
			);
		}
	}

	/**
	 * Unique unit and selector pairs of the scan's rules, with the first line each appears on, in rule order:
	 * stored by the finalize pass, or read from the rules when the scan has no stored pass.
	 *
	 * @param ScanContext $ctx Context.
	 * @return array<int, array{selector: string, unit_id: string, unit_label: string, line: int, start_line?: int, end_line?: int, code_hash?: string}>
	 */
	public static function selector_pairs( ScanContext $ctx ): array {
		$stored = self::stored( $ctx, 'selectors' );
		if ( null !== $stored ) {
			return array_values( (array) ( $stored['pairs'] ?? array() ) );
		}
		$state = self::empty_pass();
		self::add_to_pass( $state, self::rules( $ctx ) );
		return array_values( $state['pairs'] );
	}

	/**
	 * Groups of the same media, selector and property set to different values in different units that apply to
	 * the same pages (see reach()).
	 *
	 * @param iterable<array<string,mixed>> $rules Expanded rules (see rules()).
	 * @return array<int,array{media:string,selector:string,property:string,entries:array<int,array<string,mixed>>}>
	 */
	public static function groups( iterable $rules ): array {
		$groups = array();
		foreach ( $rules as $m ) {
			self::add_to_groups( $groups, $m );
		}
		return self::filter_groups( $groups );
	}

	/**
	 * Adds one expanded rule to the per-property groups. A unit's entry is the declaration that wins inside the
	 * unit, as the browser reads it: every rule of the unit that sets the property is weighed, a later rule
	 * replaces an earlier one, and a rule without !important never replaces one that has it.
	 *
	 * The rules of a unit read only in part take no part: the part not read may set the property again, so
	 * what the unit sets is not known, and neither is who wins or loses beside it. Such a unit is in no
	 * overridden finding and on no side of a fight. Its rules are still compared as copies (duplicate rules).
	 *
	 * @param array<string, array<string, mixed>> $groups Groups by reach, media, selector and property.
	 * @param array<string, mixed>                $m      Expanded rule.
	 */
	private static function add_to_groups( array &$groups, array $m ): void {
		if ( ! empty( $m['cut'] ) ) {
			return;
		}
		$reach = self::reach( $m );
		$key   = $reach . $m['media'] . '|' . $m['selector'] . '|' . $m['property'];
		if ( ! isset( $groups[ $key ] ) ) {
			$groups[ $key ] = array(
				'reach'    => $reach,
				'media'    => (string) $m['media'],
				'selector' => (string) $m['selector'],
				'property' => (string) $m['property'],
				'entries'  => array(),
			);
		}
		if ( ! $m['important'] && ! empty( $groups[ $key ]['entries'][ $m['unit_id'] ]['important'] ) ) {
			return;
		}
		$groups[ $key ]['entries'][ $m['unit_id'] ] = array(
			'unit_id'   => (string) $m['unit_id'],
			'label'     => (string) ( $m['unit_label'] ?? $m['unit_id'] ),
			'source'    => (string) $m['source'],
			'location'  => (string) ( $m['location'] ?? '' ),
			'value'     => (string) $m['value'],
			'important' => (bool) $m['important'],
			'line'      => (int) $m['line'],
			'rank'      => self::load_rank( (string) $m['source'], (string) ( $m['location'] ?? '' ) ),
		) + self::entry_block( $m );
	}

	/**
	 * Lines of one declaration for a group entry: start_line and end_line name what to delete to take the
	 * declaration out (its whole rule when it is the rule's only declaration and selector), and the rule's
	 * own figures let report_overrides() widen that to the rule.
	 *
	 * @param array<string, mixed> $m Expanded rule.
	 * @return array<string, mixed>
	 */
	private static function entry_block( array $m ): array {
		$alone = 1 === (int) ( $m['selectors'] ?? 1 ) && 1 === (int) ( $m['declarations'] ?? 1 );
		$start = $alone && (int) ( $m['block_start'] ?? 0 ) > 0 ? (int) $m['block_start'] : (int) ( $m['decl_start'] ?? 0 );
		$end   = $alone && (int) ( $m['block_start'] ?? 0 ) > 0 ? (int) $m['block_end'] : (int) ( $m['decl_end'] ?? 0 );
		return array(
			'start_line' => $start,
			'end_line'   => $end,
			'code_hash'  => (string) ( $m['code_hash'] ?? '' ),
			// The rule's figures, read by report_overrides() and dropped from what is stored or reported.
			'b'          => array( (int) ( $m['block_start'] ?? 0 ), (int) ( $m['block_end'] ?? 0 ), (int) ( $m['decl_start'] ?? 0 ), (int) ( $m['decl_end'] ?? 0 ), (int) ( $m['rule_line'] ?? 0 ), (int) ( $m['selectors'] ?? 1 ), (int) ( $m['declarations'] ?? 1 ) ),
		);
	}

	/**
	 * The groups set to different values in different origins.
	 *
	 * @param array<string, array<string, mixed>> $groups Groups by reach, media, selector and property.
	 * @return array<int,array{media:string,selector:string,property:string,entries:array<int,array<string,mixed>>}>
	 */
	private static function filter_groups( array $groups ): array {
		$out = array();
		foreach ( $groups as $g ) {
			if ( count( $g['entries'] ) < 2 ) {
				continue;
			}
			$values  = array_unique(
				array_map(
					static function ( $e ) {
						return self::norm( $e['value'] );
					},
					$g['entries']
				)
			);
			$origins = array_unique(
				array_map(
					static function ( $e ) {
						return $e['source'] . ':' . $e['location'];
					},
					$g['entries']
				)
			);
			if ( count( $values ) < 2 || count( $origins ) < 2 ) {
				continue;
			}
			$g['entries'] = array_values( $g['entries'] );
			$out[]        = $g;
		}
		return $out;
	}

	/**
	 * Groups where importance is equal, so only load order decides. Used by the Conflicts scanner. Stored by
	 * the finalize pass; read from the rules when the scan has no stored pass.
	 *
	 * @param ScanContext $ctx Context.
	 * @return array<int,array<string,mixed>>
	 */
	public static function fights( ScanContext $ctx ): array {
		$stored = self::stored( $ctx, 'fights' );
		if ( null !== $stored ) {
			return array_values( (array) ( $stored['fights'] ?? array() ) );
		}
		return self::fights_of( self::groups( self::rules( $ctx ) ) );
	}

	/**
	 * The equal-importance groups among filtered groups, entries in load order, with the cascade winner.
	 *
	 * @param array<int,array<string,mixed>> $groups Groups (see groups()).
	 * @return array<int,array<string,mixed>>
	 */
	private static function fights_of( array $groups ): array {
		$out = array();
		foreach ( $groups as $g ) {
			$imp = array_unique( array_column( $g['entries'], 'important' ) );
			if ( count( $imp ) > 1 ) {
				continue;
			}
			$entries = array();
			foreach ( $g['entries'] as $e ) {
				unset( $e['b'] );
				$entries[] = $e;
			}
			usort(
				$entries,
				static function ( $a, $b ) {
					return $a['rank'] <=> $b['rank'];
				}
			);
			$g['entries'] = $entries;
			$last         = end( $entries );
			$prev         = prev( $entries );
			$g['winner']  = false !== $prev && $prev['rank'] === $last['rank'] ? null : $last;
			$out[]        = $g;
		}
		return $out;
	}

	/**
	 * Position in LOAD_ORDER; unknown sources load in the middle.
	 *
	 * @param string $source   Source id.
	 * @param string $location Location.
	 */
	public static function load_rank( string $source, string $location ): int {
		$candidates = array( $source . ':' . $location, $source );
		foreach ( $candidates as $c ) {
			$i = array_search( $c, self::LOAD_ORDER, true );
			if ( false !== $i ) {
				return (int) $i;
			}
		}
		return 4;
	}

	/**
	 * Stylesheets that only style the admin or the block editor.
	 *
	 * @param string $unit_id Unit id.
	 */
	public static function is_editor_only( string $unit_id ): bool {
		return 1 === preg_match( '#(^|/)(editor-style[^/]*|editor[^/]*\.css|admin[^/]*\.css)$#i', $unit_id );
	}

	/**
	 * The pages a unit's CSS applies to, as a key prefix: '' for the whole site, "doc:<post>|" for the page
	 * CSS and the element CSS of one Elementor document, which load with that document only.
	 *
	 * Rules are compared only with rules of the same reach. A declaration is always overridden, a rule is a
	 * second copy, or load order settles a value only when both sides apply to the same pages: across reaches
	 * the advice to delete one side would change every page the other side does not cover.
	 *
	 * @param array<string,mixed> $m Rule meta: source, location and unit_id ("elementor-css:<post>[:<node>]").
	 */
	private static function reach( array $m ): string {
		if ( 'elementor-css' !== (string) $m['source'] || ! in_array( (string) ( $m['location'] ?? '' ), array( 'page', 'element' ), true ) ) {
			return '';
		}
		$parts = explode( ':', (string) $m['unit_id'], 3 );
		return 'doc:' . ( isset( $parts[1] ) && ctype_digit( $parts[1] ) ? $parts[1] : sha1( (string) $m['unit_id'] ) ) . '|';
	}

	/**
	 * Where a unit comes from; duplicates inside one origin are ignored.
	 *
	 * @param array<string,mixed> $m Rule meta.
	 */
	private static function origin( array $m ): string {
		return (string) $m['source'] . ':' . (string) ( $m['location'] ?? '' );
	}

	/**
	 * Value normalized for comparison.
	 *
	 * @param string $value Value.
	 */
	private static function norm( string $value ): string {
		return strtolower( (string) preg_replace( '/\s+/', ' ', trim( $value ) ) );
	}
}
