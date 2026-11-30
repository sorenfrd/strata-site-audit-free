<?php
/**
 * What of a finding's evidence the current user may be sent.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

use Strata\Adapters\Code\CodeAccess;

/**
 * A scan copies values out of the code into the evidence of a finding: what a hook callback returns, the value of
 * a CSS declaration, a library version, the words of a parser error, a name the author of the code chose. A user
 * who may not read a unit (CodeAccess::refusal()) is not sent the values copied from it. This class blanks them
 * on the way out, rule by rule. Where the unit is (the path of its file on the server, the link to its editor,
 * the fingerprint of its code) is not sent either, whatever the rule.
 *
 * What stays: every name and id that is in the finding's title or key (the hook, the selector and property, the
 * function, class, constant or shortcode, the handle, the library, the tracking id), because the title and the key
 * cannot change; names from Strata's own lists (a PHP or WordPress function or constant it knows to be removed or
 * deprecated, the kind of a risky pattern); Strata's own words for a side (adds, removes, loads, guarded,
 * unguarded); line numbers, counts and sizes; and everything of a unit the user may read.
 *
 * Nothing is stored: the finding in the database, its key and its fingerprint are as the scan wrote them. No key
 * is dropped either, a held back value is an empty string, so readers need no new shape.
 */
final class EvidenceAccess {
	/** What comes before the returned literal in the detail of a hook conflict side (ConflictsScanner::competing_hooks()). */
	const RETURNS_MARK = ', returns ';

	/**
	 * Rules about one unit (evidence.unit_id) whose `message` quotes the parser, which quotes the code. A
	 * scan-error that names a unit is one of them: its message is what a parser or a library threw while that
	 * unit was read. One that names no unit and is not known to hold Strata's own words (see thrown()) may
	 * quote any unit, so that message is held back from a user who is kept out of any code source of the site
	 * (CodeAccess::restricted()), in visible() itself. A note Strata worded itself is shown to everyone.
	 */
	const MESSAGE_RULES = array( 'invalid-css', 'php-syntax-error', 'scan-error' );

	/**
	 * Where a unit is: the server path of its file, the link to its editor and the fingerprint of its code. The
	 * code units routes do not send them for a unit the user may not read, and neither does a finding.
	 */
	const PLACE_KEYS = array( 'file', 'edit_url', 'code_hash' );

	/**
	 * The stages of a scan-error whose message the scan runner words itself (a module that is gone, a check
	 * that did not run, an area held back by the one it reads, a scan that could not make progress). Every
	 * other stage is the step ScanRunner::report_error() was in when a scanner threw, and its message is what
	 * was thrown. A unit test keeps this list equal to the stages ScanRunner writes with a literal.
	 */
	const OWN_WORD_STAGES = array( 'batch', 'module', 'requires', 'skipped' );

	/** The lists of a finding's evidence whose entries each name a unit of their own. */
	const ENTRY_LISTS = array( 'sides', 'copies', 'rules', 'losers' );

	/**
	 * Rules about one unit whose `items` name what newer PHP versions reject.
	 */
	const ITEM_RULES = array( 'php-removed', 'php-deprecated' );

	/**
	 * The item checks whose `name` is one the author of the code chose (a property, a parameter, a variable). The
	 * name of every other check is PHP's own: a function, a constant or a cast from PhpCompat's lists.
	 */
	const OWN_NAME_CHECKS = array( 'dynamic-property', 'optional-before-required', 'implicit-nullable', 'dollar-brace-string' );

	/**
	 * CodeAccess::refusal() by kind of unit, for one call of visible().
	 *
	 * @var array<string,string|null>
	 */
	private static $asked = array();

