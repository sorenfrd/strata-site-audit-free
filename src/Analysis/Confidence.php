<?php
/**
 * How sure Strata is of a finding.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

use Strata\Domain\Finding;
use Strata\Domain\Severity;

/**
 * The confidence label of a finding, kept in its evidence as `confidence`:
 *
 * - `confirmed`: Strata saw the problem on the live site (the crawl got the error, a live page showed it).
 * - `stored`: found in stored data only (database content, settings, code text), not seen on a rendered page.
 * - `unverified`: Strata could not check it (busy server, access denied, a page that did not load).
 *
 * RULES is the one place each rule's level is decided. A scanner that knows better for one finding (a live
 * check confirmed it, or could not run) writes `confidence` in the evidence and that wins. Findings stored
 * before the label existed have no key and read their rule's level (FindingRepository filters them the same
 * way), and FindingRepository::add() stamps the level on every new finding that has none.
 */
final class Confidence {
	const CONFIRMED  = 'confirmed';
	const STORED     = 'stored';
	const UNVERIFIED = 'unverified';

	const LEVELS = array( self::CONFIRMED, self::STORED, self::UNVERIFIED );

	/**
	 * Default level per rule. Unknown rules are `stored`: a label is never `confirmed` by accident.
	 */
	const RULES = array(
		// Links: every status comes from a live request.
		'broken-internal-link'            => self::CONFIRMED,
		'broken-asset'                    => self::CONFIRMED,
		'redirect-loop'                   => self::CONFIRMED,
		'redirect-chain'                  => self::CONFIRMED,
		'redirect-to-404'                 => self::CONFIRMED,
		'redirect-shadowed'               => self::CONFIRMED, // The rule-after-rule case is `stored` (LinkFindings).
		'http-link-on-https'              => self::CONFIRMED, // `stored` when only builder data holds it (LinkFindings).
		'broken-external-link'            => self::CONFIRMED,
		'duplicate-redirect'              => self::STORED,
		'link-unchecked'                  => self::UNVERIFIED,
		'crawl-limit-reached'             => self::CONFIRMED, // What the crawl itself did.
		'links-unreadable'                => self::UNVERIFIED,
		// Page checks: read from the HTML the crawl loaded (PagesScanner).
		'page-noindex'                    => self::CONFIRMED,
		'canonical-other-host'            => self::CONFIRMED,
		'title-missing'                   => self::CONFIRMED,
		'title-duplicate'                 => self::CONFIRMED,
		'html-lang-missing'               => self::CONFIRMED,
		'link-no-text'                    => self::CONFIRMED,
		'button-no-text'                  => self::CONFIRMED,
		'field-no-label'                  => self::CONFIRMED,
		// Read from the Reading setting, not from a page.
		'search-engines-discouraged'      => self::STORED,
		// Builder data. The three that claim a visible break get a live check (BuilderInventoryScanner).
		'widget-from-inactive-plugin'     => self::STORED,
		'orphan-template-reference'       => self::STORED,
		'missing-block-type'              => self::STORED,
		'unused-template'                 => self::STORED,
		'unused-global-color'             => self::STORED,
		'unused-global-font'              => self::STORED,
		'theme-builder-condition-overlap' => self::STORED,
		'draft-only-usage'                => self::STORED,
		'unused-reusable-block'           => self::STORED,
		'unused-addon-plugin'             => self::STORED,
		'plugin-no-use-found'             => self::STORED, // No use found in stored content and settings.
		// Shortcodes: `confirmed` when a live page showed the raw tag, else not checked (ShortcodesScanner).
		'leftover-shortcode'              => self::UNVERIFIED,
		// Code text.
		'php-syntax-error'                => self::STORED,
		'php-removed'                     => self::STORED,
		'php-deprecated'                  => self::STORED,
		// The version number PHP reported while the scan ran. Strata cannot see fixes a Linux distribution backported.
		'php-security'                    => self::UNVERIFIED,
		'risky-code'                      => self::STORED,
		'deprecated-function'             => self::STORED,
		'disabled-snippet'                => self::STORED,
		'theme-file-modified-parent'      => self::STORED,
		// CSS text.
		'invalid-css'                     => self::STORED,
		'important-heavy'                 => self::STORED,
		'duplicate-rule'                  => self::STORED,
		'overridden-declaration'          => self::STORED,
		// Matched against a sample of pages only, so "unused" is never seen for the whole site.
		'dead-selector'                   => self::UNVERIFIED,
		// Conflicts: read from code, hooks and enqueues as stored.
		'same-hook-competing'             => self::STORED,
		'hook-removed-elsewhere'          => self::STORED,
		'duplicate-definition'            => self::STORED,
		'duplicate-tracking'              => self::STORED,
		'duplicate-library'               => self::STORED,
		'redundant-snippet'               => self::STORED,
		'css-cross-source-fight'          => self::STORED,
		'enqueue-dequeue-fight'           => self::STORED,
		// Media library and its records.
		'unused-media'                    => self::STORED,
		'oversized-image'                 => self::STORED,
		'missing-alt'                     => self::STORED,
		'duplicate-media'                 => self::STORED,
		'unread-media-css'                => self::STORED,
		// Strata could not read the item.
		'scan-error'                      => self::UNVERIFIED,
	);

