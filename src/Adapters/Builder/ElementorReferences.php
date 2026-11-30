<?php
/**
 * Finds what an Elementor document references.
 *
 * @package Strata
 */

namespace Strata\Adapters\Builder;

defined( 'ABSPATH' ) || exit;

use Strata\Domain\Node;

/**
 * Extracts globals, templates, popups, links, code and widgets from an Elementor tree.
 */
class ElementorReferences {
	const CODE_WIDGETS = array(
		'html'      => 'html',
		'shortcode' => 'shortcode',
	);

	/**
	 * Everything a document references.
	 *
	 * @param Node $root Document root.
	 * @return array{globals: string[], templates: int[], popups: int[], links: array<int,array<string,string>>, html: array<int,array<string,string>>, css: array<int,array<string,string>>, widgets: array<int,array<string,string>>}
	 */
	public function extract( Node $root ): array {
		$out = array(
			'globals'   => array(),
			'templates' => array(),
			'popups'    => array(),
			'links'     => array(),
			'html'      => array(),
			'css'       => array(),
			'widgets'   => array(),
		);
		$root->walk(
			function ( Node $n ) use ( &$out ) {
				if ( 'root' === $n->id && 'document' === $n->el_type ) {
					return;
				}
				foreach ( $this->globals_in_settings( $n->settings ) as $g ) {
					$out['globals'][] = $g;
				}
				if ( 'widget' === $n->el_type && null !== $n->widget ) {
					$out['widgets'][] = array(
						'node_id' => $n->id,
						'widget'  => $n->widget,
					);
					// The Template widget, loop grids and carousels name a template; a global widget names its library post.
					if ( ! empty( $n->settings['template_id'] ) && is_numeric( $n->settings['template_id'] ) ) {
						$out['templates'][] = (int) $n->settings['template_id'];
					}
					if ( 'global' === $n->widget && ! empty( $n->settings['templateID'] ) ) {
						$out['templates'][] = (int) $n->settings['templateID'];
					}
					foreach ( self::more_templates( $n->widget, $n->settings ) as $tid ) {
						$out['templates'][] = $tid;
					}
					if ( isset( self::CODE_WIDGETS[ $n->widget ] ) ) {
						$code = (string) ( $n->settings[ self::CODE_WIDGETS[ $n->widget ] ] ?? '' );
						if ( '' !== trim( $code ) ) {
							$out['html'][] = array(
								'node_id' => $n->id,
								'widget'  => $n->widget,
								'code'    => $code,
							);
						}
					}
				}
				if ( ! empty( $n->settings['custom_css'] ) && is_string( $n->settings['custom_css'] ) ) {
					$out['css'][] = array(
						'node_id' => $n->id,
						'code'    => $n->settings['custom_css'],
					);
				}
				$this->scan_settings( $n, $n->settings, '', $out );
			}
		);
		foreach ( array( 'globals', 'templates', 'popups' ) as $key ) {
			$out[ $key ] = array_values( array_unique( $out[ $key ] ) );
		}
		return $out;
	}

	/**
	 * Typed global references ("color:id" or "font:id") anywhere in a settings array.
	 *
	 * @param array<string,mixed> $settings Settings.
	 * @return string[]
	 */
	public function globals_in_settings( array $settings ): array {
		$found = array();
		array_walk_recursive(
			$settings,
			static function ( $value ) use ( &$found ) {
				if ( ! is_string( $value ) ) {
					return;
				}
				if ( preg_match( '#globals/(colors|typography)\?id=([\w-]+)#', $value, $m ) ) {
					$found[] = ( 'colors' === $m[1] ? 'color:' : 'font:' ) . $m[2];
				}
				// Custom CSS and HTML can use a global through the CSS variable Elementor prints for it.
				if ( false !== strpos( $value, '--e-global-' ) ) {
					foreach ( self::css_variable_globals( $value ) as $ref ) {
						$found[] = $ref;
					}
				}
			}
		);
		return array_values( array_unique( $found ) );
	}

	/**
	 * Typed global references in CSS variables: var(--e-global-color-ID) and var(--e-global-typography-ID-...).
	 *
	 * @param string $text CSS or HTML.
	 * @return string[]
	 */
	public static function css_variable_globals( string $text ): array {
		$found = array();
		if ( preg_match_all( '/--e-global-(color|typography)-([A-Za-z0-9]+)/', $text, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $hit ) {
				$found[] = ( 'color' === $hit[1] ? 'color:' : 'font:' ) . $hit[2];
			}
		}
		return array_values( array_unique( $found ) );
	}

