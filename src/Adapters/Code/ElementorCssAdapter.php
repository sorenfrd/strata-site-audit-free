<?php
/**
 * Elementor custom CSS (kit, page, element).
 *
 * @package Strata
 */

namespace Strata\Adapters\Code;

defined( 'ABSPATH' ) || exit;

use Strata\Adapters\Builder\ElementorAdapter;
use Strata\Adapters\Builder\ElementorData;
use Strata\Adapters\Builder\InvalidDocumentData;
use Strata\Adapters\Builder\ElementorReferences;
use Strata\Contracts\CodeSourceAdapter;
use Strata\Contracts\DocumentCodeSource;
use Strata\Contracts\WritableCodeSource;
use Strata\Domain\CodeUnit;

/**
 * Custom CSS from the Elementor kit, page settings and element settings. The "selector" placeholder is
 * replaced with the selector Elementor generates, so rules compare correctly with other sources.
 */
class ElementorCssAdapter implements CodeSourceAdapter, DocumentCodeSource, WritableCodeSource {
	/** @var ElementorAdapter */
	private $elementor;
	/** @var ElementorReferences */
	private $refs;

	/**
	 * @param ElementorAdapter    $elementor Reader.
	 * @param ElementorReferences $refs      Extractor.
	 */
	public function __construct( ElementorAdapter $elementor, ElementorReferences $refs ) {
		$this->elementor = $elementor;
		$this->refs      = $refs;
	}

	/**
	 * Adapter id.
	 */
	public function id(): string {
		return 'elementor-css';
	}

	/**
	 * Label.
	 */
	public function label(): string {
		return __( 'Elementor custom CSS', 'strata-site-audit' );
	}

	/**
	 * Whether Elementor data exists.
	 */
	public function is_active(): bool {
		return $this->elementor->is_active() || null !== $this->elementor->kit_id();
	}

	/**
	 * Units. A document whose data is not valid JSON gives its page CSS only and does not stop the list.
	 *
	 * @return iterable<CodeUnit>
	 * @throws \UnexpectedValueException When a document's data is there but too large to read: the units
	 *                                   after it are not listed.
	 */
	public function list_units(): iterable {
		foreach ( $this->list_document_ids() as $document ) {
			try {
				yield from $this->units_of_document( $document );
			} catch ( InvalidDocumentData $e ) {
				// Its element CSS counts as absent; the documents after it are still listed.
				continue;
			}
		}
	}

	/**
	 * "kit" when a kit exists, then every Elementor document other than the kit, unread.
	 *
	 * @return iterable<string>
	 */
	public function list_document_ids(): iterable {
		$kit = $this->elementor->kit_id();
		if ( null !== $kit ) {
			yield 'kit';
		}
		foreach ( $this->elementor->list_documents() as $post_id ) {
			if ( $post_id !== $kit ) {
				yield (string) $post_id;
			}
		}
	}

	/**
	 * The kit's CSS, or a document's page CSS and element CSS (one parse).
	 *
	 * A document whose data cannot be read gives its page CSS and then throws, so the code inventory can say
	 * which page it was instead of losing the units without a word. get_unit() answers null for such a
	 * document.
	 *
	 * @param string $document "kit" or a post id.
	 * @return iterable<CodeUnit>
	 * @throws InvalidDocumentData       When the document's data is not valid JSON: its element CSS counts as absent.
	 * @throws \UnexpectedValueException When the data is too large: its element CSS is not known to be absent.
	 */
	public function units_of_document( string $document ): iterable {
		if ( 'kit' === $document ) {
			yield from $this->kit_units();
			return;
		}
		if ( ! ctype_digit( $document ) ) {
			return;
		}
		yield from $this->page_units( (int) $document );
		yield from $this->element_units( (int) $document );
	}

	/**
	 * One unit by "kit", "<post>" or "<post>:<node>", reading only what the id names.
	 *
	 * @param string $native_id Id.
	 */
	public function get_unit( string $native_id ): ?CodeUnit {
		if ( 'kit' === $native_id ) {
			foreach ( $this->kit_units() as $unit ) {
				return $unit;
			}
			return null;
		}
		$parts = explode( ':', $native_id, 2 );
		if ( ! ctype_digit( $parts[0] ) ) {
			return null;
		}
		$post_id = (int) $parts[0];
		if ( $post_id === $this->elementor->kit_id() || ! $this->elementor->is_document( $post_id ) ) {
			return null;
		}
		$units = 1 === count( $parts ) ? $this->page_units( $post_id ) : $this->element_units( $post_id, $parts[1] );
		try {
			foreach ( $units as $unit ) {
				return $unit;
			}
		} catch ( \UnexpectedValueException $e ) {
			return null;
		}
		return null;
	}

	/**
	 * The kit's custom CSS, if any.
	 *
	 * @return iterable<CodeUnit>
	 */
	private function kit_units(): iterable {
		$kit = $this->elementor->kit_id();
		if ( null === $kit ) {
			return;
		}
		$css = (string) ( $this->elementor->kit_settings()['custom_css'] ?? '' );
		if ( '' !== trim( $css ) ) {
			yield $this->unit( 'kit', $css, '.elementor-kit-' . $kit, 'kit', $kit, __( 'Elementor site CSS (kit)', 'strata-site-audit' ) );
		}
	}

