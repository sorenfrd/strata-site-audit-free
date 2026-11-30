<?php
/**
 * Inventory endpoints.
 *
 * @package Strata
 */

namespace Strata\Rest;

defined( 'ABSPATH' ) || exit;

use Strata\Adapters\Builder\PlaceLabels;
use Strata\Engine\ModuleCatalog;
use Strata\Fixes\Fixers\TrashMediaFixer;
use WP_REST_Request;

use Strata\Domain\Asset;

/**
 * GET /inventory/{kind}, GET /inventory/assets/{id}/usages.
 *
 * Media rows add live attachment fields and flags, and take filter=unused|duplicates|oversized|no_alt.
 * The duplicates filter answers { groups: [ { hash, keep_id, finding_id, items } ] } and counts groups.
 */
final class InventoryController extends BaseController {
	const KINDS = array( 'widget_type', 'template', 'popup', 'global_color', 'global_font', 'custom_html', 'block', 'reusable_block', 'media' );

	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$this->route(
			'/inventory/(?P<kind>[a-z_]+)',
			'GET',
			array( $this, 'list' ),
			$this->paginate_args() + array(
				'scan_id' => array( 'type' => 'integer' ),
				'search'  => array( 'type' => 'string' ),
				'filter'  => array(
					'type' => 'string',
					'enum' => MediaRows::FILTERS,
				),
			)
		);
		$this->route( '/inventory/media/counts', 'GET', array( $this, 'media_counts' ), array( 'scan_id' => array( 'type' => 'integer' ) ) );
		// Every file the Unused filter lets a person pick, for a batch over the whole set.
		$this->route(
			'/inventory/media/ids',
			'GET',
			array( $this, 'media_ids' ),
			array(
				'scan_id' => array( 'type' => 'integer' ),
				'filter'  => array( 'type' => 'string' ),
				'search'  => array( 'type' => 'string' ),
			)
		);
		$this->route(
			'/inventory/assets/(?P<id>\d+)/usages',
			'GET',
			array( $this, 'usages' ),
			array(
				'page'     => array(
					'type'    => 'integer',
					'default' => 1,
					'minimum' => 1,
				),
				'per_page' => array(
					'type'    => 'integer',
					'default' => 50,
					'minimum' => 1,
					'maximum' => 200,
				),
			)
		);
	}

	/**
	 * Assets of a kind with usage counts.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function list( WP_REST_Request $req ) {
		$kind = (string) $req['kind'];
		if ( ! in_array( $kind, self::KINDS, true ) ) {
			return $this->error( 'strata_bad_kind', __( 'Unknown inventory kind.', 'strata-site-audit' ), 400 );
		}
		$module = ModuleCatalog::module_of_kind( $kind );
		$scan   = null === $module ? null : $this->module_scan( $req, $module );
		$per    = (int) $req['per_page'];
		if ( null === $scan ) {
			return $this->paged( array(), 0, $per );
		}
		if ( 'media' === $kind ) {
			$filter = (string) $req->get_param( 'filter' );
			$filter = '' === $filter && (bool) $req->get_param( 'unused' ) ? 'unused' : $filter;
			$media  = ( new MediaRows( $this->c->get( 'assets' ), $this->c->get( 'findings' ) ) )->page( $scan, $filter, (string) $req->get_param( 'search' ), (int) $req['page'], $per );
			$days   = TrashMediaFixer::trash_days();
			$body   = $media['groups'] ? array(
				'groups'            => $media['items'],
				'trash_available'   => TrashMediaFixer::available(),
				'trash_days'        => $days,
				'trash_off_message' => TrashMediaFixer::unavailable_message(),
			) : $media['items'];
			return $this->paged( $body, $media['total'], $per );
		}
		$page = $this->c->get( 'assets' )->query( $scan, $kind, (int) $req['page'], $per, (string) $req->get_param( 'search' ), (bool) $req->get_param( 'unused' ) );
		return $this->paged( $page['items'], $page['total'], $per );
	}

	/**
	 * How many files each media filter lists, in one request, with what the trash allows.
	 *
	 * @param WP_REST_Request $req Request.
	 */
	public function media_counts( WP_REST_Request $req ): \WP_REST_Response {
		$scan   = $this->module_scan( $req, 'media' );
		$counts = null === $scan ? array_fill_keys( MediaRows::FILTERS, 0 ) : ( new MediaRows( $this->c->get( 'assets' ), $this->c->get( 'findings' ) ) )->counts( $scan );
		$days   = TrashMediaFixer::trash_days();
		return $this->ok(
			array(
				'counts'            => $counts,
				'trash_available'   => TrashMediaFixer::available(),
				'trash_days'        => $days,
				'trash_off_message' => TrashMediaFixer::unavailable_message(),
			)
		);
	}

	/**
	 * Every file of the Unused media filter a person can pick, in the list's order, up to
	 * FindingsController::whole_set_max() (the filter `strata_whole_set_max`): its asset id, unused-media
	 * finding id, confidence and attachment id. `total` counts every such file; while the trash is not
	 * available `ids` is empty. Any other filter answers nothing.
	 *
	 * @param WP_REST_Request $req Request.
	 */
	public function media_ids( WP_REST_Request $req ): \WP_REST_Response {
		$limit = FindingsController::whole_set_max();
		$scan  = $this->module_scan( $req, 'media' );
		$set   = null === $scan ? array(
			'ids'   => array(),
			'total' => 0,
		) : ( new MediaRows( $this->c->get( 'assets' ), $this->c->get( 'findings' ) ) )->ids( $scan, (string) $req->get_param( 'filter' ), (string) $req->get_param( 'search' ), $limit );
		return $this->ok(
			$set + array(
				'limit'           => $limit,
				'trash_available' => TrashMediaFixer::available(),
			)
		);
	}

	/**
	 * Where an asset is used, one page at a time (a widget can be on thousands of pages). Each place is
	 * listed once; X-WP-Total counts places.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function usages( WP_REST_Request $req ) {
		$asset = $this->c->get( 'assets' )->get( (int) $req['id'] );
		if ( ! $asset instanceof Asset ) {
			return $this->error( 'strata_not_found', __( 'Not found.', 'strata-site-audit' ), 404 );
		}
		$all   = array();
		$seen  = array();
		$count = array();
		foreach ( $this->c->get( 'assets' )->usages( (int) $asset->id ) as $u ) {
			$k           = $u->object_type . ':' . $u->object_id . ':' . (string) ( $u->context['name'] ?? '' );
			$count[ $k ] = ( $count[ $k ] ?? 0 ) + 1;
			if ( ! isset( $seen[ $k ] ) ) {
				$seen[ $k ] = count( $all );
				$all[]      = $u;
			}
		}
		$per  = max( 1, (int) $req['per_page'] );
		$page = array_slice( $all, ( max( 1, (int) $req['page'] ) - 1 ) * $per, $per );
		$ids  = array();
		foreach ( $page as $u ) {
			if ( 'option' !== $u->object_type && 'code' !== $u->object_type ) {
				$ids[] = (int) $u->object_id;
			}
		}
		// Titles, kinds, statuses and links of the whole page from one posts query and one meta query.
		$posts = PlaceLabels::describe( $ids );
		$out   = array();
		foreach ( $page as $u ) {
			if ( 'option' === $u->object_type || 'code' === $u->object_type ) {
				$out[] = $this->site_usage( $u );
				continue;
			}
			$p         = $posts[ $u->object_id ] ?? null;
			$instances = $count[ $u->object_type . ':' . $u->object_id . ':' . (string) ( $u->context['name'] ?? '' ) ];
			$kit       = 'kit' === $u->object_type;
			$out[]     = array(
				'object_type' => $u->object_type,
				'object_id'   => $u->object_id,
				'title'       => $kit ? __( 'Site settings (kit)', 'strata-site-audit' ) : ( null === $p ? html_entity_decode( get_the_title( $u->object_id ), ENT_QUOTES ) : $p['title'] ),
				'status'      => (string) get_post_status( $u->object_id ),
				'type'        => (string) get_post_type( $u->object_id ),
				'kind'        => $kit ? __( 'Elementor site settings', 'strata-site-audit' ) : ( null === $p ? '' : $p['kind'] ),
				'instances'   => $instances,
				'view_url'    => (string) get_permalink( $u->object_id ),
				'edit_url'    => null === $p ? admin_url( 'post.php?post=' . $u->object_id . '&action=edit' ) : $p['edit_url'],
			);
		}
		return $this->paged( $out, count( $all ), $per );
	}

	/**
	 * A usage outside posts: a site setting or a custom CSS source.
	 *
	 * @param \Strata\Domain\Usage $u Usage.
	 * @return array<string, mixed>
	 */
	private function site_usage( \Strata\Domain\Usage $u ): array {
		if ( 'code' === $u->object_type ) {
			$unit  = $this->c->get( 'assets' )->get( $u->object_id );
			$title = $unit ? $unit->label : (string) ( $u->context['label'] ?? '' );
			$edit  = $unit ? (string) ( $unit->meta['edit_url'] ?? '' ) : '';
		} else {
			$names  = array(
				'site_icon'    => __( 'Site icon', 'strata-site-audit' ),
				'custom_logo'  => __( 'Site logo', 'strata-site-audit' ),
				'header_image' => __( 'Header image', 'strata-site-audit' ),
				'custom_css'   => __( 'Additional CSS', 'strata-site-audit' ),
			);
			$name   = (string) ( $u->context['name'] ?? '' );
			$widget = 0 === strpos( $name, 'widget_' );
			$title  = $names[ $name ] ?? ( $widget ? __( 'Widgets', 'strata-site-audit' ) : $name );
			$edit   = admin_url( $widget ? 'widgets.php' : 'customize.php' );
		}
		return array(
			'object_type' => $u->object_type,
			'object_id'   => $u->object_id,
			'title'       => $title,
			'status'      => 'publish',
			'type'        => $u->object_type,
			'view_url'    => '',
			'edit_url'    => $edit,
		);
	}
}
