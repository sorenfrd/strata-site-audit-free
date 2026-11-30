<?php
/**
 * Elementor HTML and Shortcode widgets.
 *
 * @package Strata
 */

namespace Strata\Adapters\Code;

defined( 'ABSPATH' ) || exit;

use Strata\Adapters\Builder\ElementorAdapter;
use Strata\Adapters\Builder\ElementorReferences;
use Strata\Adapters\Builder\InvalidDocumentData;
use Strata\Contracts\CodeSourceAdapter;
use Strata\Contracts\DocumentCodeSource;
use Strata\Contracts\WritableCodeSource;
use Strata\Domain\CodeUnit;

/**
 * Code pasted into Elementor HTML and Shortcode widgets.
 */
class ElementorHtmlWidgetAdapter implements CodeSourceAdapter, DocumentCodeSource, WritableCodeSource {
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
		return 'elementor-html';
	}

	/**
	 * Label.
	 */
	public function label(): string {
		return __( 'Elementor HTML widgets', 'strata-site-audit' );
	}

	/**
	 * Whether Elementor documents exist.
	 */
	public function is_active(): bool {
		return $this->elementor->is_active();
	}

	/**
	 * Units. A document whose data is not valid JSON has none and does not stop the list.
	 *
	 * @return iterable<CodeUnit>
	 * @throws \UnexpectedValueException When a document's data is there but too large to read: the units
	 *                                   after it are not listed.
	 */
	public function list_units(): iterable {
		foreach ( $this->elementor->list_documents() as $post_id ) {
			try {
				yield from $this->units_in( $post_id );
			} catch ( InvalidDocumentData $e ) {
				// Its widgets count as absent; the documents after it are still listed.
				continue;
			}
		}
	}

	/**
	 * Every Elementor document, unread.
	 *
	 * @return iterable<string>
	 */
	public function list_document_ids(): iterable {
		foreach ( $this->elementor->list_documents() as $post_id ) {
			yield (string) $post_id;
		}
	}

	/**
	 * The HTML and shortcode widgets of one document (one parse).
	 *
	 * A document whose data cannot be read throws, so the code inventory can say which page it was instead
	 * of losing the units without a word. get_unit() answers null for such a document.
	 *
	 * @param string $document Post id.
	 * @return iterable<CodeUnit>
	 * @throws InvalidDocumentData       When the document's data is not valid JSON: its widgets count as absent.
	 * @throws \UnexpectedValueException When the data is too large: its widgets are not known to be absent.
	 */
	public function units_of_document( string $document ): iterable {
		if ( ctype_digit( $document ) ) {
			yield from $this->units_in( (int) $document );
		}
	}

	/**
	 * One widget by "<post>:<node>", parsing only that document.
	 *
	 * @param string $native_id Id.
	 */
	public function get_unit( string $native_id ): ?CodeUnit {
		$parts = explode( ':', $native_id, 2 );
		if ( 2 !== count( $parts ) || ! ctype_digit( $parts[0] ) || '' === $parts[1] ) {
			return null;
		}
		$post_id = (int) $parts[0];
		if ( ! $this->elementor->is_document( $post_id ) ) {
			return null;
		}
		try {
			foreach ( $this->units_in( $post_id, $parts[1] ) as $unit ) {
				return $unit;
			}
		} catch ( \UnexpectedValueException $e ) {
			return null;
		}
		return null;
	}

	/**
	 * HTML and shortcode widgets in one document.
	 *
	 * @param int         $post_id Document.
	 * @param string|null $node_id Only this node, or null for all.
	 * @return iterable<CodeUnit>
	 * @throws \UnexpectedValueException When the document's data is unreadable or too large.
	 */
	private function units_in( int $post_id, ?string $node_id = null ): iterable {
		$root = $this->elementor->parse_document( $post_id );
		if ( null === $root ) {
			return;
		}
		$title = html_entity_decode( get_the_title( $post_id ), ENT_QUOTES );
		foreach ( $this->refs->extract( $root )['html'] as $h ) {
			if ( null !== $node_id && $h['node_id'] !== $node_id ) {
				continue;
			}
			yield new CodeUnit(
				'elementor-html:' . $post_id . ':' . $h['node_id'],
				'elementor-html',
				'html',
				$h['code'],
				$title,
				get_post_status( $post_id ) === 'publish', // phpcs:ignore WordPress.PHP.YodaConditions.NotYoda -- argument expression, not a condition.
				10,
				admin_url( 'post.php?post=' . $post_id . '&action=elementor' ),
				null,
				false,
				sprintf( '%s widget on %s', 'shortcode' === $h['widget'] ? 'Shortcode' : 'HTML', $title )
			);
		}
	}

	/**
	 * The widget's code.
	 *
	 * @param string $native_id "<post>:<node>".
	 */
	public function read_code( string $native_id ): ?string {
		$where = $this->where( $native_id );
		return null === $where ? null : ElementorElementSetting::read( $where[0], $where[1], null );
	}

	/**
	 * Saves the widget's code.
	 *
	 * @param string $native_id "<post>:<node>".
	 * @param string $code      Code.
	 */
	public function write_code( string $native_id, string $code ): bool {
		$where = $this->where( $native_id );
		return null !== $where && ElementorElementSetting::write( $where[0], $where[1], null, $code );
	}

	/**
	 * Post id and node id of a unit id, or null.
	 *
	 * @param string $native_id Id.
	 * @return array{0:int,1:string}|null
	 */
	private function where( string $native_id ): ?array {
		$parts = explode( ':', $native_id, 2 );
		if ( 2 !== count( $parts ) || ! ctype_digit( $parts[0] ) || '' === $parts[1] || ! $this->elementor->is_document( (int) $parts[0] ) ) {
			return null;
		}
		return array( (int) $parts[0], $parts[1] );
	}

	/**
	 * Not supported.
	 *
	 * @param string $native_id Id.
	 * @param bool   $on        State.
	 * @throws \LogicException Always.
	 */
	public function set_enabled( string $native_id, bool $on ): bool {
		throw new \LogicException( 'Widgets cannot be toggled.' );
	}
}
