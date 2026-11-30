<?php
/**
 * Findings endpoints.
 *
 * @package Strata
 */

namespace Strata\Rest;

defined( 'ABSPATH' ) || exit;

use Strata\Analysis\Recommendations;
use Strata\Analysis\RuleLabels;
use Strata\Domain\ScanView;
use Strata\Fixes\Fixers\TrashMediaFixer;
use Strata\Health\Scoring;
use WP_REST_Request;

/**
 * GET /findings, GET /findings/ids, GET /findings/types, POST /findings/{id}/ignore, POST /findings/{id}/recheck.
 */
final class FindingsController extends BaseController {
	/** Most ids GET /findings/ids and GET /inventory/media/ids return; `total` still counts every match. */
	const WHOLE_SET_MAX = 2000;

	/** Highest value the filter `strata_whole_set_max` can raise the cap to. */
	const WHOLE_SET_CEILING = 10000;

	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$this->route( '/findings', 'GET', array( $this, 'list' ), $this->paginate_args() + $this->filter_args() );
		// Every open finding the list's filters match, for a batch over the whole set. `status` is read as open.
		$this->route( '/findings/ids', 'GET', array( $this, 'ids' ), $this->filter_args() );
		// Each kind of finding the list's other filters hold, with its count, for the Type filter.
		$this->route(
			'/findings/types',
			'GET',
			array( $this, 'types' ),
			array_diff_key( $this->filter_args(), array( 'rule' => true ) ) + array(
				// The rule the Type filter has chosen: listed with a count of 0 when the other filters hold none of it.
				'include' => array(
					'type'    => 'string',
					'pattern' => '^[a-z0-9-]+$',
				),
			)
		);
		$this->route(
			'/findings/(?P<id>\d+)/ignore',
			'POST',
			array( $this, 'ignore' ),
			array(
				'intentional' => array(
					'type'    => 'boolean',
					'default' => false,
				),
				'reason'      => array(
					'type'    => 'string',
					'default' => '',
				),
			)
		);
		$this->route( '/findings/(?P<id>\d+)/recheck', 'POST', array( $this, 'recheck' ) );
	}

	/**
	 * Lists findings from the current view (the latest result per audit area, or as of the given scan).
	 * `area` narrows to one health score area (content, code, css, links, conflicts); `asset_id` to the
	 * findings about one asset (the media preview lists a file's issues this way).
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public function list( WP_REST_Request $req ) {
		$view = $this->view( $req );
		$per  = (int) $req['per_page'];
		if ( null === $view ) {
			return $this->paged( array(), 0, $per );
		}
		$filters = $this->filters( $req, $view );
		if ( array() === ( $filters['scanner'] ?? null ) ) {
			return $this->paged( array(), 0, $per );
		}
		$page = $this->c->get( 'findings' )->query( $filters, (int) $req['page'], $per );
		return $this->paged(
			Recommendations::payloads( $page['items'] ),
			$page['total'],
			$per
		);
	}

	/**
	 * Every open finding of the current view the filters of GET /findings match, in the list's order, up to
	 * WHOLE_SET_MAX (the filter `strata_whole_set_max`): its id, stored fix type, confidence and attachment id.
	 * `total` counts every match. A duplicate's Merge and trash reads as Merge duplicates while the trash is off.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public function ids( WP_REST_Request $req ) {
		$limit = self::whole_set_max();
		$view  = $this->view( $req );
		$empty = array(
			'ids'   => array(),
			'total' => 0,
			'limit' => $limit,
		);
		if ( null === $view ) {
			return $this->ok( $empty );
		}
		$filters = $this->filters( $req, $view );
		if ( array() === ( $filters['scanner'] ?? null ) ) {
			return $this->ok( $empty );
		}
		$filters['status'] = array( 'open' );
		$set               = $this->c->get( 'findings' )->ids( $filters, $limit );
		if ( TrashMediaFixer::trash_days() <= 0 ) {
			foreach ( $set['ids'] as $i => $row ) {
				if ( 'merge-and-trash' === $row['fix_type'] ) {
					$set['ids'][ $i ]['fix_type'] = 'merge-duplicates';
				}
			}
		}
		return $this->ok( $set + array( 'limit' => $limit ) );
	}

	/**
	 * Most ids one whole-set read returns (GET /findings/ids and GET /inventory/media/ids): WHOLE_SET_MAX, or
	 * what the filter `strata_whole_set_max` makes it, kept between 1 and WHOLE_SET_CEILING.
	 */
	public static function whole_set_max(): int {
		/**
		 * Filters how many ids GET /findings/ids and GET /inventory/media/ids return at most. Kept between 1
		 * and 10,000.
		 *
		 * @param int $max Most ids, 2,000 by default.
		 */
		$filtered = (int) apply_filters( 'strata_whole_set_max', self::WHOLE_SET_MAX );
		return max( 1, min( $filtered, self::WHOLE_SET_CEILING ) );
	}

	/**
	 * Each rule the filters of GET /findings match in the current view, `rule` left out, with its label and
	 * count: most findings first, then by rule. `status` reads as the list reads it (open by default). With
	 * `include` (the rule the Type filter has chosen), that rule is added last with a count of 0 when the
	 * counts do not hold it, so the filter can still name it.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public function types( WP_REST_Request $req ) {
		$view   = $this->view( $req );
		$counts = array();
		if ( null !== $view ) {
			$filters = $this->filters( $req, $view );
			if ( array() !== ( $filters['scanner'] ?? null ) ) {
				$counts = $this->c->get( 'findings' )->type_counts( $filters );
			}
		}
		$include = (string) $req->get_param( 'include' );
		if ( '' !== $include && ! isset( $counts[ $include ] ) ) {
			$counts[ $include ] = 0;
		}
		$labels = RuleLabels::all();
		$out    = array();
		foreach ( $counts as $rule => $count ) {
			$rule  = (string) $rule;
			$out[] = array(
				'rule'  => $rule,
				'label' => $labels[ $rule ] ?? RuleLabels::words( $rule ),
				'count' => $count,
			);
		}
		return $this->ok( $out );
	}

	/**
	 * Args of the list's filters, shared by GET /findings, GET /findings/ids and (without `rule`) GET /findings/types.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function filter_args(): array {
		return array(
			'scan_id'    => array( 'type' => 'integer' ),
			'scanner'    => array( 'type' => 'string' ),
			'area'       => array(
				'type' => 'string',
				'enum' => array_keys( Scoring::AREAS ),
			),
			'severity'   => array( 'type' => 'string' ),
			'confidence' => array(
				'type' => 'string',
				'enum' => array_merge( array( '', 'all' ), \Strata\Analysis\Confidence::LEVELS ),
			),
			'status'     => array(
				'type'    => 'string',
				'default' => 'open',
			),
			'rule'       => array( 'type' => 'string' ),
			'search'     => array( 'type' => 'string' ),
			'asset_id'   => array(
				'type'    => 'integer',
				'minimum' => 1,
			),
		);
	}

	/**
	 * The FindingRepository::query() filters a request's params ask for. A health score area is the scanners
	 * Scoring groups under it; an area and a scanner outside it give an empty `scanner` list, which matches
	 * nothing (the caller answers with no rows).
	 *
	 * @param WP_REST_Request $req  Request.
	 * @param ScanView|null   $view View to read, or null for none.
	 * @return array<string,mixed>
	 */
	private function filters( WP_REST_Request $req, ?ScanView $view ): array {
		$filters = null === $view ? array() : array( 'view' => $view );
		foreach ( array( 'scanner', 'search' ) as $k ) {
			if ( '' !== (string) $req->get_param( $k ) ) {
				$filters[ $k ] = (string) $req->get_param( $k );
			}
		}
		// A health score area is the scanners Scoring groups under it, so the list matches the area's counts.
		$area = (string) $req->get_param( 'area' );
		if ( '' !== $area ) {
			$scanners = Scoring::AREAS[ $area ];
			$only     = (string) $req->get_param( 'scanner' );
			if ( '' !== $only ) {
				$scanners = array_values( array_intersect( $scanners, array( $only ) ) );
			}
			$filters['scanner'] = $scanners;
		}
		if ( (int) $req->get_param( 'asset_id' ) > 0 ) {
			$filters['asset_id'] = (int) $req->get_param( 'asset_id' );
		}
		foreach ( array( 'severity', 'status', 'rule' ) as $k ) {
			$v = (string) $req->get_param( $k );
			if ( '' !== $v && 'all' !== $v ) {
				$filters[ $k ] = array_map( 'trim', explode( ',', $v ) );
			}
		}
		// How sure Strata is: confirmed on the live site, found in stored data, or not checked.
		$confidence = (string) $req->get_param( 'confidence' );
		if ( '' !== $confidence && 'all' !== $confidence ) {
			$filters['confidence'] = $confidence;
		}
		return $filters;
	}

	/**
	 * Checks a link finding's address again now, through the fix service. When it loads, the finding is marked
	 * resolved and logged in Activity (Undo opens it again); otherwise nothing changes and the answer says what
	 * Strata saw.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function recheck( WP_REST_Request $req ) {
		if ( null === $this->c->get( 'findings' )->get( (int) $req['id'] ) ) {
			return $this->error( 'strata_not_found', __( 'Finding not found.', 'strata-site-audit' ), 404 );
		}
		$r = $this->c->get( 'fixes' )->apply( (int) $req['id'], 'recheck' );
		if ( ! $r->ok && ! in_array( $r->code, array( \Strata\Fixes\Fixers\RecheckFixer::STILL_BROKEN, \Strata\Fixes\Fixers\RecheckFixer::NOT_CHECKED ), true ) ) {
			return $this->error( 'strata_recheck_failed', $r->message, 400 );
		}
		$facts = $r->ok ? $r->snapshot : $r->details;
		return $this->ok(
			array(
				'ok'        => true,
				'resolved'  => $r->ok,
				'status'    => (int) ( $facts['status'] ?? 0 ),
				'checked'   => (string) ( $facts['checked'] ?? '' ),
				'message'   => $r->message,
				'action_id' => $r->action_id,
			)
		);
	}

	/**
	 * Ignores a finding through the fix service so it can be undone; with `intentional` and a `reason`, accepts
	 * it as intentional.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function ignore( WP_REST_Request $req ) {
		$args = (bool) $req->get_param( 'intentional' )
			? array(
				'intentional' => true,
				'reason'      => (string) $req->get_param( 'reason' ),
			)
			: array();
		$r    = $this->c->get( 'fixes' )->apply( (int) $req['id'], 'ignore', $args );
		if ( ! $r->ok ) {
			return $this->error( 'strata_ignore_failed', $r->message, 400 );
		}
		return $this->ok(
			array(
				'ok'        => true,
				'action_id' => $r->action_id,
			)
		);
	}
}
