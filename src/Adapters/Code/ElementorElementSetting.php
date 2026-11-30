<?php
/**
 * Reads and writes one setting of one element in a document's Elementor data.
 *
 * @package Strata
 */

namespace Strata\Adapters\Code;

defined( 'ABSPATH' ) || exit;

use Strata\Adapters\Builder\ElementorData;
use Strata\Adapters\Builder\ElementorReferences;

/**
 * Element code (custom CSS, an HTML or Shortcode widget's code) lives inside the document's _elementor_data
 * JSON. These helpers find the element by id and read or replace one string setting, leaving the rest of
 * the data as it is.
 */
final class ElementorElementSetting {
	/** Setting that holds an element's custom CSS. */
	const CSS = 'custom_css';

	/**
	 * A setting's value, or null when the element or the setting is missing. A null key reads the code
	 * setting of an HTML or Shortcode widget.
	 *
	 * @param int         $post_id Document.
	 * @param string      $node_id Element id.
	 * @param string|null $key     Setting, or null for the widget's code.
	 */
	public static function read( int $post_id, string $node_id, ?string $key ): ?string {
		$data = self::data( $post_id );
		if ( null === $data ) {
			return null;
		}
		$el = self::find( $data, $node_id );
		if ( null === $el ) {
			return null;
		}
		$key = $key ?? self::code_key( $el );
		if ( null === $key || ! isset( $el['settings'][ $key ] ) || ! is_string( $el['settings'][ $key ] ) ) {
			return null;
		}
		return $el['settings'][ $key ];
	}

	/**
	 * Replaces a setting's value and saves the document's data.
	 *
	 * @param int         $post_id Document.
	 * @param string      $node_id Element id.
	 * @param string|null $key     Setting, or null for the widget's code.
	 * @param string      $value   New value.
	 */
	public static function write( int $post_id, string $node_id, ?string $key, string $value ): bool {
		$raw  = get_post_meta( $post_id, '_elementor_data', true );
		$data = self::data( $post_id );
		if ( null === $data ) {
			return false;
		}
		$done = false;
		$data = self::replace( $data, $node_id, $key, $value, $done );
		if ( ! $done ) {
			return false;
		}
		update_post_meta( $post_id, '_elementor_data', is_array( $raw ) ? wp_slash( $data ) : wp_slash( (string) wp_json_encode( $data ) ) );
		ElementorData::clear_post_css( $post_id );
		return self::read( $post_id, $node_id, $key ) === $value;
	}

	/**
	 * The document's elements, decoded.
	 *
	 * @param int $post_id Document.
	 * @return array<int|string,mixed>|null
	 */
	private static function data( int $post_id ): ?array {
		$raw = get_post_meta( $post_id, '_elementor_data', true );
		if ( is_array( $raw ) ) {
			return $raw;
		}
		$data = json_decode( (string) $raw, true );
		if ( is_string( $data ) ) {
			$data = json_decode( $data, true );
		}
		return is_array( $data ) ? $data : null;
	}

	/**
	 * The element with an id, searched depth first.
	 *
	 * @param array<int|string,mixed> $elements Elements.
	 * @param string                  $node_id  Id.
	 * @return array<string,mixed>|null
	 */
	private static function find( array $elements, string $node_id ): ?array {
		foreach ( $elements as $el ) {
			if ( ! is_array( $el ) ) {
				continue;
			}
			if ( (string) ( $el['id'] ?? '' ) === $node_id ) {
				return $el;
			}
			if ( isset( $el['elements'] ) && is_array( $el['elements'] ) ) {
				$found = self::find( $el['elements'], $node_id );
				if ( null !== $found ) {
					return $found;
				}
			}
		}
		return null;
	}

	/**
	 * The elements with one element's setting replaced.
	 *
	 * @param array<int|string,mixed> $elements Elements.
	 * @param string                  $node_id  Id.
	 * @param string|null             $key      Setting, or null for the widget's code.
	 * @param string                  $value    New value.
	 * @param bool                    $done     Set when the element was found and changed.
	 * @return array<int|string,mixed>
	 */
	private static function replace( array $elements, string $node_id, ?string $key, string $value, bool &$done ): array {
		foreach ( $elements as $i => $el ) {
			if ( $done || ! is_array( $el ) ) {
				continue;
			}
			if ( (string) ( $el['id'] ?? '' ) === $node_id ) {
				$name = $key ?? self::code_key( $el );
				if ( null !== $name && isset( $el['settings'][ $name ] ) && is_string( $el['settings'][ $name ] ) ) {
					$elements[ $i ]['settings'][ $name ] = $value;
					$done                                = true;
				}
				continue;
			}
			if ( isset( $el['elements'] ) && is_array( $el['elements'] ) ) {
				$elements[ $i ]['elements'] = self::replace( $el['elements'], $node_id, $key, $value, $done );
			}
		}
		return $elements;
	}

	/**
	 * The setting that holds a code widget's code, or null for other elements.
	 *
	 * @param array<string,mixed> $el Element.
	 */
	private static function code_key( array $el ): ?string {
		return ElementorReferences::CODE_WIDGETS[ (string) ( $el['widgetType'] ?? '' ) ] ?? null;
	}
}