	/**
	 * Old findings whose evidence already says whether a live check saw them: rule => [evidence key, value
	 * meaning confirmed]. Any other value keeps the rule default.
	 */
	const LEGACY = array(
		'leftover-shortcode' => array( 'checked', true ),
	);

	/**
	 * The finding's level: the scanner's own when valid, else the legacy evidence, else its rule's default.
	 *
	 * @param Finding $f Finding.
	 */
	public static function of( Finding $f ): string {
		return self::from( $f->rule, $f->evidence );
	}

	/**
	 * The level for a rule and its evidence.
	 *
	 * @param string              $rule     Rule id.
	 * @param array<string,mixed> $evidence Evidence.
	 */
	public static function from( string $rule, array $evidence ): string {
		$own = $evidence['confidence'] ?? null;
		if ( is_string( $own ) && in_array( $own, self::LEVELS, true ) ) {
			return $own;
		}
		if ( isset( self::LEGACY[ $rule ] ) ) {
			list( $key, $value ) = self::LEGACY[ $rule ];
			if ( array_key_exists( $key, $evidence ) && $value === $evidence[ $key ] ) {
				return self::CONFIRMED;
			}
		}
		return self::RULES[ $rule ] ?? self::STORED;
	}

	/**
	 * Writes the level into the evidence when the scanner left it out.
	 *
	 * @param Finding $f Finding, changed.
	 */
	public static function stamp( Finding $f ): void {
		$f->evidence['confidence'] = self::of( $f );
	}

	/**
	 * Whether a value is a known level.
	 *
	 * @param string $level Value.
	 */
	public static function is_valid( string $level ): bool {
		return in_array( $level, self::LEVELS, true );
	}

	/**
	 * Rules whose default is a level.
	 *
	 * @param string $level Level.
	 * @return string[]
	 */
	public static function rules_at( string $level ): array {
		return array_keys(
			array_filter(
				self::RULES,
				static function ( $l ) use ( $level ) {
					return $l === $level;
				}
			)
		);
	}

	/**
	 * One severity step down, for a problem Strata could not see on the live site.
	 *
	 * @param string $severity Severity.
	 */
	public static function lower( string $severity ): string {
		$order = array( Severity::CRITICAL, Severity::WARNING, Severity::NOTICE, Severity::INFO );
		$i     = array_search( $severity, $order, true );
		return false === $i ? $severity : $order[ min( $i + 1, 3 ) ];
	}

	/**
	 * Short label.
	 *
	 * @param string $level Level.
	 */
	public static function label( string $level ): string {
		switch ( $level ) {
			case self::CONFIRMED:
				return __( 'Confirmed', 'strata-site-audit' );
			case self::UNVERIFIED:
				return __( 'Not checked', 'strata-site-audit' );
			default:
				return __( 'Stored data', 'strata-site-audit' );
		}
	}

	/**
	 * One sentence that says what the level means.
	 *
	 * @param string $level Level.
	 */
	public static function sentence( string $level ): string {
		switch ( $level ) {
			case self::CONFIRMED:
				return __( 'Seen on the live site.', 'strata-site-audit' );
			case self::UNVERIFIED:
				return __( 'Could not be checked.', 'strata-site-audit' );
			default:
				return __( 'Found in stored data; not checked on the live page.', 'strata-site-audit' );
		}
	}
}