	/**
	 * The evidence of a finding as the current user may be sent it.
	 *
	 * @param string              $rule     The finding's rule.
	 * @param array<string,mixed> $evidence The finding's evidence.
	 * @return array<string,mixed>
	 */
	public static function visible( string $rule, array $evidence ): array {
		self::$asked = array();
		$evidence    = self::places( $evidence );
		switch ( $rule ) {
			case 'same-hook-competing':
				// The priority is kept: it decides who wins and is no value of the code's own.
				return self::sides(
					$evidence,
					static function ( string $detail ): string {
						$at = strpos( $detail, self::RETURNS_MARK );
						return false === $at ? $detail : substr( $detail, 0, $at );
					}
				);
			case 'css-cross-source-fight':
				return self::fight( $evidence );
			case 'duplicate-library':
				return self::library( $evidence );
			case 'overridden-declaration':
				return self::overridden( $evidence );
			case 'duplicate-rule':
				// The selector is in the title. The copies hold no value, only where they are.
				return self::media( $evidence, array_column( array_filter( (array) ( $evidence['copies'] ?? array() ), 'is_array' ), 'unit_id' ) );
			// duplicate-tracking: the tracking id is in the title and the key, so it stays. Its sides have no detail.
			// duplicate-definition, hook-removed-elsewhere, enqueue fights: the name is in the title and the key, and
			// the detail of a side is one of Strata's own words.
		}
		$unit = (string) ( $evidence['unit_id'] ?? '' );
		if ( 'scan-error' === $rule && '' === $unit && '' !== (string) ( $evidence['message'] ?? '' ) && self::thrown( $evidence ) && CodeAccess::restricted() ) {
			// It names no unit and its message is what a scanner or a library threw, which may quote the code of
			// any unit: it goes only to a user who may read them all.
			$evidence['message'] = '';
			return $evidence;
		}
		$why = self::refused( $unit );
		if ( null === $why ) {
			return $evidence;
		}
		if ( in_array( $rule, self::MESSAGE_RULES, true ) && isset( $evidence['message'] ) ) {
			$evidence['message'] = '';
		}
		if ( in_array( $rule, self::ITEM_RULES, true ) && is_array( $evidence['items'] ?? null ) ) {
			foreach ( $evidence['items'] as $i => $item ) {
				if ( is_array( $item ) && in_array( $item['check'] ?? '', self::OWN_NAME_CHECKS, true ) ) {
					$evidence['items'][ $i ]['name'] = '';
				}
			}
		}
		return $evidence;
	}

	/**
	 * Whether the message of a scan-error is a sentence Strata worded, safe to pass on to anyone who gets the
	 * site's alerts. False when it is, or may be, the text of something thrown (see thrown()).
	 *
	 * @param array<string,mixed> $evidence Evidence of a scan-error.
	 */
	public static function own_words( array $evidence ): bool {
		return ! self::thrown( $evidence );
	}

	/**
	 * Whether the message of a scan-error is, or may be, the text of something thrown, not a sentence Strata
	 * worded. It is, unless the note has one of the shapes known to hold Strata's own words:
	 * - a `stage` of OWN_WORD_STAGES: the scan runner worded it (a module that is gone, a check that did not
	 *   run, an area held back, a scan that stopped);
	 * - no stage, no `payload`, and a `post_id`: a document whose builder data or code could not be read. Its
	 *   message is one of the adapter's own sentences ("Elementor data is not valid JSON: ...");
	 * - no stage, no `payload`, and a `url`: a sitemap that could not be read. Its message is an HTTP error
	 *   text, "HTTP 503" or "Not a sitemap".
	 * Every other shape is held back: the runner's report_error() (the step it was in as `stage`) and
	 * fail_item() (the item as `payload`), the code inventory's note about a source that could not be listed
	 * (whatever the source threw, which can be an error of PHP with a server path in it), and any shape a
	 * later writer adds without listing it here.
	 *
	 * @param array<string,mixed> $evidence Evidence of a scan-error.
	 */
	private static function thrown( array $evidence ): bool {
		if ( array_key_exists( 'payload', $evidence ) ) {
			return true;
		}
		if ( array_key_exists( 'stage', $evidence ) ) {
			return ! is_string( $evidence['stage'] ) || ! in_array( $evidence['stage'], self::OWN_WORD_STAGES, true );
		}
		return ! array_key_exists( 'post_id', $evidence ) && ! array_key_exists( 'url', $evidence );
	}