	/**
	 * The page-settings CSS of one document, if any.
	 *
	 * @param int $post_id Document.
	 * @return iterable<CodeUnit>
	 */
	private function page_units( int $post_id ): iterable {
		$css = (string) ( $this->elementor->page_settings( $post_id )['custom_css'] ?? '' );
		if ( '' !== trim( $css ) ) {
			yield $this->unit( (string) $post_id, $css, 'body.elementor-page-' . $post_id, 'page', $post_id, sprintf( /* translators: %s: page title. */ __( 'Elementor page CSS: %s', 'strata-site-audit' ), html_entity_decode( get_the_title( $post_id ), ENT_QUOTES ) ) );
		}
	}

	/**
	 * Element CSS in one document.
	 *
	 * @param int         $post_id Document.
	 * @param string|null $node_id Only this node, or null for all.
	 * @return iterable<CodeUnit>
	 * @throws \UnexpectedValueException When the document's data is unreadable or too large.
	 */
	private function element_units( int $post_id, ?string $node_id = null ): iterable {
		$root = $this->elementor->parse_document( $post_id );
		if ( null === $root ) {
			return;
		}
		$title = get_the_title( $post_id );
		foreach ( $this->refs->extract( $root )['css'] as $c ) {
			if ( null !== $node_id && $c['node_id'] !== $node_id ) {
				continue;
			}
			yield $this->unit( $post_id . ':' . $c['node_id'], $c['code'], '.elementor-' . $post_id . ' .elementor-element.elementor-element-' . $c['node_id'], 'element', $post_id, sprintf( /* translators: 1: page title, 2: element id. */ __( 'Elementor element CSS: %1$s #%2$s', 'strata-site-audit' ), html_entity_decode( $title, ENT_QUOTES ), $c['node_id'] ) );
		}
	}

	/**
	 * The custom CSS as Elementor stores it, with its "selector" placeholder (same lines as the unit's code).
	 *
	 * @param string $native_id "kit", "<post>" or "<post>:<node>".
	 */
	public function read_code( string $native_id ): ?string {
		$where = $this->where( $native_id );
		if ( null === $where ) {
			return null;
		}
		if ( null !== $where[1] ) {
			return ElementorElementSetting::read( $where[0], $where[1], ElementorElementSetting::CSS );
		}
		$settings = get_post_meta( $where[0], '_elementor_page_settings', true );
		return is_array( $settings ) && isset( $settings['custom_css'] ) && is_string( $settings['custom_css'] ) ? $settings['custom_css'] : null;
	}

	/**
	 * Saves the custom CSS of the kit, a page or an element.
	 *
	 * @param string $native_id "kit", "<post>" or "<post>:<node>".
	 * @param string $code      CSS with Elementor's placeholder.
	 */
	public function write_code( string $native_id, string $code ): bool {
		$where = $this->where( $native_id );
		if ( null === $where ) {
			return false;
		}
		if ( null !== $where[1] ) {
			return ElementorElementSetting::write( $where[0], $where[1], ElementorElementSetting::CSS, $code );
		}
		$settings = get_post_meta( $where[0], '_elementor_page_settings', true );
		if ( ! is_array( $settings ) ) {
			return false;
		}
		$settings['custom_css'] = $code;
		update_post_meta( $where[0], '_elementor_page_settings', wp_slash( $settings ) );
		ElementorData::clear_post_css( $where[0] );
		return $this->read_code( $native_id ) === $code;
	}

	/**
	 * Post id, and node id for element CSS, of a unit id; null when it names nothing Strata reads.
	 *
	 * @param string $native_id Id.
	 * @return array{0:int,1:string|null}|null
	 */
	private function where( string $native_id ): ?array {
		if ( 'kit' === $native_id ) {
			$kit = $this->elementor->kit_id();
			return null === $kit ? null : array( $kit, null );
		}
		$parts = explode( ':', $native_id, 2 );
		if ( ! ctype_digit( $parts[0] ) ) {
			return null;
		}
		$post_id = (int) $parts[0];
		if ( $post_id === $this->elementor->kit_id() || ! $this->elementor->is_document( $post_id ) ) {
			return null;
		}
		return array( $post_id, isset( $parts[1] ) && '' !== $parts[1] ? $parts[1] : null );
	}

	/**
	 * Not supported.
	 *
	 * @param string $native_id Id.
	 * @param bool   $on        State.
	 * @throws \LogicException Always.
	 */
	public function set_enabled( string $native_id, bool $on ): bool {
		throw new \LogicException( 'Elementor CSS cannot be toggled.' );
	}

	/**
	 * Builds a unit with the selector placeholder resolved.
	 *
	 * @param string $native   Native id.
	 * @param string $css      CSS.
	 * @param string $selector Replacement for "selector".
	 * @param string $location kit, page or element.
	 * @param int    $post_id  Post.
	 * @param string $label    Label.
	 */
	private function unit( string $native, string $css, string $selector, string $location, int $post_id, string $label ): CodeUnit {
		$code = (string) preg_replace( '/(?<![\w-])selector(?![\w-])/', $selector, $css );
		return new CodeUnit( 'elementor-css:' . $native, 'elementor-css', 'css', $code, $location, true, 40, admin_url( 'post.php?post=' . $post_id . '&action=elementor' ), null, false, $label );
	}
}
