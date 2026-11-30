<?php
/**
 * Remove an unused Elementor global.
 *
 * @package Strata
 */

namespace Strata\Fixes\Fixers;

defined( 'ABSPATH' ) || exit;

use Strata\Adapters\Builder\ElementorAdapter;
use Strata\Contracts\Fixer;
use Strata\Domain\Finding;
use Strata\Domain\FixResult;
use Strata\Repository\AssetRepository;
use Strata\Repository\ScanRepository;
use Strata\Scanners\BuilderInventoryScanner;

/**
 * Removes one custom global color or font from the active Elementor kit.
 */
class RemoveGlobalFixer implements Fixer {
	const GROUPS = array( 'custom_colors', 'custom_typography' );

	/** @var ElementorAdapter */
	private $elementor;
	/** @var ScanRepository|null */
	private $scans;
	/** @var AssetRepository|null */
	private $assets;

	/**
	 * @param ElementorAdapter     $elementor Elementor reader.
	 * @param ScanRepository|null  $scans     Scans, for the current view.
	 * @param AssetRepository|null $assets    Assets, for the documents the builder scan could not read.
	 */
	public function __construct( ElementorAdapter $elementor, ?ScanRepository $scans = null, ?AssetRepository $assets = null ) {
		$this->elementor = $elementor;
		$this->scans     = $scans;
		$this->assets    = $assets;
	}

	/** Type. */
	public function type(): string {
		return 'remove-global';
	}