	/**
	 * The evidence without where a unit is (PLACE_KEYS), for every unit of it the user may not read: the unit the
	 * finding is about, and each entry of a list of sides, copies, rules or losers, and the winner, that names
	 * one. The same for every rule. An entry keeps the fingerprint of its code: the fix that deletes a block
	 * asks the server with it, and the server checks who asks.
	 *
	 * @param array<string,mixed> $evidence Evidence.
	 * @return array<string,mixed>
	 */
	private static function places( array $evidence ): array {
		if ( null !== self::refused( (string) ( $evidence['unit_id'] ?? '' ) ) ) {
			$evidence = self::without( $evidence, self::PLACE_KEYS );
		}
		$own = array( 'file', 'edit_url' );
		foreach ( self::ENTRY_LISTS as $list ) {
			foreach ( is_array( $evidence[ $list ] ?? null ) ? $evidence[ $list ] : array() as $i => $entry ) {
				if ( is_array( $entry ) && null !== self::refused( (string) ( $entry['unit_id'] ?? '' ) ) ) {
					$evidence[ $list ][ $i ] = self::without( $entry, $own );
				}
			}
		}
		if ( is_array( $evidence['winner'] ?? null ) && null !== self::refused( (string) ( $evidence['winner']['unit_id'] ?? '' ) ) ) {
			$evidence['winner'] = self::without( $evidence['winner'], $own );
		}
		return $evidence;
	}

	/**
	 * An array with the given keys emptied, where it has them: a key is never dropped, so readers need no new
	 * shape.
	 *
	 * @param array<int|string,mixed> $entry Evidence, or an entry of it.
	 * @param string[]                $keys  Keys.
	 * @return array<int|string,mixed>
	 */
	private static function without( array $entry, array $keys ): array {
		foreach ( $keys as $key ) {
			if ( isset( $entry[ $key ] ) ) {
				$entry[ $key ] = '';
			}
		}
		return $entry;
	}

	/**
	 * Why the current user may not read a unit, or null. Asked once for each kind of unit, as the code units list
	 * does.
	 *
	 * @param string $unit Unit id.
	 */
	private static function refused( string $unit ): ?string {
		$kind = CodeAccess::kind( $unit );
		if ( '' === $kind ) {
			return null;
		}
		if ( ! array_key_exists( $kind, self::$asked ) ) {
			self::$asked[ $kind ] = CodeAccess::refusal( $unit );
		}
		return self::$asked[ $kind ];
	}

	/**
	 * The evidence with the detail of every side the user may not read passed through $hold.
	 *
	 * @param array<string,mixed>     $evidence Evidence.
	 * @param callable(string):string $hold     What is left of the detail.
	 * @return array<string,mixed>
	 */
	private static function sides( array $evidence, callable $hold ): array {
		if ( ! is_array( $evidence['sides'] ?? null ) ) {
			return $evidence;
		}
		foreach ( $evidence['sides'] as $i => $side ) {
			if ( is_array( $side ) && is_string( $side['detail'] ?? null ) && '' !== $side['detail'] && null !== self::refused( (string) ( $side['unit_id'] ?? '' ) ) ) {
				$evidence['sides'][ $i ]['detail'] = $hold( $side['detail'] );
			}
		}
		return $evidence;
	}

	/**
	 * The evidence without its media query when the user may read none of the units it is about. One readable
	 * unit has the same query in it, so then it stays.
	 *
	 * @param array<string,mixed> $evidence Evidence.
	 * @param array<int,mixed>    $units    Unit ids of every side.
	 * @return array<string,mixed>
	 */
	private static function media( array $evidence, array $units ): array {
		if ( '' === (string) ( $evidence['media'] ?? '' ) || array() === $units ) {
			return $evidence;
		}
		foreach ( $units as $unit ) {
			if ( null === self::refused( (string) $unit ) ) {
				return $evidence;
			}
		}
		$evidence['media'] = '';
		return $evidence;
	}

