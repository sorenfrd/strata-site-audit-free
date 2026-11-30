<?php
/**
 * Fixes run from an asset row, and what a removal will touch.
 *
 * @package Strata
 */

namespace Strata\Rest;

defined( 'ABSPATH' ) || exit;

use Strata\Adapters\Builder\PlaceLabels;
use Strata\Analysis\UseChecks;
use Strata\Contracts\PreviewableFixer;
use Strata\Domain\Asset;
use Strata\Domain\Finding;
use Strata\Domain\FixResult;
use Strata\Fixes\Fixers\PlaceRemovalFixer;
use WP_REST_Request;

/**
 * GET /assets/{id}/fix?fix_type=, POST /assets/{id}/fix, GET /findings/{id}/fix-preview?fix_type=, and
 * GET /media/checks?ids= (where Strata looks for uses of files before Delete permanently).
 *
 * Fixers work on findings. An asset row fixes the open finding about that asset when there is one (so it is
 * marked fixed, and Undo opens it again); otherwise it builds a finding for the moment from the asset. Either
 * way the fix runs through FixService: the same permission check, Undo record first and Activity entry as
 * POST /fixes. The GET routes say what the fix would remove and where, for the confirmation dialog, and for
 * anything that goes to the trash every place Strata checked for uses (UseChecks).
 */
final class AssetFixController extends BaseController {
	/** The fixes each asset kind offers. */
	const FIXES = array(
		'widget_type'    => array( 'remove-widget' ),
		'template'       => array( 'trash-template' ),
		'popup'          => array( 'trash-template' ),
		'global_color'   => array( 'remove-global' ),
		'global_font'    => array( 'remove-global' ),
		'custom_html'    => array( 'remove-element' ),
		'block'          => array( 'remove-block' ),
		'reusable_block' => array( 'trash-template' ),
	);

	/** Rules of findings a fix resolves, so an asset fix closes the finding about that asset. */
	const RULES = array(
		'remove-widget'  => array( 'widget-from-inactive-plugin' ),
		'trash-template' => array( 'unused-template', 'unused-reusable-block' ),
		'remove-global'  => array( 'unused-global-color', 'unused-global-font' ),
		'remove-block'   => array( 'missing-block-type' ),
	);

