<?php
/**
 * Elementor storage reader.
 *
 * @package Strata
 */

namespace Strata\Adapters\Builder;

defined( 'ABSPATH' ) || exit;

use Strata\Contracts\BuilderAdapter;
use Strata\Domain\Asset;
use Strata\Domain\Node;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- read-only scans of core tables; results are not cached on purpose.

/**
 * Reads Elementor documents, templates, kit globals and Theme Builder conditions straight from the database,
 * so it works even when Elementor itself is deactivated.
 */
class ElementorAdapter implements BuilderAdapter {
	const MAX_BYTES = 5242880;

	/**
	 * Adapter id.
	 */
	public function id(): string {
		return 'elementor';
	}

	/**
	 * Whether any post is built with Elementor.
	 */
	public function is_active(): bool {
		global $wpdb;
		return null !== $wpdb->get_var( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_elementor_edit_mode' AND meta_value = 'builder' LIMIT 1" );
	}

	/**
	 * Post IDs of Elementor documents, excluding revisions, auto-drafts and trash.
	 *
	 * @return iterable<int>
	 */
	public function list_documents(): iterable {
		global $wpdb;
		$ids = $wpdb->get_col(
			"SELECT p.ID FROM {$wpdb->posts} p
			INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_elementor_edit_mode' AND m.meta_value = 'builder'
			WHERE p.post_type <> 'revision' AND p.post_status NOT IN ('auto-draft','trash','inherit')
			ORDER BY p.ID ASC"
		);
		foreach ( $ids as $id ) {
			yield (int) $id;
		}
	}

	/**
	 * Whether one post is a document the listing would include.
	 *
	 * @param int $post_id Post id.
	 */
	public function is_document( int $post_id ): bool {
		global $wpdb;
		return null !== $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_elementor_edit_mode' AND m.meta_value = 'builder'
				WHERE p.ID = %d AND p.post_type <> 'revision' AND p.post_status NOT IN ('auto-draft','trash','inherit')",
				$post_id
			)
		);
	}

	/**
	 * Document tree.
	 *
	 * @param int $post_id Post id.
	 * @throws InvalidDocumentData       When the data is not valid JSON.
	 * @throws \UnexpectedValueException When the data is too large.
	 */
	public function parse_document( int $post_id ): ?Node {
		$raw = get_post_meta( $post_id, '_elementor_data', true );
		if ( is_array( $raw ) ) {
			$data = $raw;
		} else {
			$raw = (string) $raw;
			if ( '' === trim( $raw ) ) {
				return null;
			}
			if ( strlen( $raw ) > self::MAX_BYTES ) {
				throw new \UnexpectedValueException( 'Elementor data is larger than 5 MB.' );
			}
			$data = json_decode( $raw, true );
			if ( is_string( $data ) ) {
				$data = json_decode( $data, true );
			}
			if ( ! is_array( $data ) ) {
				throw new InvalidDocumentData( 'Elementor data is not valid JSON: ' . json_last_error_msg() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- plain text: the admin shows it as text.
			}
		}
		$root           = self::tree_from_array( $data );
		$root->settings = array( 'post_id' => $post_id );
		return $root;
	}

	/**
	 * Templates, popups and kit globals.
	 *
	 * @return Asset[]
	 */
	public function list_assets(): array {
		global $wpdb;
		$assets = array();
		$rows   = $wpdb->get_results(
			"SELECT p.ID, p.post_title, p.post_status, m.meta_value AS template_type FROM {$wpdb->posts} p
			LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_elementor_template_type'
			WHERE p.post_type = 'elementor_library' AND p.post_status NOT IN ('auto-draft','trash','inherit')
			ORDER BY p.ID ASC",
			ARRAY_A
		);
		foreach ( $rows ? $rows : array() as $row ) {
			$type = (string) $row['template_type'];
			if ( 'kit' === $type ) {
				continue;
			}
			$assets[] = new Asset(
				'popup' === $type ? 'popup' : 'template',
				'elementor',
				'elementor:template:' . (int) $row['ID'],
				'' === (string) $row['post_title'] ? '#' . (int) $row['ID'] : (string) $row['post_title'],
				array(
					'post_id'       => (int) $row['ID'],
					'template_type' => '' === $type ? 'page' : $type,
					'status'        => (string) $row['post_status'],
				)
			);
		}

		$settings = $this->kit_settings();
		$groups   = array(
			'system_colors'     => array( 'global_color', 'system', 'color' ),
			'custom_colors'     => array( 'global_color', 'custom', 'color' ),
			'system_typography' => array( 'global_font', 'system', 'font' ),
			'custom_typography' => array( 'global_font', 'custom', 'font' ),
		);
		foreach ( $groups as $key => $info ) {
			foreach ( (array) ( $settings[ $key ] ?? array() ) as $entry ) {
				if ( ! is_array( $entry ) || empty( $entry['_id'] ) ) {
					continue;
				}
				$id       = (string) $entry['_id'];
				$assets[] = new Asset(
					$info[0],
					'elementor',
					'elementor:' . $info[2] . ':' . $id,
					(string) ( $entry['title'] ?? $id ),
					array(
						'global_id' => $id,
						'ref'       => $info[2] . ':' . $id,
						'group'     => $info[1],
						'setting'   => $key,
						'value'     => (string) ( $entry['color'] ?? $entry['typography_font_family'] ?? '' ),
					)
				);
			}
		}
		return $assets;
	}

	/**
	 * Theme Builder conditions per template id.
	 *
	 * @return array<int,string[]>
	 */
	public function conditions(): array {
		$out = array();
		foreach ( $this->raw_conditions() as $templates ) {
			foreach ( (array) $templates as $template_id => $conditions ) {
				$out[ (int) $template_id ] = array_values( array_map( 'strval', (array) $conditions ) );
			}
		}
		return $out;
	}

	/**
	 * Theme Builder location type (header, footer, single...) per template id.
	 *
	 * @return array<int,string>
	 */
	public function condition_types(): array {
		$out = array();
		foreach ( $this->raw_conditions() as $type => $templates ) {
			foreach ( array_keys( (array) $templates ) as $template_id ) {
				$out[ (int) $template_id ] = (string) $type;
			}
		}
		return $out;
	}

	/**
	 * Widget types Elementor has registered right now, or null when Elementor is not loaded.
	 *
	 * @return string[]|null
	 */
	public function registered_widgets(): ?array {
		if ( ! class_exists( '\\Elementor\\Plugin' ) || ! isset( \Elementor\Plugin::$instance->widgets_manager ) ) {
			return null;
		}
		return array_keys( (array) \Elementor\Plugin::$instance->widgets_manager->get_widget_types() );
	}

	/**
	 * Active kit post id.
	 */
	public function kit_id(): ?int {
		$id = (int) get_option( 'elementor_active_kit', 0 );
		return $id > 0 ? $id : null;
	}

	/**
	 * Active kit page settings.
	 *
	 * @return array<string,mixed>
	 */
	public function kit_settings(): array {
		$kit = $this->kit_id();
		if ( null === $kit ) {
			return array();
		}
		$settings = get_post_meta( $kit, '_elementor_page_settings', true );
		return is_array( $settings ) ? $settings : array();
	}

	/**
	 * Document-level page settings.
	 *
	 * @param int $post_id Post id.
	 * @return array<string,mixed>
	 */
	public function page_settings( int $post_id ): array {
		$settings = get_post_meta( $post_id, '_elementor_page_settings', true );
		return is_array( $settings ) ? $settings : array();
	}

	/**
	 * Post status.
	 *
	 * @param int $post_id Post id.
	 */
	public function document_status( int $post_id ): string {
		return (string) get_post_status( $post_id );
	}

	/**
	 * Raw conditions option.
	 *
	 * @return array<string,mixed>
	 */
	private function raw_conditions(): array {
		$raw = get_option( 'elementor_pro_theme_builder_conditions', array() );
		return is_array( $raw ) ? $raw : array();
	}

	/**
	 * Builds a document tree from decoded Elementor data.
	 *
	 * @param array<int,mixed> $data Decoded _elementor_data.
	 */
	public static function tree_from_array( array $data ): Node {
		return new Node( 'root', 'document', null, array(), self::nodes( $data ) );
	}

	/**
	 * Converts element arrays to Nodes.
	 *
	 * @param array<int,mixed> $elements Elements.
	 * @return Node[]
	 */
	private static function nodes( array $elements ): array {
		$out = array();
		foreach ( $elements as $el ) {
			if ( ! is_array( $el ) ) {
				continue;
			}
			$type     = (string) ( $el['elType'] ?? 'widget' );
			$settings = is_array( $el['settings'] ?? null ) ? $el['settings'] : array();
			// A global widget keeps the id of its library post next to its settings, not in them.
			if ( ! empty( $el['templateID'] ) && ! isset( $settings['templateID'] ) ) {
				$settings['templateID'] = (int) $el['templateID'];
			}
			$out[] = new Node(
				(string) ( $el['id'] ?? '' ),
				in_array( $type, array( 'section', 'column', 'container', 'widget' ), true ) ? $type : 'widget',
				isset( $el['widgetType'] ) ? (string) $el['widgetType'] : null,
				$settings,
				is_array( $el['elements'] ?? null ) ? self::nodes( $el['elements'] ) : array()
			);
		}
		return $out;
	}
}
