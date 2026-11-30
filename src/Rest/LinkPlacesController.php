<?php
/**
 * Where Replace link or Remove reference will change a broken link.
 *
 * @package Strata
 */

namespace Strata\Rest;

defined( 'ABSPATH' ) || exit;

use Strata\Analysis\LinkPlaces;
use Strata\Fixes\Fixers\RemoveReferenceFixer;
use WP_REST_Request;

/**
 * GET /findings/{id}/link-places.
 */
final class LinkPlacesController extends BaseController {
	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$this->route(
			'/findings/(?P<id>\d+)/link-places',
			'GET',
			array( $this, 'places' ),
			array(
				'for' => array(
					'type'    => 'string',
					'enum'    => array( 'replace-link', RemoveReferenceFixer::PURPOSE ),
					'default' => 'replace-link',
				),
			)
		);
	}

	/**
	 * The places a replace-link finding's address is stored in, or with `for=remove-reference` the places that
	 * reference a broken link or missing file where Remove reference would take it out.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function places( WP_REST_Request $req ) {
		$finding = $this->c->get( 'findings' )->get( (int) $req['id'] );
		if ( null === $finding ) {
			return $this->error( 'strata_not_found', __( 'Finding not found.', 'strata-site-audit' ), 404 );
		}
		$remove = RemoveReferenceFixer::PURPOSE === (string) $req['for'];
		if ( $remove && ! in_array( $finding->rule, RemoveReferenceFixer::RULES, true ) ) {
			return $this->error( 'strata_not_a_link', __( 'This finding is not a broken link or a missing file.', 'strata-site-audit' ), 400 );
		}
		if ( ! $remove && 'replace-link' !== $finding->fix_type ) {
			return $this->error( 'strata_not_a_link', __( 'This finding is not a link Strata can replace.', 'strata-site-audit' ), 400 );
		}
		$posts = array();
		foreach ( (array) ( $finding->evidence['found_on'] ?? array() ) as $entry ) {
			if ( ! empty( $entry['post_id'] ) ) {
				$posts[] = (int) $entry['post_id'];
			}
		}
		$capped = false;
		$broken = (string) ( $finding->evidence['url'] ?? $finding->evidence['key'] ?? '' );
		// Remove reference lists only the places it would change; Replace link those it would replace in.
		$places = LinkPlaces::find( $broken, $posts, $capped, $remove ? RemoveReferenceFixer::holds( $broken ) : null );
		// Kept for the fix that follows, so it does not search again.
		LinkPlaces::remember( (int) $finding->id, $broken, $places, (bool) $capped, $remove ? RemoveReferenceFixer::PURPOSE : '' );
		return $this->ok(
			array(
				'total'  => count( $places ),
				'places' => array_map(
					static function ( array $p ): array {
						return array( 'label' => (string) $p['label'] );
					},
					$places
				),
				'capped' => (bool) $capped,
			)
		);
	}
}
