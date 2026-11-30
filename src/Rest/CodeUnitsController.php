<?php
/**
 * Code units endpoints.
 *
 * @package Strata
 */

namespace Strata\Rest;

defined( 'ABSPATH' ) || exit;

use WP_REST_Request;

use Strata\Adapters\Code\CodeAccess;
use Strata\Admin\EditorJump;
use Strata\Analysis\CodeBlocks;
use Strata\Analysis\Recommendations;
use Strata\Analysis\SourceRank;
use Strata\Domain\Asset;
use Strata\Domain\Finding;
use Strata\Fixes\Fixers\RemoveCodeBlockFixer;

/**
 * GET /code-units (paged), GET /code-units/counts, GET /code-units/{id} and GET /code-units/blocks (the lines a
 * finding says to delete). Code is returned as plain text data, never rendered. The code of a network snippet
 * is sent only to a user who may manage the network, and the code of a theme PHP file only to a user who may
 * open the Theme File Editor (see CodeAccess); the name and findings of such a unit go to every Strata user.
 */
final class CodeUnitsController extends BaseController {
	const TYPES = array( 'php', 'css', 'js', 'html' );

	/** Lines shown around a block, dimmed. */
	const CONTEXT = 2;

	/** Most lines of one block sent; a longer block is cut in the middle of what is shown. */
	const MAX_BLOCK_LINES = 400;

	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$filters                       = array(
			'scan_id'  => array( 'type' => 'integer' ),
			'scope'    => array(
				'type'    => 'string',
				'enum'    => array( 'custom', 'all' ),
				'default' => 'custom',
			),
			'type'     => array( 'type' => 'string' ),
			'language' => array( 'type' => 'string' ),
			'source'   => array( 'type' => 'string' ),
			'search'   => array( 'type' => 'string' ),
			'enabled'  => array( 'type' => 'string' ),
		);
		$paging                        = $this->paginate_args();
		$paging['per_page']['default'] = 100;
		$paging['per_page']['maximum'] = 500;
		$shape                         = array(
			'shape' => array(
				'type'    => 'string',
				'enum'    => array( 'full', 'light' ),
				'default' => 'full',
			),
		);
		$this->route( '/code-units', 'GET', array( $this, 'list' ), array_merge( $filters, $paging, $shape ) );
		$this->route( '/code-units/counts', 'GET', array( $this, 'counts' ), $filters );
		$this->route( '/code-units/(?P<id>\d+)', 'GET', array( $this, 'get' ) );
		$this->route(
			'/code-units/blocks',
			'GET',
			array( $this, 'blocks' ),
			array(
				'finding_id' => array(
					'type'     => 'integer',
					'required' => true,
				),
			)
		);
	}

	/**
	 * A page of units without their code, filtered and in screen order: snippets and builder code
	 * first, then the child theme, then the parent theme, each by name.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public function list( WP_REST_Request $req ) {
		$per   = max( 1, (int) $req['per_page'] );
		$page  = max( 1, (int) $req['page'] );
		$type  = (string) ( $req->get_param( 'type' ) ?? $req->get_param( 'language' ) );
		$rows  = array_values( array_filter( $this->rows( $req, in_array( $type, self::TYPES, true ) ? $type : '' ), $this->matcher( $req, true, true ) ) );
		$total = count( $rows );
		$rows  = array_slice( $rows, ( $page - 1 ) * $per, $per );
		if ( 'light' === $req['shape'] ) {
			// What a summary table of one language needs (the CSS screen): name, source and the CSS figures.
			$rows = array_map(
				static function ( array $r ): array {
					$row = array(
						'id'     => $r['id'],
						'label'  => $r['label'],
						'source' => $r['source'],
						'meta'   => array(
							'language' => $r['meta']['language'] ?? '',
							'css'      => $r['meta']['css'] ?? null,
						),
					);
					// A unit the user may not read says so, and why, so the table can show its one line.
					return empty( $r['restricted'] ) ? $row : $row + array(
						'restricted'  => true,
						'restriction' => $r['restriction'],
					);
				},
				$rows
			);
		}
		return $this->paged( $rows, $total, $per );
	}

	/**
	 * Counts for the filter chips: each scope for the current source and search, each type for
	 * the current scope, source and search, and the sources present in the current scope.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public function counts( WP_REST_Request $req ) {
		$rows  = $this->rows( $req );
		$scope = array(
			'custom' => 0,
			'all'    => 0,
		);
		$type  = array_fill_keys( array_merge( array( 'all' ), self::TYPES ), 0 );
		$src   = array();
		$base  = $this->matcher( $req, false, false );
		$want  = 'all' === $req['scope'] ? 'all' : 'custom';
		foreach ( $rows as $r ) {
			$custom = $this->rank( $r ) < 3;
			if ( 'all' === $want || $custom ) {
				$src[ (string) $r['source'] ] = true;
			}
			if ( ! $base( $r ) ) {
				continue;
			}
			++$scope['all'];
			if ( $custom ) {
				++$scope['custom'];
			}
			if ( 'all' === $want || $custom ) {
				++$type['all'];
				$lang = (string) ( $r['meta']['language'] ?? '' );
				if ( isset( $type[ $lang ] ) ) {
					++$type[ $lang ];
				}
			}
		}
		$src = array_keys( $src );
		sort( $src );
		return $this->ok(
			array(
				'scope'   => $scope,
				'type'    => $type,
				'sources' => $src,
			)
		);
	}

	/**
	 * Every unit summary of the current view, sorted in screen order.
	 *
	 * @param WP_REST_Request $req      Request.
	 * @param string          $language Only this language, read that way in SQL, or '' for all.
	 * @return array<int,array<string,mixed>>
	 */
	private function rows( WP_REST_Request $req, string $language = '' ): array {
		$scan = $this->module_scan( $req, 'code-inventory' );
		if ( null === $scan ) {
			return array();
		}
		$rows  = array();
		$asked = array();
		foreach ( $this->c->get( 'assets' )->code_unit_rows( $scan, $language ) as $r ) {
			$r['tracking'] = array_column( (array) ( $r['meta']['tracking'] ?? array() ), 'id' );
			// Who may read is asked once for each kind of unit, not once for each row.
			$id   = self::unit_id( $r['meta'], $r['key'] );
			$kind = CodeAccess::kind( $id );
			if ( '' !== $kind && ! array_key_exists( $kind, $asked ) ) {
				$asked[ $kind ] = CodeAccess::refusal( $id );
			}
			$why    = '' === $kind ? null : $asked[ $kind ];
			$rows[] = null === $why ? $r : self::restrict( $r, $why );
		}
		usort(
			$rows,
			function ( $a, $b ) {
				$by_rank = $this->rank( $a ) - $this->rank( $b );
				return 0 !== $by_rank ? $by_rank : strnatcasecmp( (string) $a['label'], (string) $b['label'] );
			}
		);
		return $rows;
	}

	/**
	 * 0 for snippets and builder code, 1 for the child theme, 3 for the parent theme.
	 *
	 * @param array<string,mixed> $row Summary row.
	 */
	private function rank( array $row ): int {
		if ( 'theme' !== $row['source'] ) {
			return 0;
		}
		return 'child' === ( $row['meta']['location'] ?? '' ) ? 1 : 3;
	}

	/**
	 * Row filter for the request's source, search and enabled params, plus scope and type when asked.
	 *
	 * @param WP_REST_Request $req        Request.
	 * @param bool            $with_scope Apply the scope.
	 * @param bool            $with_type  Apply the type.
	 * @return callable(array<string,mixed>):bool
	 */
	private function matcher( WP_REST_Request $req, bool $with_scope, bool $with_type ): callable {
		$source  = (string) $req->get_param( 'source' );
		$search  = strtolower( trim( (string) $req->get_param( 'search' ) ) );
		$type    = (string) ( $req->get_param( 'type' ) ?? $req->get_param( 'language' ) );
		$type    = 'all' === $type ? '' : $type;
		$enabled = (string) $req->get_param( 'enabled' );
		$custom  = 'all' !== $req['scope'];
		return function ( array $r ) use ( $source, $search, $type, $enabled, $custom, $with_scope, $with_type ): bool {
			$m = $r['meta'];
			if ( '' !== $source && $source !== $r['source'] ) {
				return false;
			}
			if ( '' !== $search && false === strpos( strtolower( (string) $r['label'] ), $search ) ) {
				return false;
			}
			if ( '' !== $enabled && rest_sanitize_boolean( $enabled ) !== (bool) ( $m['enabled'] ?? false ) ) {
				return false;
			}
			if ( $with_scope && $custom && $this->rank( $r ) >= 3 ) {
				return false;
			}
			return ! ( $with_type && '' !== $type && ( $m['language'] ?? '' ) !== $type );
		};
	}

	/**
	 * One unit including code and facts.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get( WP_REST_Request $req ) {
		$a = $this->c->get( 'assets' )->get( (int) $req['id'] );
		if ( ! $a instanceof Asset || 'code_unit' !== $a->kind ) {
			return $this->error( 'strata_not_found', __( 'Not found.', 'strata-site-audit' ), 404 );
		}
		$why = CodeAccess::refusal( self::unit_id( $a->meta, $a->key ) );
		if ( null !== $why ) {
			return $this->ok( self::restrict( $this->summary( $a ), $why ) );
		}
		$out                 = $this->summary( $a );
		$out['meta']         = $a->meta;
		$out['meta']['code'] = $this->c->get( 'assets' )->code_for_unit( (int) $a->id );
		return $this->ok( $out );
	}

	/**
	 * The id the access rule is asked with. The stored key is cut when the id is long; the scan keeps the whole
	 * id in meta. A unit without it is asked by its key, which fails closed for theme files (a cut key has no
	 * stylesheet or script ending).
	 *
	 * @param array<string,mixed> $meta Unit meta.
	 * @param string              $key  Stored asset key.
	 */
	private static function unit_id( array $meta, string $key ): string {
		return isset( $meta['source'], $meta['native_id'] ) && '' !== (string) $meta['native_id'] ? $meta['source'] . ':' . $meta['native_id'] : $key;
	}

	/**
	 * A unit the user may not read the code of, for the list and for the single read alike: what the screen
	 * shows about it, minus everything read from the code (the code, its facts and hash, the tracking tags and
	 * libraries found in it, the link to its editor) and minus the path on the server (a theme file keeps its
	 * path inside the themes folder, the id the scan gave it). Its size in lines and bytes stays: a size is not
	 * the code. A CSS unit gets `meta.css` as `{ "restricted": true }` in place of its figures.
	 *
	 * @param array<string,mixed> $out A row as summary() and AssetRepository::code_unit_rows() build it.
	 * @param string              $why CodeAccess code.
	 * @return array<string,mixed>
	 */
	private static function restrict( array $out, string $why ): array {
		$keep        = array( 'source', 'native_id', 'language', 'location', 'enabled', 'priority', 'toggleable', 'lines', 'bytes' );
		$meta        = (array) $out['meta'];
		$out['meta'] = array_intersect_key( $meta, array_flip( $keep ) );
		if ( 'css' === ( $meta['language'] ?? '' ) ) {
			// The CSS screen keeps the row in its table and says why it has no figures.
			$out['meta']['css'] = array( 'restricted' => true );
		}
		if ( 'theme' === $out['source'] && isset( $meta['file'], $meta['native_id'] ) && '' !== (string) $meta['native_id'] ) {
			$out['meta']['file'] = (string) $meta['native_id'];
		}
		$out['hooks']               = 0;
		$out['tracking']            = array();
		$out['restricted']          = true;
		$out['restriction']         = $why;
		$out['restriction_message'] = CodeAccess::read_message( $why );
		return $out;
	}

	/**
	 * The blocks of code a finding says to delete, each with its lines as the scan read them (the block plus
	 * CONTEXT lines either side), whether it is the copy to keep, and whether Strata can delete it. A block in
	 * code the user may not read comes without its lines and without a link to its editor, marked `restricted`,
	 * with the CodeAccess code in `restriction`.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function blocks( WP_REST_Request $req ) {
		$findings = $this->c->get( 'findings' );
		$id       = (int) $req['finding_id'];
		$f        = $findings->get( $id );
		$scan     = $findings->scan_of( $id );
		if ( ! $f instanceof Finding || null === $scan ) {
			return $this->error( 'strata_not_found', __( 'Not found.', 'strata-site-audit' ), 404 );
		}
		$keep  = $this->keep_unit( $f );
		$codes = array();
		$out   = array();
		foreach ( RemoveCodeBlockFixer::blocks( $f ) as $b ) {
			$unit   = $b['unit_id'];
			$why    = CodeAccess::refusal( $unit );
			$locked = null !== $why;
			if ( ! isset( $codes[ $unit ] ) ) {
				$codes[ $unit ] = $this->c->get( 'assets' )->code_of( $scan, $unit );
			}
			$code   = $codes[ $unit ];
			$source = explode( ':', $unit, 2 )[0];
			$total  = substr_count( $code, "\n" ) + 1;
			$from   = max( 1, $b['start_line'] - self::CONTEXT );
			$to     = min( $total, $b['end_line'] + self::CONTEXT );
			$lines  = array();
			foreach ( $locked ? array() : CodeBlocks::lines( $code, $from, $to ) as $n => $text ) {
				$lines[] = array(
					'n'    => $n,
					'text' => $text,
					'in'   => $n >= $b['start_line'] && $n <= $b['end_line'],
				);
			}
			$clipped = count( $lines ) > self::MAX_BLOCK_LINES;
			if ( $clipped ) {
				$half  = (int) ( self::MAX_BLOCK_LINES / 2 );
				$lines = array_merge( array_slice( $lines, 0, $half ), array_slice( $lines, -$half ) );
			}
			$after = '' === $code ? null : CodeBlocks::remove_lines( $code, $b['start_line'], $b['end_line'] );
			$kept  = $unit === $keep;
			// No link to a file editor that is off or closed to this user, nor to the screen of a snippet they may not manage.
			$edit  = $locked || EditorJump::closed( $source ) ? null : $this->edit_url( $f, $unit );
			$out[] = array(
				'unit_id'     => $unit,
				'label'       => $b['label'],
				'source'      => $source,
				'start_line'  => $b['start_line'],
				'end_line'    => $b['end_line'],
				'role'        => null === $keep ? 'delete' : ( $kept ? 'keep' : 'delete' ),
				'deletable'   => ! $kept && ! $locked && CodeBlocks::writable( $source ) && '' !== $b['code_hash'],
				'restricted'  => $locked,
				'restriction' => $why,
				'file'        => 'theme' === $source,
				'edit_url'    => $edit,
				'jump_url'    => EditorJump::url( $source, $edit, $b['start_line'], $b['end_line'] ),
				'lines'       => $lines,
				'clipped'     => $clipped,
				'missing'     => '' === $code || $b['end_line'] > $total,
				'empties'     => null !== $after && '' === trim( $after ),
			);
		}
		return $this->ok( array( 'blocks' => $out ) );
	}

	/**
	 * Unit id of the copy the advice keeps, or null when the finding has no copy to keep: the recommendation's
	 * keep for conflicts, the !important winner for an overridden declaration, the keep order for duplicate CSS.
	 *
	 * @param Finding $f Finding.
	 */
	private function keep_unit( Finding $f ): ?string {
		$e = $f->evidence;
		if ( 'overridden-declaration' === $f->rule ) {
			return isset( $e['winner']['unit_id'] ) ? (string) $e['winner']['unit_id'] : null;
		}
		if ( 'duplicate-rule' === $f->rule ) {
			$copies = array_values( array_filter( (array) ( $e['copies'] ?? array() ), 'is_array' ) );
			return count( $copies ) > 1 ? (string) ( $copies[ SourceRank::keep_index( $copies ) ]['unit_id'] ?? '' ) : null;
		}
		if ( ! isset( $e['sides'] ) ) {
			return null;
		}
		$keep = Recommendations::for( $f )['keep'];
		if ( null === $keep ) {
			return null;
		}
		$named = array();
		foreach ( (array) $e['sides'] as $s ) {
			if ( is_array( $s ) && ( $s['label'] ?? '' ) === $keep['label'] && ( $s['source'] ?? '' ) === $keep['source'] ) {
				$named[] = $s;
			}
		}
		if ( array() === $named ) {
			return null;
		}
		// Two copies can share a source and a name (two snippets called the same): the one the advice keeps is
		// then the one the keep order picks among them, never simply the first listed.
		return (string) ( $named[ SourceRank::keep_index( $named ) ]['unit_id'] ?? '' );
	}

	/**
	 * Where to open a unit: its side's or the finding's edit link.
	 *
	 * @param Finding $f    Finding.
	 * @param string  $unit Unit id.
	 */
	private function edit_url( Finding $f, string $unit ): ?string {
		foreach ( (array) ( $f->evidence['sides'] ?? array() ) as $s ) {
			if ( is_array( $s ) && ( $s['unit_id'] ?? '' ) === $unit && ! empty( $s['edit_url'] ) ) {
				return (string) $s['edit_url'];
			}
		}
		return ( $f->evidence['unit_id'] ?? '' ) === $unit && ! empty( $f->evidence['edit_url'] ) ? (string) $f->evidence['edit_url'] : null;
	}

	/**
	 * Listing row.
	 *
	 * @param Asset $a Unit.
	 * @return array<string,mixed>
	 */
	private function summary( Asset $a ): array {
		$meta  = $a->meta;
		$facts = is_array( $meta['facts'] ?? null ) ? $meta['facts'] : array();
		unset( $meta['code'], $meta['facts'] );
		return array(
			'id'       => $a->id,
			'key'      => $a->key,
			'label'    => $a->label,
			'source'   => $a->source,
			'meta'     => $meta,
			'hooks'    => count( (array) ( $facts['hooks_added'] ?? array() ) ),
			'tracking' => array_column( (array) ( $meta['tracking'] ?? array() ), 'id' ),
		);
	}
}
