<?php
/**
 * Edits raw Elementor data.
 *
 * @package Strata
 */

namespace Strata\Adapters\Builder;

defined( 'ABSPATH' ) || exit;

/**
 * Takes elements out of an `_elementor_data` value. Objects stay objects and lists stay lists, so an
 * element that is not removed is written back the way Elementor itself encodes it.
 */
final class ElementorData {
	/**
	 * The generic layout elements that structure whole pages: removing one type from every page would take most
	 * of the site's content with it, which is never an audit fix. e-div-block and e-flexbox are the atomic
	 * editor's containers. Widgets that hold content of their own (a slider, tabs, a third-party container) are
	 * not here: they can be removed, with everything inside them, after a warning that counts what goes.
	 */
	const LAYOUT = array( 'section', 'column', 'container', 'inner-section', 'e-div-block', 'e-flexbox' );

	/**
	 * Whether an element or widget type is a generic layout element.
	 *
	 * @param string $type Element or widget type.
	 */
	public static function is_layout( string $type ): bool {
		return in_array( strtolower( trim( $type ) ), self::LAYOUT, true );
	}

	/**
	 * Whether an element holds other elements.
	 *
	 * @param mixed $el Element object.
	 */
	public static function holds_elements( $el ): bool {
		return is_object( $el ) && isset( $el->elements ) && is_array( $el->elements ) && array() !== $el->elements;
	}

	/**
	 * Every element inside an element, at any depth, counted by type: a widget by its widget type, any other
	 * element by its element type (container, section, column).
	 *
	 * @param mixed             $el     Element object.
	 * @param array<string,int> $counts Counts, added to.
	 * @return array<string,int>
	 */
	public static function inner_counts( $el, array $counts = array() ): array {
		if ( ! self::holds_elements( $el ) ) {
			return $counts;
		}
		foreach ( $el->elements as $child ) {
			if ( ! is_object( $child ) ) {
				continue;
			}
			$type            = 'widget' === ( $child->elType ?? 'widget' ) && isset( $child->widgetType ) ? (string) $child->widgetType : (string) ( $child->elType ?? '' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Elementor's keys.
			$type            = '' === $type ? 'element' : $type;
			$counts[ $type ] = ( $counts[ $type ] ?? 0 ) + 1;
			$counts          = self::inner_counts( $child, $counts );
		}
		return $counts;
	}

	/**
	 * The element list of a raw value, or null when it is not Elementor JSON.
	 *
	 * @param string $raw Raw meta value.
	 * @return array<int,mixed>|null
	 */
	public static function decode( string $raw ): ?array {
		if ( '' === trim( $raw ) || strlen( $raw ) > ElementorAdapter::MAX_BYTES ) {
			return null;
		}
		$data = json_decode( $raw );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Removes every element the matcher accepts, at any depth.
	 *
	 * @param array<int,mixed> $elements Elements.
	 * @param callable         $matches  Takes an element object, returns true to remove it.
	 * @param int              $removed  Count of elements removed, added to.
	 * @return array<int,mixed>
	 */
	public static function remove( array $elements, callable $matches, int &$removed ): array {
		$out = array();
		foreach ( $elements as $el ) {
			if ( is_object( $el ) ) {
				if ( $matches( $el ) ) {
					++$removed;
					continue;
				}
				if ( isset( $el->elements ) && is_array( $el->elements ) ) {
					$el->elements = self::remove( $el->elements, $matches, $removed );
				}
			}
			$out[] = $el;
		}
		return $out;
	}

	/**
	 * The raw value with matching elements removed, and how many were; null when the value is not Elementor JSON.
	 *
	 * @param string   $raw     Raw meta value.
	 * @param callable $matches Takes an element object, returns true to remove it.
	 * @return array{value:string,removed:int}|null
	 */
	public static function without( string $raw, callable $matches ): ?array {
		$elements = self::decode( $raw );
		if ( null === $elements ) {
			return null;
		}
		$removed = 0;
		$kept    = self::remove( $elements, $matches, $removed );
		if ( 0 === $removed ) {
			return array(
				'value'   => $raw,
				'removed' => 0,
			);
		}
		$value = wp_json_encode( $kept );
		return false === $value ? null : array(
			'value'   => $value,
			'removed' => $removed,
		);
	}

	/**
	 * A matcher for every widget of one type.
	 *
	 * @param string $widget Widget type.
	 */
	public static function widget_type( string $widget ): callable {
		return static function ( $el ) use ( $widget ): bool {
			return 'widget' === ( $el->elType ?? 'widget' ) && isset( $el->widgetType ) && $widget === (string) $el->widgetType; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Elementor's keys.
		};
	}

	/**
	 * A matcher for one element by its id. With a widget type, the element must also be a widget of that type,
	 * so an id that collides with a section's or a container's never removes the container.
	 *
	 * @param string $id     Element id.
	 * @param string $widget Widget type the element must be, or '' for any element.
	 */
	public static function element_id( string $id, string $widget = '' ): callable {
		return static function ( $el ) use ( $id, $widget ): bool {
			if ( ! isset( $el->id ) || $id !== (string) $el->id ) {
				return false;
			}
			return '' === $widget || ( 'widget' === ( $el->elType ?? 'widget' ) && isset( $el->widgetType ) && $widget === (string) $el->widgetType ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Elementor's keys.
		};
	}

	/**
	 * Drops the CSS and the element cache Elementor keeps for a post, so the page is built again from the new
	 * data on the next view (with the element cache on, a removed widget would otherwise still render). Every
	 * Strata write to a post's Elementor data, page settings or custom code, and its Undo, calls this.
	 *
	 * @param int $post_id Post.
	 */
	public static function clear_post_css( int $post_id ): void {
		delete_post_meta( $post_id, '_elementor_css' );
		delete_post_meta( $post_id, '_elementor_element_cache' );
		$class = '\\Elementor\\Core\\Files\\CSS\\Post';
		if ( class_exists( $class ) && is_callable( array( $class, 'create' ) ) ) {
			$css = call_user_func( array( $class, 'create' ), $post_id );
			if ( is_object( $css ) && method_exists( $css, 'delete' ) ) {
				$css->delete();
			}
		}
	}
}