	/** Places a usage-based preview lists. */
	const MAX_PLACES = 200;

	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$type = array(
			'fix_type' => array(
				'type'     => 'string',
				'required' => true,
			),
		);
		$this->route( '/assets/(?P<id>\d+)/fix', 'GET', array( $this, 'preview' ), $type );
		$this->route(
			'/assets/(?P<id>\d+)/fix',
			'POST',
			array( $this, 'apply' ),
			$type + array( 'args' => FixesController::ARGS )
		);
		$this->route( '/findings/(?P<id>\d+)/fix-preview', 'GET', array( $this, 'finding_preview' ), $type );
		$this->route(
			'/media/checks',
			'GET',
			array( $this, 'media_checks' ),
			array(
				'ids' => array(
					'type'     => 'string',
					'required' => true,
				),
			)
		);
	}

	/**
	 * Every place Strata checks for uses of these files now, for the Delete permanently question. Only media
	 * ids count, and at most UseChecks::MEDIA_FILES are checked; the delete checks every file again.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response
	 */
	public function media_checks( WP_REST_Request $req ) {
		$ids = array();
		foreach ( explode( ',', (string) $req['ids'] ) as $id ) {
			if ( 'attachment' === get_post_type( (int) $id ) ) {
				$ids[] = (int) $id;
			}
		}
		return $this->ok( UseChecks::media( $ids, UseChecks::MEDIA_FILES, $this->c->get( 'assets' ), $this->c->get( 'scans' ) ) );
	}

	/**
	 * Runs a fix on an asset.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function apply( WP_REST_Request $req ) {
		$type   = (string) $req['fix_type'];
		$target = $this->target( (int) $req['id'], $type );
		if ( $target instanceof \WP_Error ) {
			return $target;
		}
		$result = $this->c->get( 'fixes' )->apply_to( $target, $type, (array) $req->get_param( 'args' ) );
		if ( ! $result->ok ) {
			$status = FixResult::ALREADY_RESOLVED === $result->code ? 409 : 400;
			$data   = null !== $result->action_id ? array( 'action_id' => $result->action_id ) : array();
			return $this->error( 'strata_fix_failed', $result->message, $status, $data );
		}
		return $this->ok(
			array(
				'ok'        => true,
				'message'   => $result->message,
				'action_id' => $result->action_id,
			)
		);
	}

	/**
	 * What a fix on an asset would remove, and where.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function preview( WP_REST_Request $req ) {
		$type   = (string) $req['fix_type'];
		$target = $this->target( (int) $req['id'], $type );
		if ( $target instanceof \WP_Error ) {
			return $target;
		}
		return $this->ok( $this->describe( $target, $type ) );
	}

	/**
	 * What a fix on a finding would remove, and where.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function finding_preview( WP_REST_Request $req ) {
		$finding = $this->c->get( 'findings' )->get( (int) $req['id'] );
		if ( null === $finding ) {
			return $this->error( 'strata_not_found', __( 'Not found.', 'strata-site-audit' ), 404 );
		}
		$type = (string) $req['fix_type'];
		if ( null === $this->c->get( 'fixes' )->fixer( $type ) || 'ignore' === $type ) {
			return $this->error( 'strata_bad_fix', __( 'Unknown fix.', 'strata-site-audit' ), 400 );
		}
		return $this->ok( $this->describe( $finding, $type ) );
	}

	/**
	 * The finding a fix on an asset runs on, or an error.
	 *
	 * @param int    $asset_id Asset.
	 * @param string $type     Fix type.
	 * @return Finding|\WP_Error
	 */
	private function target( int $asset_id, string $type ) {
		$asset = $this->c->get( 'assets' )->get( $asset_id );
		if ( ! $asset instanceof Asset ) {
			return $this->error( 'strata_not_found', __( 'Not found.', 'strata-site-audit' ), 404 );
		}
		$allowed = self::FIXES[ $asset->kind ] ?? array();
		if ( 'widget_type' === $asset->kind && 'elementor' !== $asset->source ) {
			$allowed = array();
		}
		if ( ! in_array( $type, $allowed, true ) || null === $this->c->get( 'fixes' )->fixer( $type ) ) {
			return $this->error( 'strata_bad_fix', __( 'This fix does not apply to this item.', 'strata-site-audit' ), 400 );
		}
		$open = $this->c->get( 'findings' )->query(
			array(
				'asset_id' => $asset_id,
				'status'   => 'open',
				'rule'     => self::RULES[ $type ] ?? array( '-' ),
			),
			1,
			1
		)['items'];
		if ( array() !== $open ) {
			return $open[0];
		}
		return new Finding( 'builder-inventory', 'asset-' . $type, 'info', self::title( $asset ), self::evidence( $asset ), (int) $asset->id, $type );
	}

	/**
	 * What the Activity log calls the item.
	 *
	 * @param Asset $asset Asset.
	 */
	private static function title( Asset $asset ): string {
		switch ( $asset->kind ) {
			case 'widget_type':
				/* translators: %s: widget name. */
				return sprintf( __( 'Widget "%s"', 'strata-site-audit' ), $asset->label );
			case 'template':
				/* translators: %s: template name. */
				return sprintf( __( 'Template "%s"', 'strata-site-audit' ), $asset->label );
			case 'popup':
				/* translators: %s: popup name. */
				return sprintf( __( 'Popup "%s"', 'strata-site-audit' ), $asset->label );
			case 'global_color':
				/* translators: %s: color name. */
				return sprintf( __( 'Global color "%s"', 'strata-site-audit' ), $asset->label );
			case 'global_font':
				/* translators: %s: font name. */
				return sprintf( __( 'Global font "%s"', 'strata-site-audit' ), $asset->label );
			case 'block':
				/* translators: %s: block name. */
				return sprintf( __( 'Block "%s"', 'strata-site-audit' ), $asset->label );
			case 'reusable_block':
				/* translators: %s: pattern name. */
				return sprintf( __( 'Synced pattern "%s"', 'strata-site-audit' ), $asset->label );
		}
		return $asset->label;
	}

	/**
	 * Evidence the fixers read, from the asset.
	 *
	 * @param Asset $asset Asset.
	 * @return array<string,mixed>
	 */
	private static function evidence( Asset $asset ): array {
		$m = $asset->meta;
		$e = array(
			'key'   => $asset->key,
			'title' => $asset->label,
		);
		switch ( $asset->kind ) {
			case 'widget_type':
				$e['widget'] = $asset->label;
				break;
			case 'block':
				$e['name'] = $asset->label;
				break;
			case 'template':
			case 'popup':
			case 'reusable_block':
				$e['template_id'] = (int) ( $m['post_id'] ?? 0 );
				break;
			case 'global_color':
			case 'global_font':
				$e['global_id'] = (string) ( $m['global_id'] ?? '' );
				break;
			case 'custom_html':
				$e['post_id'] = (int) ( $m['post_id'] ?? 0 );
				$e['node_id'] = (string) ( $m['node_id'] ?? '' );
				$e['widget']  = (string) ( $m['widget'] ?? '' );
				break;
		}
		return $e;
	}

	/**
	 * The preview body: the item, every place, totals and why the fix would be refused, if it would be.
	 *
	 * @param Finding $f    Finding.
	 * @param string  $type Fix type.
	 * @return array<string,mixed>
	 */
	private function describe( Finding $f, string $type ): array {
		// The fixer's own check and the list of places checked ask about the same files: one search answers both.
		return \Strata\Analysis\LiveMediaUse::remember(
			function () use ( $f, $type ): array {
				return $this->describe_now( $f, $type );
			}
		);
	}

	/**
	 * See describe().
	 *
	 * @param Finding $f    Finding.
	 * @param string  $type Fix type.
	 * @return array<string,mixed>
	 */
	private function describe_now( Finding $f, string $type ): array {
		$fixer   = $this->c->get( 'fixes' )->fixer( $type );
		$refusal = null;
		if ( null !== $fixer && method_exists( $fixer, 'refusal' ) ) {
			// Content held inside what goes is not a reason to refuse here: the dialog counts it and asks.
			$refusal = $fixer->refusal( $f, $fixer instanceof PlaceRemovalFixer ? array( 'nested' => true ) : array() );
		}
		if ( $fixer instanceof PreviewableFixer ) {
			$out = $fixer->preview( $f, array() );
			// A count that stopped at its bounds (at_least) and got to nothing is not "found nowhere".
			if ( null === $refusal && 0 === $out['total_places'] && empty( $out['at_least'] ) ) {
				$refusal = __( 'Strata found this nowhere it can edit any more. If you already removed it, the next scan clears it.', 'strata-site-audit' );
			}
		} else {
			$out = $this->usage_places( (int) $f->asset_id );
			if ( null === $refusal && null !== $fixer && ! $fixer->can_apply( $f, array() ) ) {
				$refusal = __( 'This is already gone. The next scan clears it.', 'strata-site-audit' );
			}
		}
		$asset      = null === $f->asset_id ? null : $this->c->get( 'assets' )->get( (int) $f->asset_id );
		$template   = (int) ( $f->evidence['template_id'] ?? 0 );
		$conditions = 'trash-template' === $type && $template > 0 ? (array) ( $this->c->get( 'elementor' )->conditions()[ $template ] ?? array() ) : array();
		return array(
			'checks'     => $this->checks( $f, $type, $asset, count( $conditions ) ),
			'conditions' => count( $conditions ),
			'fix_type'   => $type,
			'item'       => $asset instanceof Asset ? $asset->label : (string) ( $f->evidence['title'] ?? $f->evidence['widget'] ?? $f->evidence['name'] ?? $f->title ),
			'kind'       => $asset instanceof Asset ? $asset->kind : '',
			'refusal'    => $refusal,
		) + $out;
	}

	/**
	 * Every place Strata checked for uses of what a trash fix moves to the trash, or null for other fixes.
	 *
	 * @param Finding    $f          Finding.
	 * @param string     $type       Fix type.
	 * @param Asset|null $asset      The asset the finding is about.
	 * @param int        $conditions Theme Builder display conditions of a template.
	 * @return array<string,mixed>|null
	 */
	private function checks( Finding $f, string $type, ?Asset $asset, int $conditions ): ?array {
		if ( 'trash-template' === $type ) {
			$kind = 'template';
			if ( $asset instanceof Asset ) {
				$kind = $asset->kind;
			} elseif ( 'unused-reusable-block' === $f->rule ) {
				$kind = 'reusable_block';
			} elseif ( 'popup' === ( $f->evidence['type'] ?? '' ) ) {
				$kind = 'popup';
			}
			return UseChecks::template( $kind, $asset instanceof Asset ? $this->c->get( 'assets' )->usages( (int) $asset->id ) : array(), $conditions, $this->c->get( 'assets' ), $this->c->get( 'scans' ) );
		}
		$ids = array();
		if ( 'trash-media' === $type ) {
			$ids = array( (int) ( $f->evidence['attachment_id'] ?? 0 ) );
		} elseif ( 'merge-and-trash' === $type ) {
			// The copies that go to the trash once every use Strata can see points at the kept file.
			foreach ( (array) ( $f->evidence['duplicates'] ?? array() ) as $copy ) {
				$ids[] = (int) ( is_array( $copy ) ? ( $copy['id'] ?? 0 ) : 0 );
			}
		} else {
			return null;
		}
		return UseChecks::media( $ids, UseChecks::MEDIA_FILES, $this->c->get( 'assets' ), $this->c->get( 'scans' ) );
	}

	/**
	 * Where an asset is used, from the last scan, as preview places.
	 *
	 * @param int $asset_id Asset.
	 * @return array{places:array<int,array<string,mixed>>,total_places:int,total_instances:int,capped:bool}
	 */
	private function usage_places( int $asset_id ): array {
		$counts  = array();
		$kit     = false;
		$options = array();
		foreach ( $asset_id > 0 ? $this->c->get( 'assets' )->usages( $asset_id ) : array() as $u ) {
			if ( 'kit' === $u->object_type ) {
				$kit = true;
			} elseif ( 'option' === $u->object_type ) {
				$options[ (string) ( $u->context['name'] ?? '' ) ] = true;
			} elseif ( 'post' === $u->object_type ) {
				$counts[ $u->object_id ] = ( $counts[ $u->object_id ] ?? 0 ) + 1;
			}
		}
		$places = array();
		if ( $kit ) {
			$places[] = array(
				'post_id'   => 0,
				'title'     => __( 'Site settings (kit)', 'strata-site-audit' ),
				'kind'      => __( 'Elementor site settings', 'strata-site-audit' ),
				'status'    => 'publish',
				'instances' => 1,
				'url'       => '',
				'edit_url'  => '',
			);
		}
		foreach ( array_keys( $options ) as $name ) {
			$widget   = 0 === strpos( $name, 'widget_' );
			$places[] = array(
				'post_id'   => 0,
				'title'     => $widget ? __( 'Widgets', 'strata-site-audit' ) : ( 'custom_css' === $name ? __( 'Additional CSS', 'strata-site-audit' ) : $name ),
				'kind'      => __( 'Site setting', 'strata-site-audit' ),
				'status'    => 'publish',
				'instances' => 1,
				'url'       => '',
				'edit_url'  => admin_url( $widget ? 'widgets.php' : 'customize.php' ),
			);
		}
		$shown = array_slice( $counts, 0, self::MAX_PLACES, true );
		foreach ( PlaceLabels::describe( array_keys( $shown ) ) as $id => $p ) {
			$places[] = array(
				'post_id'   => $id,
				'title'     => $p['title'],
				'kind'      => $p['kind'],
				'status'    => $p['status'],
				'instances' => (int) $shown[ $id ],
				'url'       => $p['url'],
				'edit_url'  => $p['edit_url'],
			);
		}
		return array(
			'places'          => $places,
			'total_places'    => count( $counts ) + count( $options ) + ( $kit ? 1 : 0 ),
			'total_instances' => (int) array_sum( $counts ) + count( $options ) + ( $kit ? 1 : 0 ),
			'capped'          => count( $counts ) > count( $shown ),
		);
	}
}