	/**
	 * Walks settings for links, template shortcodes and popup references.
	 *
	 * @param Node                 $n     Node.
	 * @param array<string,mixed>  $value Settings subtree.
	 * @param string               $path  Dotted path.
	 * @param array<string,mixed>  $out        Output accumulator.
	 * @param bool                 $overridden Whether a dynamic tag replaces this subtree's static link.
	 */
	private function scan_settings( Node $n, array $value, string $path, array &$out, bool $overridden = false ): void {
		if ( isset( $value['url'] ) && is_string( $value['url'] ) && '' !== $path ) {
			$url = trim( $value['url'] );
			if ( 0 === strpos( $url, '#elementor-action' ) ) {
				$popup = $this->popup_from_action( $url );
				if ( null !== $popup ) {
					$out['popups'][] = $popup;
				}
			} elseif ( '' !== $url && '#' !== $url[0] && ! $overridden ) {
				$out['links'][] = array(
					'node_id' => $n->id,
					'widget'  => (string) $n->widget,
					'setting' => $path,
					'url'     => $url,
				);
			}
		}
		foreach ( $value as $key => $child ) {
			$child_path = '' === $path ? (string) $key : $path . '.' . $key;
			if ( is_array( $child ) ) {
				if ( '__globals__' === $key ) {
					continue;
				}
				// A dynamic tag on this control replaces the static link, which Elementor keeps but never shows. Its
				// popup and template references are still read: a reference kept is never mistaken for unused.
				$dynamic = '__dynamic__' !== $key && isset( $value['__dynamic__'] ) && is_array( $value['__dynamic__'] ) && ! empty( $value['__dynamic__'][ $key ] );
				$this->scan_settings( $n, $child, $child_path, $out, $overridden || $dynamic );
			} elseif ( is_string( $child ) ) {
				if ( '__dynamic__' === substr( $path, 0, 11 ) ) {
					$decoded = urldecode( $child );
					if ( preg_match_all( '/"popup"\s*:\s*"(\d+)"/', $decoded, $m ) ) {
						foreach ( $m[1] as $id ) {
							$out['popups'][] = (int) $id;
						}
					}
				}
				if ( preg_match_all( '/\[elementor-template\s+id=["\']?(\d+)/', $child, $m ) ) {
					foreach ( $m[1] as $id ) {
						$out['templates'][] = (int) $id;
					}
				}
			}
		}
	}

	/**
	 * Templates a widget names in other settings than `template_id`. Each can only add a use, so a key that a
	 * version of Elementor does not have changes nothing.
	 *
	 * - A Loop Grid or Loop Carousel shows other templates for some items: `alternate_templates[].template_id`.
	 * - A Form (or any widget with an action) opens a popup after it is sent: `popup_action_popup_id`.
	 * - The WordPress widget "Elementor Library" placed in a page: `wp.template_id` of `wp-widget-elementor-library`.
	 *
	 * These are Elementor Pro settings; its source is not public, so the names are the ones its saved data shows.
	 *
	 * @param string              $widget   Widget type.
	 * @param array<string,mixed> $settings Its settings.
	 * @return int[]
	 */
	public static function more_templates( string $widget, array $settings ): array {
		$ids = array();
		if ( isset( $settings['alternate_templates'] ) && is_array( $settings['alternate_templates'] ) ) {
			foreach ( $settings['alternate_templates'] as $row ) {
				if ( is_array( $row ) && isset( $row['template_id'] ) && is_numeric( $row['template_id'] ) ) {
					$ids[] = (int) $row['template_id'];
				}
			}
		}
		if ( isset( $settings['popup_action_popup_id'] ) && is_numeric( $settings['popup_action_popup_id'] ) ) {
			$ids[] = (int) $settings['popup_action_popup_id'];
		}
		if ( 'wp-widget-elementor-library' === $widget && isset( $settings['wp'] ) && is_array( $settings['wp'] ) && isset( $settings['wp']['template_id'] ) && is_numeric( $settings['wp']['template_id'] ) ) {
			$ids[] = (int) $settings['wp']['template_id'];
		}
		return array_values( array_filter( $ids ) );
	}

	/**
	 * Popup id from an "#elementor-action:action=popup:open&settings=BASE64" link.
	 *
	 * @param string $url URL.
	 */
	public function popup_from_action( string $url ): ?int {
		$decoded = urldecode( $url );
		if ( false === strpos( $decoded, 'popup' ) || ! preg_match( '/settings=([A-Za-z0-9+\/=]+)/', $decoded, $m ) ) {
			return null;
		}
		$json = json_decode( (string) base64_decode( $m[1], true ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Elementor encodes popup action settings this way.
		return is_array( $json ) && ! empty( $json['id'] ) ? (int) $json['id'] : null;
	}
}