	/**
	 * A CSS fight: the detail of a side is the value of its declaration, and the explanation quotes the value
	 * of the side that wins.
	 *
	 * @param array<string,mixed> $evidence Evidence.
	 * @return array<string,mixed>
	 */
	private static function fight( array $evidence ): array {
		$winner = (string) ( $evidence['winner'] ?? '' );
		$sides  = array_filter( (array) ( $evidence['sides'] ?? array() ), 'is_array' );
		if ( '' !== $winner && null !== self::refused( $winner ) ) {
			$label = $winner;
			foreach ( $sides as $side ) {
				if ( ( $side['unit_id'] ?? '' ) === $winner ) {
					$label = (string) ( $side['label'] ?? $winner );
				}
			}
			/* translators: %s: source. */
			$evidence['explanation'] = sprintf( __( '%s loads last, so its value is what visitors see.', 'strata-site-audit' ), $label );
		}
		$evidence = self::sides(
			$evidence,
			static function (): string {
				return '';
			}
		);
		return self::media( $evidence, array_column( $sides, 'unit_id' ) );
	}

	/**
	 * A library loaded twice: the detail of a side is the version its code names, `versions` lists them, and the
	 * explanation may quote that list. A unit that loads two versions has two sides, each judged by its unit, so
	 * both are held back together; `versions` keeps only what the readable sides name.
	 *
	 * @param array<string,mixed> $evidence Evidence.
	 * @return array<string,mixed>
	 */
	private static function library( array $evidence ): array {
		$stored   = array_values( array_diff( array_map( 'strval', (array) ( $evidence['versions'] ?? array() ) ), array( '' ) ) );
		$evidence = self::sides(
			$evidence,
			static function (): string {
				return '';
			}
		);
		$held     = false;
		$left     = array();
		foreach ( array_filter( (array) ( $evidence['sides'] ?? array() ), 'is_array' ) as $side ) {
			if ( null !== self::refused( (string) ( $side['unit_id'] ?? '' ) ) ) {
				$held = true;
			} elseif ( '' !== (string) ( $side['detail'] ?? '' ) ) {
				$left[] = (string) $side['detail'];
			}
		}
		if ( ! $held ) {
			return $evidence;
		}
		if ( isset( $evidence['versions'] ) ) {
			$evidence['versions'] = array_values( array_unique( $left ) );
		}
		// The explanation that lists the versions is the one that holds the stored list, whatever the language.
		if ( count( $stored ) > 1 && false !== strpos( (string) ( $evidence['explanation'] ?? '' ), implode( ', ', $stored ) ) ) {
			$evidence['explanation'] = __( 'Different versions can break each other.', 'strata-site-audit' );
		}
		return $evidence;
	}

	/**
	 * A declaration an !important rule overrides: the winner and each loser carry their value. A held back entry
	 * says why in `restriction`, so the screen can show its one line where the value would be.
	 *
	 * @param array<string,mixed> $evidence Evidence.
	 * @return array<string,mixed>
	 */
	private static function overridden( array $evidence ): array {
		$units = array();
		if ( is_array( $evidence['winner'] ?? null ) ) {
			$units[]            = (string) ( $evidence['winner']['unit_id'] ?? '' );
			$evidence['winner'] = self::declaration( $evidence['winner'] );
		}
		foreach ( (array) ( $evidence['losers'] ?? array() ) as $i => $loser ) {
			if ( is_array( $loser ) ) {
				$units[]                  = (string) ( $loser['unit_id'] ?? '' );
				$evidence['losers'][ $i ] = self::declaration( $loser );
			}
		}
		return self::media( $evidence, $units );
	}

	/**
	 * One declaration of an override, without its value when the user may not read its unit.
	 *
	 * @param array<string,mixed> $entry Winner or loser.
	 * @return array<string,mixed>
	 */
	private static function declaration( array $entry ): array {
		$why = self::refused( (string) ( $entry['unit_id'] ?? '' ) );
		if ( null === $why ) {
			return $entry;
		}
		$entry['value']       = '';
		$entry['restriction'] = $why;
		return $entry;
	}
}