	/**
	 * Explains why a fix is refused for reasons other than "already resolved".
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function refusal( Finding $f, array $args ): ?string {
		$id = (string) ( $f->evidence['global_id'] ?? '' );
		$s  = $this->elementor->kit_settings();
		foreach ( array( 'system_colors', 'system_typography' ) as $group ) {
			foreach ( (array) ( $s[ $group ] ?? array() ) as $entry ) {
				if ( is_array( $entry ) && ( $entry['_id'] ?? '' ) === $id ) {
					return __( 'System globals cannot be removed. Elementor needs them.', 'strata-site-audit' );
				}
			}
		}
		if ( null !== $this->scans && null !== $this->assets && BuilderInventoryScanner::unread_in_view( $this->scans, $this->assets ) > 0 ) {
			return __( 'A page could not be read in the last scan, so Strata cannot tell whether this is used. Run a new scan, then try once more.', 'strata-site-audit' );
		}
		// Only for the finding that says the global is unused: the Assets screen lists the places of a global
		// that is used and asks before it removes one on purpose.
		if ( in_array( $f->rule, array( 'unused-global-color', 'unused-global-font' ), true ) && self::picked_now( $f ) ) {
			return __( 'A page uses this global now, so it was left in place. Run a new scan to update the list.', 'strata-site-audit' );
		}
		$variable = self::css_variable( $f );
		if ( '' !== $variable && self::variable_in_use( $variable ) ) {
			return sprintf(
				/* translators: %s: CSS variable, such as var(--e-global-color-abc123). */
				__( 'Custom CSS or HTML on this site uses this global through var(%s), so removing it would break that CSS. Strata left it in place.', 'strata-site-audit' ),
				'-' === substr( $variable, -1 ) ? $variable . 'font-family' : $variable
			);
		}
		return null;
	}

	/**
	 * Whether a widget, a page or the kit has this global picked now: Elementor stores the pick as
	 * `globals/colors?id=<id>` (or `globals/typography?id=<id>`) under `__globals__`, with the slash escaped in
	 * the stored JSON. Asked of the site as it is: the finding is from the last scan, and a global can be picked
	 * after it.
	 *
	 * @param Finding $f Finding.
	 */
	private static function picked_now( Finding $f ): bool {
		global $wpdb;
		$id = (string) ( $f->evidence['global_id'] ?? '' );
		if ( '' === $id ) {
			return false;
		}
		$font  = false !== strpos( (string) ( $f->evidence['key'] ?? '' ), ':font:' ) || 'unused-global-font' === $f->rule;
		$tail  = ( $font ? 'typography' : 'colors' ) . '?id=' . $id;
		$found = '/globals\\\\?\/' . preg_quote( $tail, '/' ) . '(?![A-Za-z0-9_-])/';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a live check before a removal; must not be cached.
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT m.meta_value FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
				WHERE m.meta_key IN ('_elementor_data','_elementor_page_settings') AND p.post_type <> 'revision' AND p.post_status NOT IN ('auto-draft','trash','inherit') AND m.meta_value LIKE %s LIMIT 20",
				'%' . $wpdb->esc_like( $tail ) . '%'
			)
		);
		foreach ( (array) $rows as $value ) {
			if ( 1 === preg_match( $found, (string) $value ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The CSS variable Elementor prints for the global, or '' when the finding names no global.
	 *
	 * @param Finding $f Finding.
	 */
	private static function css_variable( Finding $f ): string {
		$id = (string) ( $f->evidence['global_id'] ?? '' );
		if ( '' === $id ) {
			return '';
		}
		$font = false !== strpos( (string) ( $f->evidence['key'] ?? '' ), ':font:' ) || 'unused-global-font' === $f->rule;
		return $font ? '--e-global-typography-' . $id . '-' : '--e-global-color-' . $id;
	}

	/**
	 * Whether any Elementor data, page or kit settings, Additional CSS, theme file or running snippet uses the
	 * variable.
	 *
	 * @param string $variable Variable name, or its prefix for fonts.
	 */
	private static function variable_in_use( string $variable ): bool {
		global $wpdb;
		$like = '%' . $wpdb->esc_like( $variable ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a live check before a removal; must not be cached.
		$hit = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT m.meta_id FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
				WHERE m.meta_key IN ('_elementor_data','_elementor_page_settings') AND p.post_type <> 'revision' AND p.post_status NOT IN ('auto-draft','trash','inherit') AND m.meta_value LIKE %s LIMIT 1",
				$like
			)
		);
		if ( null !== $hit ) {
			return true;
		}
		// A color's variable ends where its id ends; a font's is a prefix of several (font-family, font-size, ...).
		$suffix = substr( $variable, -1 ) === '-' ? '' : '(?![A-Za-z0-9_-])';
		$found  = '/' . preg_quote( $variable, '/' ) . $suffix . '/';
		if ( 1 === preg_match( $found, (string) wp_get_custom_css() ) ) {
			return true;
		}
		// Every other place code is kept that prints on the site: the stylesheets and files of the theme and
		// its child, and the snippets that run. A source that cannot be read is passed over, as in a scan.
		try {
			$sources = \Strata\Core\Plugin::container()->get( 'code_adapters' );
		} catch ( \Throwable $e ) {
			return false;
		}
		foreach ( (array) $sources as $source ) {
			try {
				foreach ( $source->list_units() as $unit ) {
					if ( $unit->enabled && false !== strpos( (string) $unit->code, $variable ) && 1 === preg_match( $found, (string) $unit->code ) ) {
						return true;
					}
				}
			} catch ( \Throwable $e ) {
				continue;
			}
		}
		return false;
	}

	/**
	 * Only while the global still exists.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function can_apply( Finding $f, array $args ): bool {
		$id = (string) ( $f->evidence['global_id'] ?? '' );
		$s  = $this->elementor->kit_settings();
		foreach ( self::GROUPS as $group ) {
			foreach ( (array) ( $s[ $group ] ?? array() ) as $entry ) {
				if ( is_array( $entry ) && ( $entry['_id'] ?? '' ) === $id ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Full kit settings before the change.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 * @return array<string,mixed>
	 */
	public function snapshot( Finding $f, array $args ): array {
		return array(
			'kit_id'        => (int) $this->elementor->kit_id(),
			'page_settings' => $this->elementor->kit_settings(),
		);
	}

	/**
	 * Removes the entry.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function apply( Finding $f, array $args ): FixResult {
		$kit     = (int) $this->elementor->kit_id();
		$id      = (string) ( $f->evidence['global_id'] ?? '' );
		$s       = $this->elementor->kit_settings();
		$removed = array();
		foreach ( self::GROUPS as $group ) {
			if ( ! isset( $s[ $group ] ) || ! is_array( $s[ $group ] ) ) {
				continue;
			}
			$kept = array();
			foreach ( array_values( $s[ $group ] ) as $index => $entry ) {
				if ( is_array( $entry ) && ( $entry['_id'] ?? '' ) === $id ) {
					$removed[ $group ][] = array(
						'index' => $index,
						'entry' => $entry,
					);
					continue;
				}
				$kept[] = $entry;
			}
			$s[ $group ] = $kept;
		}
		update_post_meta( $kit, '_elementor_page_settings', wp_slash( $s ) );
		self::clear_elementor_cache();
		return new FixResult( true, __( 'Global removed from the kit.', 'strata-site-audit' ), array( 'removed' => $removed ) );
	}

	/**
	 * Restores the kit settings.
	 *
	 * @param array<string,mixed> $snapshot Snapshot.
	 */
	public function undo( array $snapshot ): FixResult {
		$kit     = (int) $snapshot['kit_id'];
		$removed = (array) ( $snapshot['removed'] ?? array() );
		$current = get_post_meta( $kit, '_elementor_page_settings', true );
		$current = is_array( $current ) ? $current : array();
		if ( array() === $removed ) {
			// An action logged before entries were recorded individually: the whole snapshot is all we have.
			update_post_meta( $kit, '_elementor_page_settings', wp_slash( (array) $snapshot['page_settings'] ) );
			self::clear_elementor_cache();
			return new FixResult( true, __( 'Global restored.', 'strata-site-audit' ) );
		}
		// Put each removed entry back at its old position in whatever the kit holds now,
		// so colors and CSS added since the fix are kept.
		foreach ( $removed as $group => $entries ) {
			$list = isset( $current[ $group ] ) && is_array( $current[ $group ] ) ? array_values( $current[ $group ] ) : array();
			$ids  = array_map(
				static function ( $e ) {
					return is_array( $e ) ? (string) ( $e['_id'] ?? '' ) : '';
				},
				$list
			);
			foreach ( (array) $entries as $item ) {
				$id = (string) ( $item['entry']['_id'] ?? '' );
				if ( '' !== $id && in_array( $id, $ids, true ) ) {
					continue;
				}
				array_splice( $list, min( (int) $item['index'], count( $list ) ), 0, array( $item['entry'] ) );
				$ids[] = $id;
			}
			$current[ $group ] = $list;
		}
		update_post_meta( $kit, '_elementor_page_settings', wp_slash( $current ) );
		self::clear_elementor_cache();
		return new FixResult( true, __( 'Global restored.', 'strata-site-audit' ) );
	}

	/**
	 * Regenerates Elementor CSS when Elementor is loaded.
	 */
	public static function clear_elementor_cache(): void {
		if ( class_exists( '\\Elementor\\Plugin' ) && isset( \Elementor\Plugin::$instance->files_manager ) ) {
			\Elementor\Plugin::$instance->files_manager->clear_cache();
		}
	}
}
