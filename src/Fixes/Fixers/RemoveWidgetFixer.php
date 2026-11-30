<?php
/**
 * Remove every instance of one Elementor widget type.
 *
 * @package Strata
 */

namespace Strata\Fixes\Fixers;

defined( 'ABSPATH' ) || exit;

use Strata\Adapters\Builder\ElementorData;
use Strata\Contracts\OfferableFixer;
use Strata\Domain\Finding;

/**
 * Takes one widget type out of the Elementor data of every page, post, template, popup and global widget
 * that uses it, at any depth (sections, columns, inner sections, containers). Revisions and trashed posts
 * are left alone. Each changed post keeps a copy for Undo, and its Elementor CSS is built again. A widget
 * that holds other elements (a slider with its slides, tabs, a third-party container) goes with everything
 * inside it, and only after the person confirms that in the dialog that counts what goes. The generic layout
 * elements (section, column, container, inner section) are never removed from every page.
 */
class RemoveWidgetFixer extends PlaceRemovalFixer implements OfferableFixer {
	/** Type. */
	public function type(): string {
		return 'remove-widget';
	}

	/**
	 * Not offered for a layout element.
	 *
	 * @param Finding $f Finding.
	 */
	public function offerable( Finding $f ): bool {
		return ! $this->layout_type( $f );
	}

	/**
	 * Refuses a layout element, and a widget holding other elements until the person confirms they go too.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function refusal( Finding $f, array $args ): ?string {
		if ( $this->layout_type( $f ) ) {
			return $this->container_refusal( $f, $args ); // Refused whether or not any page holds it.
		}
		$why = parent::refusal( $f, $args );
		return $why ?? $this->container_refusal( $f, $args );
	}

	/**
	 * Whether the finding names a generic layout element.
	 *
	 * @param Finding $f Finding.
	 */
	protected function layout_type( Finding $f ): bool {
		return ElementorData::is_layout( $this->widget( $f ) );
	}

	/**
	 * Why the type cannot be removed from every page now: it is a layout element, or its instances hold other
	 * elements and the person has not confirmed those go too. Null when it can.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	protected function container_refusal( Finding $f, array $args ): ?string {
		if ( $this->layout_type( $f ) ) {
			/* translators: %s: element type, such as section. */
			return sprintf( __( 'Strata does not remove "%s" from every page: it is a layout container that structures whole pages, so removing it everywhere would remove most of their content. Edit the pages in Elementor instead.', 'strata-site-audit' ), $this->widget( $f ) );
		}
		return $this->nested_refusal( $f, $args );
	}

	/**
	 * Widget type of a finding.
	 *
	 * @param Finding $f Finding.
	 */
	protected function widget( Finding $f ): string {
		return (string) ( $f->evidence['widget'] ?? $f->evidence['key'] ?? '' );
	}

	/**
	 * Every `_elementor_data` row that mentions the widget type, outside revisions and the trash.
	 *
	 * @param Finding $f Finding.
	 * @return array<int,array<string,mixed>>
	 */
	protected function candidates( Finding $f ): array {
		global $wpdb;
		$widget = $this->widget( $f );
		if ( '' === $widget ) {
			return array();
		}
		$name = (string) wp_json_encode( $widget );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a live search of builder data; results must not be cached.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.meta_id, m.post_id FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
				WHERE m.meta_key = '_elementor_data' AND p.post_type <> 'revision' AND p.post_status NOT IN ('auto-draft','trash','inherit')
				AND m.meta_value LIKE %s AND m.meta_value LIKE %s ORDER BY m.post_id ASC, m.meta_id ASC",
				'%' . $wpdb->esc_like( 'widgetType' ) . '%',
				'%' . $wpdb->esc_like( $name ) . '%'
			),
			ARRAY_A
		);
		$out  = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'kind' => 'postmeta',
				'id'   => (int) $row['post_id'],
				'mid'  => (int) $row['meta_id'],
				'key'  => '_elementor_data',
			);
		}
		return $out;
	}

	/**
	 * The widget type as an element's key and value in stored Elementor data: "widgetType":"name". A name
	 * inside a setting's text is stored escaped (\"widgetType\"), so it never reads as this.
	 *
	 * @param string $widget Widget type.
	 */
	private static function typed( string $widget ): string {
		return '"widgetType":' . wp_json_encode( $widget );
	}

	/**
	 * The places a preview does not read, counted in SQL: how many times each one's stored data names the type
	 * as an element's widgetType. No page data comes back into PHP.
	 *
	 * @param Finding                        $f    Finding.
	 * @param array<int,array<string,mixed>> $rest Candidate places.
	 * @return array{places:int,instances:int}
	 */
	protected function rest_counts( Finding $f, array $rest ): array {
		global $wpdb;
		$out   = array(
			'places'    => 0,
			'instances' => 0,
		);
		$typed = self::typed( $this->widget( $f ) );
		foreach ( array_chunk( array_map( 'intval', array_column( $rest, 'mid' ) ), 500 ) as $mids ) {
			$in = implode( ',', $mids );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a live count of builder data; $in is integers only.
			$hits = (array) $wpdb->get_col( $wpdb->prepare( "SELECT ( LENGTH( meta_value ) - LENGTH( REPLACE( meta_value, %s, '' ) ) ) / %d FROM {$wpdb->postmeta} WHERE meta_id IN ($in)", $typed, strlen( $typed ) ) );
			foreach ( $hits as $n ) {
				if ( (int) $n > 0 ) {
					++$out['places'];
					$out['instances'] += (int) $n;
				}
			}
		}
		return $out;
	}

	/**
	 * The data without the widget.
	 *
	 * @param string              $raw   Raw value.
	 * @param Finding             $f     Finding.
	 * @param array<string,mixed> $place Place.
	 * @return array{value:string,removed:int,nested?:array{holders:int,counts:array<string,int>}}|null
	 */
	protected function without( string $raw, Finding $f, array $place ): ?array {
		$type   = ElementorData::widget_type( $this->widget( $f ) );
		$nested = array(
			'holders' => 0,
			'counts'  => array(),
		);
		$out    = ElementorData::without(
			$raw,
			static function ( $el ) use ( $type, &$nested ): bool {
				if ( ! $type( $el ) ) {
					return false;
				}
				if ( ElementorData::holds_elements( $el ) ) {
					++$nested['holders'];
					$nested['counts'] = ElementorData::inner_counts( $el, $nested['counts'] );
				}
				return true;
			}
		);
		if ( null !== $out ) {
			$out['nested'] = $nested;
		}
		return $out;
	}

	/**
	 * Elementor builds the page CSS again from the new data.
	 *
	 * @param array<string,mixed> $place Place.
	 */
	protected function after_write( array $place ): void {
		ElementorData::clear_post_css( (int) $place['id'] );
	}

	/**
	 * Message after a fix.
	 *
	 * @param int $instances Instances removed.
	 * @param int $places    Places written.
	 */
	protected function done_message( int $instances, int $places ): string {
		return sprintf(
			/* translators: 1: number of widgets, 2: number of places. */
			_n( 'Removed %1$d widget from %2$s.', 'Removed %1$d widgets from %2$s.', $instances, 'strata-site-audit' ),
			$instances,
			/* translators: %d: number of places. */
			sprintf( _n( '%d place', '%d places', $places, 'strata-site-audit' ), $places )
		);
	}

	/**
	 * Message after an undo.
	 */
	protected function restored_message(): string {
		return __( 'Widgets restored.', 'strata-site-audit' );
	}
}
