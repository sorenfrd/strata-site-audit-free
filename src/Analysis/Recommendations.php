<?php
/**
 * Tells the user exactly what to change for a finding.
 *
 * @package Strata
 */

namespace Strata\Analysis;

defined( 'ABSPATH' ) || exit;

use Strata\Admin\EditorJump;
use Strata\Core\Features;
use Strata\Core\Plugin;
use Strata\Domain\Finding;
use Strata\Scanners\BuilderInventoryScanner;
use Strata\Scanners\LinksScanner;
use Strata\Scanners\MediaScanner;

/**
 * Builds the recommendation sent with every finding: one summary line, the steps, and for conflicts
 * which copy to keep and how to remove the others. for() reads the finding, and asks whether its own fix can be
 * offered now (ask_offerable()). payload() first asks the fix service which fix can be offered now.
 */
final class Recommendations {
	/**
	 * Keep order: see SourceRank, the one ranked list the conflicts scanner shares.
	 */
	const SOURCE_ORDER = SourceRank::ORDER;

	/**
	 * Sources whose units the disable-snippet fixer can switch off (their adapters mark them toggleable).
	 */
	const TOGGLEABLE_SOURCES = array( 'astra-hooks', 'code-snippets', 'wpcode', 'simple-css-js', 'elementor-custom-code' );

	/**
	 * Rules whose evidence carries the error of a link check (`error`), shown through link_error_label().
	 */
	const LINK_ERROR_RULES = array( 'broken-internal-link', 'broken-asset', 'link-unchecked', 'redirect-to-404', 'broken-external-link' );

	/**
	 * Says whether a fix can be offered for a finding now: fn( Finding $f, string $fixer ): bool. The container
	 * sets it (Plugin::services()), so this class names no fixer. Null asks nothing.
	 *
	 * @var callable|null
	 */
	private static $offerable = null;

	/**
	 * The finding payload() is building, whose fix the fix service has just said it offers: its step does not ask again.
	 *
	 * @var Finding|null
	 */
	private static $offered = null;

	/**
	 * Whether EvidenceAccess held back the message of the finding payload() is building.
	 *
	 * @var bool
	 */
	private static $message_held = false;

	/**
	 * Sets what fix_step() asks before it offers a finding's own fix, and hands back what was set before, so a
	 * test that replaces it can put it back.
	 *
	 * @param callable|null $ask fn( Finding $f, string $fixer ): bool, or null to ask nothing.
	 * @return callable|null What this one replaced.
	 */
	public static function ask_offerable( ?callable $ask ): ?callable {
		$replaced        = self::$offerable;
		self::$offerable = $ask;
		return $replaced;
	}

	/**
	 * Recommendation for a finding.
	 *
	 * @param Finding $f Finding.
	 * @return array{summary:string,steps:array<int,array<string,mixed>>,keep:?array{source:string,label:string},remove:array<int,array{source:string,label:string,how:string}>}
	 */
	public static function for( Finding $f ): array {
		$r = null;
		if ( 'conflicts' === $f->scanner ) {
			$r = self::conflict( $f );
		}
		if ( null === $r ) {
			$r = self::generic( $f );
		}
		if ( ! isset( $r['keep'] ) ) {
			$r['keep'] = null;
		}
		if ( ! isset( $r['remove'] ) ) {
			$r['remove'] = array();
		}
		return $r;
	}

	/**
	 * payload() for every finding of a list, in the order given, after one read for what the rows need (prime()).
	 *
	 * @param Finding[] $findings Findings.
	 * @return array<int,array<string,mixed>>
	 */
	public static function payloads( array $findings ): array {
		self::prime( $findings );
		return array_map( array( self::class, 'payload' ), array_values( $findings ) );
	}

	/**
	 * Loads what payload() reads from WordPress for a list of findings, in one query for the whole list: the
	 * attachment meta of its Missing alt rows (the step asks whether the image is half done). Every caller that
	 * builds more than one payload calls this first, or uses payloads(). A list with no such row asks nothing.
	 *
	 * @param Finding[] $findings Findings about to be sent.
	 */
	public static function prime( array $findings ): void {
		// What the user may read is asked again for each list, and once for the whole list.
		\Strata\Adapters\Code\CodeAccess::forget();
		$ids = array();
		foreach ( $findings as $f ) {
			if ( $f instanceof Finding && 'missing-alt' === $f->rule && 'set-alt-text' === $f->fix_type && (int) ( $f->evidence['attachment_id'] ?? 0 ) > 0 ) {
				$ids[ (int) $f->evidence['attachment_id'] ] = true;
			}
		}
		if ( array() !== $ids ) {
			update_meta_cache( 'post', array_keys( $ids ) );
		}
	}

	/**
	 * The finding as sent to the admin: its own fields plus the recommendation. Every list builds findings
	 * here, so this is where the fix is checked: fix_type, and the action on a step, name only a fixer that
	 * is registered and available now (a lapsed license or a site with the trash off gets the fallback
	 * fix, or none). A list calls payloads(), or prime() first, so the rows cost no query each.
	 *
	 * @param Finding $f Finding.
	 * @return array<string,mixed>
	 */
	public static function payload( Finding $f ): array {
		$offer = Plugin::container()->get( 'fixes' )->offer( $f );
		if ( $offer !== $f->fix_type ) {
			$f           = clone $f;
			$f->fix_type = $offer;
		}
		// Values the scan copied from code this user may not read are not sent, and the steps are written
		// without them. Only this copy changes: the stored finding, its key and fingerprint stay.
		$visible = EvidenceAccess::visible( $f->rule, $f->evidence );
		$held    = '' !== (string) ( is_scalar( $f->evidence['message'] ?? '' ) ? $f->evidence['message'] ?? '' : '' ) && '' === ( $visible['message'] ?? null );
		if ( $visible !== $f->evidence ) {
			$f           = clone $f;
			$f->evidence = $visible;
		}
		// The error of a link finding is sent as the sentence to show. Only this copy changes.
		if ( in_array( $f->rule, self::LINK_ERROR_RULES, true ) && is_string( $f->evidence['error'] ?? null ) && '' !== $f->evidence['error'] ) {
			$shown = self::link_error_label( $f->evidence['error'] );
			if ( $shown !== $f->evidence['error'] ) {
				$f                    = clone $f;
				$f->evidence['error'] = $shown;
			}
		}
		self::$offered      = $f;
		self::$message_held = $held;
		try {
			$recommendation = self::for( $f );
		} finally {
			self::$offered      = null;
			self::$message_held = false;
		}
		return $f->to_array() + array(
			'confidence'     => Confidence::of( $f ),
			'recommendation' => $recommendation,
		);
	}

	/**
	 * The sentence to show for the error a link check stored. The stored error is never translated; what is
	 * shown may be.
	 *
	 * @param string $error The error as a link row or a finding stores it.
	 */
	public static function link_error_label( string $error ): string {
		/**
		 * Filters the text shown for a stored link error. The stored error comes in, the text to show goes out.
		 * A callback maps the string and nothing more: lists ask for every row, so it must not read the
		 * database or send a request. With no callback the stored error is shown as it is. What a callback
		 * returns is shown as plain text, cut to 200 characters.
		 *
		 * @param string $error The stored error.
		 */
		$shown = apply_filters( 'strata_link_error_label', $error );
		if ( ! is_string( $shown ) || $shown === $error ) {
			return $error;
		}
		$shown = self::plain_text( $shown );
		return '' !== $shown ? $shown : $error;
	}

	/** Most characters of a text another plugin can put in a message or a finding. */
	const SHOWN_TEXT_MAX = 200;

	/**
	 * A text from a filter callback as it is shown: no markup, and at most SHOWN_TEXT_MAX characters (whole
	 * characters, never part of one).
	 *
	 * @param string $text Text.
	 */
	public static function plain_text( string $text ): string {
		$text = wp_strip_all_tags( $text );
		// Tags are gone; line breaks and the other control characters are not text either. Each run of them
		// becomes one space (with the spaces around it), so the words on both sides stay apart.
		$clean = preg_replace( '/ *[\x00-\x1F\x7F][\x00-\x1F\x7F ]*/u', ' ', $text );
		if ( null === $clean ) {
			// The text is no valid UTF-8, which a Unicode pattern refuses. A control byte is never part of a
			// longer character, so the same pattern read byte by byte takes out the same bytes.
			$clean = (string) preg_replace( '/ *[\x00-\x1F\x7F][\x00-\x1F\x7F ]*/', ' ', $text );
		}
		$text = trim( $clean );
		return mb_strlen( $text, 'UTF-8' ) > self::SHOWN_TEXT_MAX ? mb_substr( $text, 0, self::SHOWN_TEXT_MAX, 'UTF-8' ) : $text;
	}

	/**
	 * Display name of a code source.
	 *
	 * @param string $id Source id.
	 */
	public static function source_label( string $id ): string {
		$labels = array(
			'theme'                 => __( 'Theme files', 'strata-site-audit' ),
			'customizer'            => __( 'Customizer', 'strata-site-audit' ),
			'wpcode'                => 'WPCode',
			'code-snippets'         => 'Code Snippets',
			'simple-css-js'         => 'Simple Custom CSS and JS',
			'elementor-custom-code' => __( 'Elementor Custom Code', 'strata-site-audit' ),
			'elementor-css'         => __( 'Elementor CSS', 'strata-site-audit' ),
			'elementor-html'        => __( 'Elementor widget', 'strata-site-audit' ),
			'astra-hooks'           => __( 'Astra Custom Layouts', 'strata-site-audit' ),
			'redirection'           => 'Redirection',
			'rank-math'             => 'Rank Math',
			'yoast'                 => 'Yoast SEO Premium',
			'srm'                   => 'Safe Redirect Manager',
			'strata'                => 'Strata',
		);
		return $labels[ $id ] ?? $id;
	}

	/**
	 * Label of a one-click fixer, or null when this build has no such fixer.
	 *
	 * @param string $fixer Fixer id.
	 */
	private static function fixer_label( string $fixer ): ?string {
		if ( CodeBlockSteps::FIXER === $fixer ) {
			return __( 'Delete lines', 'strata-site-audit' );
		}
		$labels = array(
			'disable-snippet'  => __( 'Disable snippet', 'strata-site-audit' ),
			'trash-template'   => __( 'Move to trash', 'strata-site-audit' ),
			'remove-global'    => __( 'Remove global', 'strata-site-audit' ),
			'create-redirect'  => __( 'Add redirect', 'strata-site-audit' ),
			'collapse-chain'   => __( 'Collapse chain', 'strata-site-audit' ),
			'replace-link'     => __( 'Replace link', 'strata-site-audit' ),
			'remove-shortcode' => __( 'Remove shortcode', 'strata-site-audit' ),
			'remove-reference' => __( 'Remove reference', 'strata-site-audit' ),
			'set-alt-text'     => __( 'Add alt text', 'strata-site-audit' ),
			'merge-duplicates' => __( 'Merge duplicates', 'strata-site-audit' ),
			'trash-media'      => __( 'Move to trash', 'strata-site-audit' ),
			'merge-and-trash'  => __( 'Merge and trash copies', 'strata-site-audit' ),
			'remove-widget'    => __( 'Remove from all pages', 'strata-site-audit' ),
			'remove-block'     => __( 'Remove from all posts', 'strata-site-audit' ),
		);
		return $labels[ $fixer ] ?? null;
	}

	/**
	 * A step that removes every reference to a broken link or missing file (the remove-reference fixer).
	 *
	 * @param string $text Step text.
	 * @return array<string,mixed>
	 */
	private static function remove_reference_step( string $text ): array {
		return array(
			'text'   => $text,
			'action' => array(
				'fixer' => 'remove-reference',
				'label' => (string) self::fixer_label( 'remove-reference' ),
			),
		);
	}

	/**
	 * A step that runs the finding's own fixer, or null when it has none or the fixer cannot be offered for this
	 * finding now. payload() has asked the fix service already; a finding passed to for() as it is stored is
	 * asked about here.
	 *
	 * @param Finding $f    Finding.
	 * @param string  $text Step text.
	 * @return array<string,mixed>|null
	 */
	private static function fix_step( Finding $f, string $text ): ?array {
		$label = null === $f->fix_type ? null : self::fixer_label( $f->fix_type );
		if ( null === $label ) {
			return null;
		}
		if ( $f !== self::$offered && null !== self::$offerable && ! ( self::$offerable )( $f, (string) $f->fix_type ) ) {
			return null;
		}
		return array(
			'text'   => $text,
			'action' => array(
				'fixer' => (string) $f->fix_type,
				'label' => $label,
			),
		);
	}

	/**
	 * A step that runs a fixer other than the finding's own, or null when this build has no such fixer.
	 *
	 * @param string  $fixer Fixer id.
	 * @param string  $text  Step text.
	 * @param Finding $f     Finding the step is for, asked whether an offerable fixer takes it.
	 * @return array<string,mixed>|null
	 */
	private static function other_fix_step( string $fixer, string $text, Finding $f ): ?array {
		$label = self::fixer_label( $fixer );
		$fixes = Plugin::container()->get( 'fixes' );
		if ( null === $label || ! in_array( $fixer, $fixes->types(), true ) ) {
			return null;
		}
		$one = $fixes->fixer( $fixer );
		if ( $one instanceof \Strata\Contracts\OfferableFixer && ! $one->offerable( $f ) ) {
			return null;
		}
		return array(
			'text'   => $text,
			'action' => array(
				'fixer' => $fixer,
				'label' => $label,
			),
		);
	}

	/**
	 * A step that runs a given fixer, for rules whose findings from older scans carry no fix type. Null when
	 * this build has no such fixer, or the finding's own fix is another one.
	 *
	 * @param Finding $f     Finding.
	 * @param string  $fixer Fixer id.
	 * @param string  $text  Step text.
	 * @return array<string,mixed>|null
	 */
	private static function named_fix_step( Finding $f, string $fixer, string $text ): ?array {
		if ( null === $f->fix_type && in_array( $fixer, Plugin::container()->get( 'fixes' )->types(), true ) ) {
			$f           = clone $f;
			$f->fix_type = $fixer;
		}
		return $fixer === $f->fix_type ? self::fix_step( $f, $text ) : null;
	}

	/**
	 * Marks a step as another way to do what a step before it does: one of them is done, never both. The
	 * screen shows such a step under "Or", without a number, and its action as a plain button.
	 *
	 * @param array<string,mixed>|null $step Step, or null when there is none.
	 * @return array<string,mixed>|null
	 */
	private static function alt( ?array $step ): ?array {
		return null === $step ? null : $step + array( 'alt' => true );
	}

	/**
	 * A step that is another way, with no link (see alt()).
	 *
	 * @param string $text Text.
	 * @return array<string,mixed>
	 */
	private static function alt_step( string $text ): array {
		return self::step( $text ) + array( 'alt' => true );
	}

	/**
	 * Text step with an optional link.
	 *
	 * @param string      $text Text.
	 * @param string|null $url  Link.
	 * @return array<string,mixed>
	 */
	private static function step( string $text, $url = null ): array {
		$s = array( 'text' => $text );
		if ( is_string( $url ) && '' !== $url ) {
			$s['url'] = $url;
		}
		return $s;
	}

	/**
	 * The Plugins screen link a plugin finding stored, for the user the step is built for. On a network the scan
	 * stores the network Plugins screen (under wp-admin/network/), which only a user who may manage network
	 * plugins can open: anyone else gets the step with no link.
	 *
	 * @param array<string,mixed> $e Evidence.
	 */
	private static function plugins_screen( array $e ): string {
		$url = self::str( $e, 'plugins_url' );
		if ( '' === $url || false === strpos( (string) wp_parse_url( $url, PHP_URL_PATH ), '/wp-admin/network/' ) ) {
			return $url;
		}
		return current_user_can( 'manage_network_plugins' ) ? $url : '';
	}

	/**
	 * String value of an evidence key.
	 *
	 * @param array<string,mixed> $e   Evidence.
	 * @param string              $key Key.
	 */
	private static function str( array $e, string $key ): string {
		return isset( $e[ $key ] ) && is_scalar( $e[ $key ] ) ? (string) $e[ $key ] : '';
	}

	/**
	 * Path part of a URL, or the URL itself when it has none.
	 *
	 * @param string $url URL.
	 */
	private static function path( string $url ): string {
		$p = wp_parse_url( $url, PHP_URL_PATH );
		return is_string( $p ) && '' !== $p ? $p : $url;
	}

	/**
	 * First usable link from a list of found-on or rule entries.
	 *
	 * @param array<string,mixed> $e Evidence.
	 */
	private static function edit_url( array $e ): ?string {
		$u = self::str( $e, 'edit_url' );
		return '' === $u ? null : $u;
	}

	/**
	 * Where a conflict side lives, in words, never an absolute server path: a file under the themes or
	 * plugins folder is shown relative to that folder (strata-child/functions.php), anything else by its label.
	 *
	 * @param array<string,mixed> $s Side.
	 */
	private static function place( array $s ): string {
		$file = str_replace( '\\', '/', self::str( $s, 'file' ) );
		foreach ( array( get_theme_root(), WP_PLUGIN_DIR ) as $root ) {
			$root = trailingslashit( str_replace( '\\', '/', $root ) );
			if ( '' !== $file && 0 === strpos( $file, $root ) && strlen( $file ) > strlen( $root ) ) {
				return substr( $file, strlen( $root ) );
			}
		}
		return self::str( $s, 'label' );
	}

	/**
	 * A side as named in a summary: a theme or plugin file by its path, Additional CSS by that name, and any
	 * other code by its label in quotes and the plugin or builder it lives in ("Helper function" in Code Snippets).
	 *
	 * @param array<string,mixed> $s Side.
	 */
	private static function where( array $s ): string {
		$source = self::str( $s, 'source' );
		$place  = self::place( $s );
		if ( 'theme' === $source || 'customizer' === $source || self::str( $s, 'label' ) !== $place ) {
			return $place;
		}
		$owner = 0 === strpos( $source, 'elementor-' ) ? 'Elementor' : self::source_label( $source );
		/* translators: 1: name of the code, 2: plugin or builder it lives in. */
		return sprintf( __( '"%1$s" in %2$s', 'strata-site-audit' ), $place, $owner );
	}

	/**
	 * Sides of a conflict that carry a source.
	 *
	 * @param array<string,mixed> $e Evidence.
	 * @return array<int,array<string,mixed>>
	 */
	private static function sides( array $e ): array {
		$out = array();
		foreach ( (array) ( $e['sides'] ?? array() ) as $s ) {
			if ( is_array( $s ) ) {
				$out[] = $s;
			}
		}
		return $out;
	}

	/**
	 * How to remove one copy, as a short phrase and as a full step.
	 *
	 * @param array<string,mixed> $s      Side.
	 * @param string              $thing  What to remove, as a noun phrase.
	 * @param string|null         $action Fixer id when Strata can remove this copy in one click.
	 * @return array{how:string,step:array<string,mixed>}
	 */
	private static function removal( array $s, string $thing, ?string $action ): array {
		$source = self::str( $s, 'source' );
		$label  = self::str( $s, 'label' );
		$line   = (int) ( $s['line'] ?? 0 );
		$place  = self::place( $s );
		$url    = self::edit_url( $s );
		$flabel = null === $action ? null : self::fixer_label( $action );
		// A copy that names its lines: say exactly which lines to delete, and delete them in one click where Strata can.
		$block = CodeBlockSteps::removal( $s );
		if ( null !== $block && ( null === $action || null === $flabel || ! in_array( $source, self::TOGGLEABLE_SOURCES, true ) ) ) {
			return $block;
		}
		if ( null !== $action && null !== $flabel && in_array( $source, self::TOGGLEABLE_SOURCES, true ) ) {
			/* translators: %s: snippet name. */
			$how = sprintf( __( 'Disable the snippet "%s"', 'strata-site-audit' ), $label );
			/* translators: %s: snippet name. */
			$step           = self::step( sprintf( __( 'Disable the snippet "%s". Strata can do this for you, and you can undo it.', 'strata-site-audit' ), $label ), $url );
			$step['action'] = array(
				'fixer' => $action,
				'label' => $flabel,
			);

			$out = array(
				'how'      => $how,
				'step'     => $step,
				'disabled' => true,
			);
			if ( null !== $block ) {
				// Disabling switches off the whole snippet; deleting only the copy's lines keeps the rest of it.
				$out['extra'] = $block['step'];
			}
			return $out;
		}
		if ( 'theme' === $source ) {
			if ( $line > 0 ) {
				/* translators: 1: what to remove, 2: file, 3: line number. */
				$how = sprintf( __( 'Remove %1$s from %2$s line %3$d', 'strata-site-audit' ), $thing, $place, $line );
				/* translators: 1: what to remove, 2: file, 3: line number. */
				$text = sprintf( __( 'Remove %1$s from %2$s line %3$d. Strata never edits theme files, because a slip there can take the whole site down, so make this change in your own editor or the Theme File Editor.', 'strata-site-audit' ), $thing, $place, $line );
			} else {
				/* translators: 1: what to remove, 2: file. */
				$how = sprintf( __( 'Remove %1$s from %2$s', 'strata-site-audit' ), $thing, $place );
				/* translators: 1: what to remove, 2: file. */
				$text = sprintf( __( 'Remove %1$s from %2$s. Strata never edits theme files, because a slip there can take the whole site down, so make this change in your own editor or the Theme File Editor.', 'strata-site-audit' ), $thing, $place );
			}
			return array(
				'how'  => $how,
				'step' => self::step( $text, null === $url || $line <= 0 ? $url : ( EditorJump::url( $source, $url, $line ) ?? $url ) ),
			);
		}
		if ( 'customizer' === $source ) {
			/* translators: %s: what to remove. */
			$how = sprintf( __( 'Remove %s from Additional CSS', 'strata-site-audit' ), $thing );
			return array(
				'how'  => $how,
				/* translators: %s: what to remove. */
				'step' => self::step( sprintf( __( 'Remove %s from Additional CSS. Open the Customizer, choose Additional CSS and delete it there.', 'strata-site-audit' ), $thing ), $url ),
			);
		}
		if ( 'elementor-html' === $source ) {
			/* translators: 1: what to remove, 2: widget name. */
			$how = sprintf( __( 'Remove %1$s by editing the widget "%2$s"', 'strata-site-audit' ), $thing, $label );
			return array(
				'how'  => $how,
				/* translators: 1: what to remove, 2: widget name. */
				'step' => self::step( sprintf( __( 'Remove %1$s by editing the widget "%2$s".', 'strata-site-audit' ), $thing, $label ), $url ),
			);
		}
		/* translators: 1: what to remove, 2: name of the code, 3: plugin or builder name. */
		$how = sprintf( __( 'Remove %1$s from "%2$s" in %3$s', 'strata-site-audit' ), $thing, $label, self::source_label( $source ) );
		return array(
			'how'  => $how,
			/* translators: 1: what to remove, 2: name of the code, 3: plugin or builder name. */
			'step' => self::step( sprintf( __( 'Remove %1$s from "%2$s" in %3$s.', 'strata-site-audit' ), $thing, $label, self::source_label( $source ) ), $url ),
		);
	}

	/**
	 * Assembles a conflict recommendation.
	 *
	 * @param string                           $subject Noun phrase for the thing that stays, e.g. a function name.
	 * @param string                           $thing   Noun phrase for what is removed from the other copies.
	 * @param array<string,mixed>              $keep    Side to keep.
	 * @param array<int,array<string,mixed>>   $removes Sides to remove.
	 * @param array<string,string>             $actions Fixer id by unit id for removals Strata can do in one click.
	 * @param string[]                         $notes   Extra closing steps.
	 * @return array<string,mixed>
	 */
	private static function assemble( string $subject, string $thing, array $keep, array $removes, array $actions, array $notes ): array {
		$places = array();
		$all_do = array() !== $removes;
		$steps  = array();
		$remove = array();
		/* translators: 1: what stays, 2: where it stays. */
		$steps[] = self::step( sprintf( __( 'Keep %1$s in %2$s.', 'strata-site-audit' ), $subject, self::where( $keep ) ), self::edit_url( $keep ) );
		foreach ( $removes as $s ) {
			$r        = self::removal( $s, $thing, $actions[ self::str( $s, 'unit_id' ) ] ?? null );
			$places[] = self::where( $s );
			$all_do   = $all_do && ! empty( $r['disabled'] );
			$steps[]  = $r['step'];
			if ( isset( $r['extra'] ) ) {
				// The second way to take the same copy out: one of the two, never both.
				$steps[] = self::alt( $r['extra'] );
			}
			$remove[] = array(
				'source' => self::str( $s, 'source' ),
				'label'  => self::str( $s, 'label' ),
				'how'    => $r['how'],
			);
		}
		foreach ( $notes as $n ) {
			$steps[] = self::step( $n );
		}
		$where = self::where( $keep );
		$count = count( $removes );
		if ( $all_do && 1 === $count ) {
			/* translators: 1: snippet name in quotes and where it lives, 2: what stays, 3: where it stays. */
			$summary = sprintf( __( 'Disable the snippet %1$s and keep %2$s in %3$s.', 'strata-site-audit' ), $places[0], $subject, $where );
		} elseif ( 1 === $count ) {
			/* translators: 1: what to remove, 2: where to remove it from, 3: where the kept copy is. */
			$summary = sprintf( __( 'Remove %1$s from %2$s and keep the one in %3$s.', 'strata-site-audit' ), $thing, $places[0], $where );
		} else {
			/* translators: 1: what to remove, 2: list of places to remove it from, 3: where the kept copy is. */
			$summary = sprintf( __( 'Remove %1$s from %2$s, and keep the one in %3$s.', 'strata-site-audit' ), $thing, wp_sprintf( '%l', $places ), $where );
		}
		return array(
			'summary' => $summary,
			'steps'   => $steps,
			'keep'    => array(
				'source' => self::str( $keep, 'source' ),
				'label'  => self::str( $keep, 'label' ),
			),
			'remove'  => $remove,
		);
	}

	/**
	 * Splits sides into the one to keep and the rest, by SOURCE_ORDER.
	 *
	 * @param array<int,array<string,mixed>> $sides Sides.
	 * @return array{0:array<string,mixed>,1:array<int,array<string,mixed>>}
	 */
	private static function split( array $sides ): array {
		$i    = SourceRank::keep_index( $sides );
		$rest = $sides;
		unset( $rest[ $i ] );
		return array( $sides[ $i ], array_values( $rest ) );
	}

	/**
	 * Like split(), but keeps the side whose unit the scanner named, when it is among the sides.
	 *
	 * @param array<int,array<string,mixed>> $sides Sides.
	 * @param string                         $unit  Unit id to keep, or an empty string for the keep order.
	 * @return array{0:array<string,mixed>,1:array<int,array<string,mixed>>}
	 */
	private static function split_keeping( array $sides, string $unit ): array {
		if ( '' !== $unit ) {
			foreach ( array_values( $sides ) as $i => $s ) {
				if ( self::str( $s, 'unit_id' ) === $unit ) {
					$rest = array_values( $sides );
					unset( $rest[ $i ] );
					return array( $s, array_values( $rest ) );
				}
			}
		}
		return self::split( $sides );
	}

	/**
	 * Recommendation for duplicate code where one copy is guarded and the load order is not certain: it names
	 * no copy to keep and offers no action, because the copy that runs is the one that loads first. When an
	 * unguarded copy exists, loading after the guarded one it stops the site with a redeclare error, so the
	 * text gives both outcomes; when every enabled copy is guarded, whichever loads first runs.
	 *
	 * @param string                         $thing Noun phrase for the duplicated code.
	 * @param array<int,array<string,mixed>> $sides Sides.
	 * @return array<string,mixed>
	 */
	private static function undecided( string $thing, array $sides ): array {
		$all_guarded = true;
		$steps       = array();
		foreach ( $sides as $s ) {
			if ( ! empty( $s['enabled'] ) && 'guarded' !== self::str( $s, 'detail' ) ) {
				$all_guarded = false;
			}
			/* translators: 1: where one copy lives, 2: whether it is guarded or not guarded. */
			$steps[] = self::step( sprintf( __( 'Open %1$s (%2$s).', 'strata-site-audit' ), self::where( $s ), 'guarded' === self::str( $s, 'detail' ) ? __( 'guarded', 'strata-site-audit' ) : __( 'not guarded', 'strata-site-audit' ) ), self::edit_url( $s ) );
		}
		if ( $all_guarded ) {
			/* translators: %s: what is duplicated, such as "the function my_logo". */
			$summary = sprintf( __( 'Every copy of %s is guarded, so whichever loads first runs and the others are skipped. Strata cannot tell which one that is here.', 'strata-site-audit' ), $thing );
			/* translators: %s: what is duplicated, such as "the function my_logo". */
			$steps[] = self::step( sprintf( __( 'Decide which copy of %s you want to run, then remove the others.', 'strata-site-audit' ), $thing ) );
		} else {
			/* translators: %s: what is duplicated, such as "the function my_logo". */
			$summary = sprintf( __( 'One copy of %s is guarded. If it loads second, it is skipped. If it loads first, the other copy stops the site with an error. Strata cannot tell which loads first here, so check before you remove either.', 'strata-site-audit' ), $thing );
			/* translators: %s: what is duplicated, such as "the function my_logo". */
			$steps[] = self::step( sprintf( __( 'Find out which copy of %s runs, keep that one and remove the other.', 'strata-site-audit' ), $thing ) );
		}
		return array(
			'summary' => $summary,
			'steps'   => $steps,
			'keep'    => null,
			'remove'  => array(),
		);
	}

	/**
	 * The one-click action on the copy the scanner marked for disabling, keyed by its unit id. Empty unless the
	 * finding's fix is disable-snippet and the marked copy is not the one being kept.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $keep Side to keep.
	 * @return array<string,string>
	 */
	private static function disable_action( Finding $f, array $keep ): array {
		$disable = self::str( $f->evidence, 'disable' );
		if ( 'disable-snippet' !== $f->fix_type || '' === $disable || self::str( $keep, 'unit_id' ) === $disable ) {
			return array();
		}
		return array( $disable => 'disable-snippet' );
	}

	/**
	 * Recommendation for a conflict rule, or null when the evidence is not usable.
	 *
	 * @param Finding $f Finding.
	 * @return array<string,mixed>|null
	 */
	private static function conflict( Finding $f ): ?array {
		$e     = $f->evidence;
		$sides = self::sides( $e );
		if ( count( $sides ) < 2 ) {
			return null;
		}
		switch ( $f->rule ) {
			case 'duplicate-definition':
				$name = self::str( $e, 'name' );
				switch ( self::str( $e, 'kind' ) ) {
					case 'class':
						/* translators: %s: class name. */
						$thing = sprintf( __( 'the class %s', 'strata-site-audit' ), $name );
						break;
					case 'constant':
						/* translators: %s: constant name. */
						$thing = sprintf( __( 'the constant %s', 'strata-site-audit' ), $name );
						break;
					case 'shortcode':
						/* translators: %s: shortcode tag. */
						$thing = sprintf( __( 'the shortcode %s', 'strata-site-audit' ), $name );
						break;
					default:
						/* translators: %s: function name. */
						$thing = sprintf( __( 'the function %s', 'strata-site-audit' ), $name );
				}
				if ( 'unknown' === self::str( $e, 'load_order' ) ) {
					return self::undecided( $thing, $sides );
				}
				list( $keep, $removes ) = self::split_keeping( $sides, self::str( $e, 'keep' ) );
				// The scanner names the copy the fixer switches off (never the kept one); the action sits on it.
				$r = self::assemble( $name, $thing, $keep, $removes, self::disable_action( $f, $keep ), array() );
				if ( '' !== self::str( $e, 'keep' ) ) {
					// The copy that runs is named by the scanner; the guarded copies are skipped, so removing them is optional.
					/* translators: 1: what is duplicated, such as "the function my_logo", 2: where the copy that runs lives. */
					$r['summary'] = sprintf( __( 'The guarded copies of %1$s are skipped because %2$s defines it first. Removing them is optional.', 'strata-site-audit' ), $thing, self::where( $keep ) );
				}
				return $r;

			case 'redundant-snippet':
				list( $keep, $removes ) = self::split( $sides );
				$actions                = self::disable_action( $f, $keep );
				$label                  = self::str( $e, 'label' );
				/* translators: %s: what the duplicated code does. */
				$thing = sprintf( __( 'the duplicate "%s" code', 'strata-site-audit' ), $label );
				$r     = self::assemble( $label, $thing, $keep, $removes, $actions, array() );
				$kept  = self::where( $keep );
				/* translators: %s: the copy to keep and where it lives. */
				$r['steps'][0]['text'] = sprintf( __( 'Keep %s.', 'strata-site-audit' ), $kept );
				$others                = array_map( array( self::class, 'where' ), $removes );
				if ( 1 === count( $removes ) && array() !== $actions ) {
					/* translators: 1: snippet to disable and where it lives, 2: snippet to keep and where it lives. */
					$r['summary'] = sprintf( __( 'Disable the snippet %1$s and keep %2$s, which does the same job.', 'strata-site-audit' ), $others[0], $kept );
				} elseif ( 1 === count( $removes ) ) {
					/* translators: 1: code to remove and where it lives, 2: code to keep and where it lives. */
					$r['summary'] = sprintf( __( 'Remove %1$s and keep %2$s, which does the same job.', 'strata-site-audit' ), $others[0], $kept );
				} else {
					/* translators: 1: code to keep and where it lives, 2: list of the other copies. */
					$r['summary'] = sprintf( __( 'Keep %1$s and remove %2$s, which do the same job.', 'strata-site-audit' ), $kept, wp_sprintf( '%l', $others ) );
				}
				return $r;

			case 'duplicate-tracking':
				list( $keep, $removes ) = self::split( $sides );
				/* translators: %s: tracking tag id. */
				$tag = sprintf( __( 'the tag %s', 'strata-site-audit' ), self::str( $e, 'id' ) );
				return self::assemble(
					$tag,
					$tag,
					$keep,
					$removes,
					array(),
					array(
						/* translators: %s: name of the suggested copy. */
						sprintf( __( 'Check which copy loads on every page and keep that one; it is usually %s.', 'strata-site-audit' ), self::str( $keep, 'label' ) ),
						__( 'A tag manager may already load this tag, so check it before keeping a direct copy.', 'strata-site-audit' ),
					)
				);

			case 'duplicate-library':
				$vers    = array_values( array_filter( array_map( 'strval', (array) ( $e['versions'] ?? array() ) ) ) );
				$version = null;
				if ( count( $vers ) > 1 ) {
					/* translators: %s: list of versions. */
					$version = sprintf( __( 'Versions %s are loaded. Keep the newest one your code works with.', 'strata-site-audit' ), implode( ', ', $vers ) );
				}
				if ( 1 === count( array_unique( array_column( $sides, 'unit_id' ) ) ) && isset( $sides[0]['unit_id'] ) ) {
					// One source loads the library in more than one version: there is no other source to keep.
					$where = self::where( $sides[0] );
					/* translators: %s: where the code lives, such as "Hero widget" in Elementor. */
					$steps = array( self::step( sprintf( __( 'Open %s and remove the versions you do not keep.', 'strata-site-audit' ), $where ), self::edit_url( $sides[0] ) ) );
					if ( null !== $version ) {
						$steps[] = self::step( $version );
					}
					return array(
						/* translators: 1: library name, 2: where the code lives, such as "Hero widget" in Elementor. */
						'summary' => sprintf( __( 'Keep one version of %1$s in %2$s and remove the others.', 'strata-site-audit' ), self::str( $e, 'library' ), $where ),
						'steps'   => $steps,
						'keep'    => null,
						'remove'  => array(),
					);
				}
				list( $keep, $removes ) = self::split( $sides );
				/* translators: %s: library name. */
				$copy  = sprintf( __( 'the %s copy', 'strata-site-audit' ), self::str( $e, 'library' ) );
				$notes = array( __( 'If WordPress enqueues one copy by handle, keep that one and remove the hard-coded copies.', 'strata-site-audit' ) );
				if ( null !== $version ) {
					$notes[] = $version;
				}
				return self::assemble( $copy, $copy, $keep, $removes, array(), $notes );

			case 'same-hook-competing':
				$winner = self::str( $e, 'winner' );
				$keep   = end( $sides );
				$rest   = array();
				foreach ( $sides as $s ) {
					if ( '' !== $winner && self::str( $s, 'unit_id' ) === $winner ) {
						$keep = $s;
					}
				}
				foreach ( $sides as $s ) {
					if ( $s !== $keep ) {
						$rest[] = $s;
					}
				}
				$hook = self::str( $e, 'hook' );
				/* translators: %s: filter name. */
				$thing = sprintf( __( 'the %s filter callback', 'strata-site-audit' ), $hook );
				/* translators: %s: filter name. */
				$subject = sprintf( __( 'the %s filter that runs last', 'strata-site-audit' ), $hook );
				return self::assemble(
					$subject,
					$thing,
					(array) $keep,
					$rest,
					array(),
					array( __( 'To let a different source win instead, give its callback a higher priority number, because the highest number runs last.', 'strata-site-audit' ) )
				);

			case 'hook-removed-elsewhere':
				$callback = self::str( $e, 'callback' );
				$hook     = self::str( $e, 'hook' );
				/* translators: 1: callback name, 2: hook name. */
				$thing = sprintf( __( 'the line that removes %1$s from %2$s', 'strata-site-audit' ), $callback, $hook );
				$r     = self::assemble(
					$callback,
					$thing,
					$sides[0],
					array( $sides[1] ),
					array(),
					array( __( 'If the callback should not run at all, delete it where it is added instead.', 'strata-site-audit' ) )
				);
				$where = self::where( $sides[1] );
				if ( isset( $e['same_priority'] ) && false === $e['same_priority'] ) {
					// The removal uses a different priority, so it silently does nothing: the summary says so.
					/* translators: 1: callback name, 2: hook name, 3: where the removal is. */
					$r['summary'] = sprintf( __( 'Delete the line in %3$s that removes %1$s from %2$s, which does nothing.', 'strata-site-audit' ), $callback, $hook, $where );
					/* translators: %s: callback name. */
					$r['steps'][] = self::alt_step( sprintf( __( 'Or give the removal the same priority as where %s is added, if you meant to remove it.', 'strata-site-audit' ), $callback ) );
				} else {
					/* translators: 1: callback name, 2: hook name, 3: where the removal is. */
					$r['summary'] = sprintf( __( 'Delete the line in %3$s that removes %1$s from %2$s.', 'strata-site-audit' ), $callback, $hook, $where );
				}
				return $r;

			case 'enqueue-dequeue-fight':
				$handle = self::str( $e, 'handle' );
				/* translators: %s: asset handle. */
				$thing = sprintf( __( 'the dequeue of %s', 'strata-site-audit' ), $handle );
				/* translators: %s: asset handle. */
				$subject = sprintf( __( 'the "%s" asset loading', 'strata-site-audit' ), $handle );
				$r       = self::assemble(
					$subject,
					$thing,
					$sides[0],
					array( $sides[1] ),
					array(),
					array( __( 'If you do not want this asset on your site, remove the place that loads it instead.', 'strata-site-audit' ) )
				);
				/* translators: 1: asset handle, 2: where it is dequeued, 3: where it is enqueued. */
				$r['summary'] = sprintf( __( 'Delete the dequeue of %1$s from %2$s, so it loads as %3$s intends.', 'strata-site-audit' ), $handle, self::where( $sides[1] ), self::where( $sides[0] ) );
				return $r;

			case 'css-cross-source-fight':
				$winner = $e['winner'] ?? null;
				$keep   = null;
				foreach ( $sides as $s ) {
					if ( null !== $winner && self::str( $s, 'unit_id' ) === (string) $winner ) {
						$keep = $s;
					}
				}
				// When the cascade has a known winner, keep that copy so visitors see no change. Otherwise
				// fall back to the keep order.
				if ( null === $keep ) {
					list( $keep, $rest ) = self::split( $sides );
					$notes               = array( __( 'Strata cannot tell which value shows today, so check the page after the change.', 'strata-site-audit' ) );
				} else {
					$rest = array();
					foreach ( $sides as $s ) {
						if ( $s !== $keep ) {
							$rest[] = $s;
						}
					}
					$notes = array();
				}
				$property = self::str( $e, 'property' );
				/* translators: %s: CSS property. */
				$thing = sprintf( __( 'the %s value', 'strata-site-audit' ), $property );
				/* translators: 1: CSS property, 2: selector. */
				$subject = sprintf( __( '%1$s for %2$s', 'strata-site-audit' ), $property, self::str( $e, 'selector' ) );
				return self::assemble( $subject, $thing, (array) $keep, $rest, array(), $notes );
		}
		return null;
	}

	/**
	 * One step for a compat item.
	 *
	 * @param array<string,mixed> $item Item: check, php, line, name.
	 */
	private static function compat_step( array $item ): string {
		$check = (string) ( $item['check'] ?? '' );
		$line  = (int) ( $item['line'] ?? 0 );
		$name  = (string) ( $item['name'] ?? '' );
		$php   = (string) ( $item['php'] ?? '' );
		switch ( $check ) {
			case 'function':
				$row     = PhpCompat::FUNCTIONS[ strtolower( $name ) ] ?? array( $php, 'deprecated', null );
				$replace = $row[2];
				if ( 'removed' === $row[1] ) {
					return null !== $replace
						/* translators: 1: line number, 2: function name, 3: PHP version, 4: replacement code. */
						? sprintf( __( 'Line %1$d: %2$s() was removed in PHP %3$s. Use %4$s instead.', 'strata-site-audit' ), $line, $name, $php, $replace )
						/* translators: 1: line number, 2: function name, 3: PHP version. */
						: sprintf( __( 'Line %1$d: %2$s() was removed in PHP %3$s. Remove the call or replace it.', 'strata-site-audit' ), $line, $name, $php );
				}
				return null !== $replace
					/* translators: 1: line number, 2: function name, 3: PHP version, 4: replacement code. */
					? sprintf( __( 'Line %1$d: %2$s() is deprecated since PHP %3$s. Use %4$s instead.', 'strata-site-audit' ), $line, $name, $php, $replace )
					/* translators: 1: line number, 2: function name, 3: PHP version. */
					: sprintf( __( 'Line %1$d: %2$s() is deprecated since PHP %3$s.', 'strata-site-audit' ), $line, $name, $php );
			case 'constant':
				if ( 'E_USER_ERROR' === $name ) {
					/* translators: %d: line number. */
					return sprintf( __( 'Line %d: trigger_error() with E_USER_ERROR is deprecated since PHP 8.4. Throw an exception or call exit() instead.', 'strata-site-audit' ), $line );
				}
				$replace = PhpCompat::CONSTANTS[ $name ][2] ?? null;
				return null !== $replace
					/* translators: 1: line number, 2: constant name, 3: PHP version, 4: replacement code. */
					? sprintf( __( 'Line %1$d: %2$s is deprecated since PHP %3$s. Use %4$s instead.', 'strata-site-audit' ), $line, $name, $php, $replace )
					/* translators: 1: line number, 2: constant name, 3: PHP version. */
					: sprintf( __( 'Line %1$d: %2$s is deprecated since PHP %3$s. Remove it.', 'strata-site-audit' ), $line, $name, $php );
			case 'removed-syntax':
				/* translators: %d: line number. */
				return sprintf( __( 'Line %d: PHP 8.0 cannot read this line. Old string offsets such as $a{0} are the usual cause: write $a[0]. More lines like it may follow.', 'strata-site-audit' ), $line );
			case 'removed-cast':
				return '(unset)' === $name
					/* translators: %d: line number. */
					? sprintf( __( 'Line %d: the (unset) cast was removed in PHP 8.0. Assign null instead.', 'strata-site-audit' ), $line )
					/* translators: %d: line number. */
					: sprintf( __( 'Line %d: the (real) cast was removed in PHP 8.0. Write (float) instead.', 'strata-site-audit' ), $line );
			case 'nested-ternary':
				/* translators: %d: line number. */
				return sprintf( __( 'Line %d: a nested ? : without brackets. PHP 8.0 cannot read it. Add brackets around the inner part.', 'strata-site-audit' ), $line );
			case 'optional-before-required':
				return '' !== $name
					/* translators: 1: line number, 2: parameter name. */
					? sprintf( __( 'Line %1$d: the optional parameter %2$s comes before a required one. Remove its default value.', 'strata-site-audit' ), $line, $name )
					/* translators: %d: line number. */
					: sprintf( __( 'Line %d: an optional parameter comes before a required one. Remove its default value.', 'strata-site-audit' ), $line );
			case 'dollar-brace-string':
				return '' !== $name
					/* translators: 1: line number, 2: variable name. */
					? sprintf( __( 'Line %1$d: "${%2$s}" inside a string. Write "{$%2$s}" instead.', 'strata-site-audit' ), $line, $name )
					/* translators: %d: line number. */
					: sprintf( __( 'Line %d: "${" inside a string. Write "{$" instead.', 'strata-site-audit' ), $line );
			case 'mb-html-entities':
				/* translators: %d: line number. */
				return sprintf( __( 'Line %d: mb_convert_encoding() with HTML-ENTITIES. Use htmlspecialchars() or mb_encode_numericentity() instead.', 'strata-site-audit' ), $line );
			case 'dynamic-property':
				return '' !== $name
					/* translators: 1: line number, 2: property name. */
					? sprintf( __( 'Line %1$d: $this->%2$s is not declared in the class. Declare it at the top of the class.', 'strata-site-audit' ), $line, $name )
					/* translators: %d: line number. */
					: sprintf( __( 'Line %d: a property set on $this is not declared in the class. Declare it at the top of the class.', 'strata-site-audit' ), $line );
			case 'no-arg-get-class':
				/* translators: 1: line number, 2: function name, 3: replacement code. */
				return sprintf( __( 'Line %1$d: %2$s() without an argument. Write %3$s instead.', 'strata-site-audit' ), $line, $name, 'get_parent_class' === $name ? 'parent::class' : 'self::class' );
			case 'implicit-nullable':
				return '' !== $name
					/* translators: 1: line number, 2: parameter name. */
					? sprintf( __( 'Line %1$d: %2$s defaults to null but its type does not allow null. Add ? before the type.', 'strata-site-audit' ), $line, $name )
					/* translators: %d: line number. */
					: sprintf( __( 'Line %d: a parameter defaults to null but its type does not allow null. Add ? before the type.', 'strata-site-audit' ), $line );
		}
		/* translators: %d: line number. */
		return sprintf( __( 'Line %d: this line needs a change for newer PHP versions.', 'strata-site-audit' ), $line );
	}

	/**
	 * Recommendation for every non-conflict rule, and the fallback for anything unknown.
	 *
	 * @param Finding $f Finding.
	 * @return array<string,mixed>
	 */
	private static function generic( Finding $f ): array {
		$e     = $f->evidence;
		$url   = self::edit_url( $e );
		$label = self::str( $e, 'label' );
		$line  = (int) ( $e['line'] ?? 0 );
		$steps = array();
		// Code that names a line opens in its own editor at that line, where Strata can target the editor.
		if ( $line > 0 && null !== $url && '' !== self::str( $e, 'unit_id' ) ) {
			$url = EditorJump::url( explode( ':', self::str( $e, 'unit_id' ), 2 )[0], $url, $line ) ?? $url;
		}
		switch ( $f->rule ) {
			case 'broken-internal-link':
				/* translators: %s: URL path. */
				$summary = sprintf( __( 'Fix the link to %s or send it to a page that works.', 'strata-site-audit' ), self::path( self::str( $e, 'url' ) ) );
				$steps[] = self::step( __( 'Edit the pages that link to it and point the link at a working address.', 'strata-site-audit' ) );
				$fix     = self::alt( self::fix_step( $f, __( 'Or let Strata fix it for you.', 'strata-site-audit' ) ) );
				if ( null !== $fix ) {
					$steps[] = $fix;
				}
				// A link Strata can rewrite in place can also be answered by a redirect from the missing address.
				if ( 'replace-link' === $f->fix_type ) {
					$redirect = self::alt( self::other_fix_step( 'create-redirect', __( 'Or add a redirect so visitors who follow the link reach a working page. The links stay as they are.', 'strata-site-audit' ), $f ) );
					if ( null !== $redirect ) {
						$steps[] = $redirect;
					}
				}
				// Not for an address Strata has no way to search for: the fix would find nothing and refuse.
				if ( LinkPlaces::searchable( self::str( $e, 'url' ) ) ) {
					$steps[] = self::alt( self::remove_reference_step( __( 'Or remove the link everywhere it is used. The link text stays; no page is deleted.', 'strata-site-audit' ) ) );
				} else {
					// An address of this site with no search key is the site root, with or without a query, and
					// Add redirect is not offered for the root either: there is no fix at all.
					$steps[] = self::step( __( 'Strata cannot search for this address, so it offers no automatic fix. Edit the pages by hand.', 'strata-site-audit' ) );
				}
				break;
			case 'broken-asset':
				/* translators: %s: URL path. */
				$summary = sprintf( __( 'Restore or replace the missing file %s.', 'strata-site-audit' ), self::path( self::str( $e, 'url' ) ) );
				$steps[] = self::step( __( 'Upload the file again to the same address, or edit the pages that use it so they point at a file that exists.', 'strata-site-audit' ) );
				$steps[] = self::alt( self::remove_reference_step( __( 'Or remove it from every place that uses it. The pages stay; only the reference to the missing file goes.', 'strata-site-audit' ) ) );
				break;
			case 'link-unchecked':
				/* translators: %s: URL path. */
				$summary = sprintf( __( 'Scan again so Strata can check %s and the links on it.', 'strata-site-audit' ), self::path( self::str( $e, 'url' ) ) );
				$steps[] = 0 === (int) ( $e['status'] ?? 0 )
					? self::step( __( 'Your server did not answer when Strata asked for this address, on the first try or the later one. Open it in your browser to see that it loads, or use Check again below.', 'strata-site-audit' ) )
					: self::step( __( 'Your host limited how fast Strata could request pages, and kept refusing this address after several tries spread over the scan. Open it in your browser to see that it loads, or use Check again below.', 'strata-site-audit' ) );
				$steps[] = self::step( __( 'Raise "Pause between requests" in Strata\'s settings, or ask your host to allow the Strata-Audit user agent, then run the scan again.', 'strata-site-audit' ) );
				break;
			case 'crawl-limit-reached':
				$summary = sprintf(
					/* translators: %s: number of addresses, such as 1,240. */
					_n( '%s address of this site was found and not checked.', '%s addresses of this site were found and not checked.', (int) ( $e['not_checked'] ?? 0 ), 'strata-site-audit' ),
					number_format_i18n( (int) ( $e['not_checked'] ?? 0 ) )
				);
				$steps[] = (int) ( $e['limit'] ?? 0 ) <= Features::FREE_CRAWL_LIMIT && ! Plugin::container()->get( 'features' )->is_pro()
					/* translators: %s: number of pages, such as 500. */
					? self::step( sprintf( __( 'This plan reads up to %s pages in one scan. What was read is complete; the pages after that were not looked at.', 'strata-site-audit' ), number_format_i18n( Features::FREE_CRAWL_LIMIT ) ) )
					: self::step( __( 'Raise "Pages to crawl" in Strata\'s settings and scan Links again, if the site really has that many pages.', 'strata-site-audit' ) );
				$steps[] = self::step( __( 'A site with far fewer pages than this has links that lead to the same pages under many addresses, such as a calendar or a filter. Add their path to "Paths to skip", or their parameter to "Parameters to ignore".', 'strata-site-audit' ) );
				break;
			case 'broken-external-link':
				/* translators: %s: URL. */
				$summary = sprintf( __( 'Update or remove the link to %s.', 'strata-site-audit' ), self::str( $e, 'url' ) );
				$steps[] = self::step( __( 'Open the pages that link to it and replace the link with a working address, or delete the link.', 'strata-site-audit' ) );
				$steps[] = self::step( __( 'Run another scan if the other site was only down briefly.', 'strata-site-audit' ) );
				break;
			case 'redirect-chain':
				/* translators: 1: first URL path, 2: final URL path. */
				$summary = sprintf( __( 'Point the redirect from %1$s straight at %2$s.', 'strata-site-audit' ), self::path( self::str( $e, 'url' ) ), self::path( self::str( $e, 'final_url' ) ) );
				$steps[] = self::step( __( 'Change the first redirect so it goes directly to the final page, which removes the extra hops.', 'strata-site-audit' ) );
				$fix     = self::fix_step( $f, __( 'Let Strata collapse the chain for you.', 'strata-site-audit' ) );
				if ( null !== $fix ) {
					$steps[] = $fix;
				} elseif ( isset( $e['rule']['source'] ) ) {
					/* translators: %s: redirect plugin name. */
					$steps[] = self::step( sprintf( __( 'Edit the rule in %s.', 'strata-site-audit' ), self::source_label( (string) $e['rule']['source'] ) ) );
				}
				break;
			case 'redirect-loop':
				/* translators: %s: URL path. */
				$summary = sprintf( __( 'Change one of the redirects for %s so it stops pointing back.', 'strata-site-audit' ), self::path( self::str( $e, 'url' ) ) );
				$steps[] = self::step( __( 'Open your redirect plugin, find the rules for this address and edit or delete the one that sends visitors back.', 'strata-site-audit' ) );
				break;
			case 'redirect-to-404':
				/* translators: 1: URL path the redirect starts at, 2: its current target. */
				$summary = sprintf( __( 'Point the redirect from %1$s at a page that exists instead of %2$s.', 'strata-site-audit' ), self::str( $e, 'from' ), self::str( $e, 'to' ) );
				/* translators: %s: redirect plugin name. */
				$steps[] = self::step( sprintf( __( 'Edit the rule in %s and choose a working target.', 'strata-site-audit' ), self::source_label( self::str( $e, 'source' ) ) ), $url );
				$steps[] = self::alt_step( __( 'Or restore the page the redirect points at.', 'strata-site-audit' ) );
				break;
			case 'redirect-shadowed':
				$from   = self::str( $e, 'from' );
				$plugin = self::source_label( self::str( $e, 'source' ) );
				if ( ! empty( $e['post_id'] ) ) {
					/* translators: %s: URL path. */
					$summary = sprintf( __( 'Delete the redirect from %s, or change the address of the published page that answers it first.', 'strata-site-audit' ), $from );
					/* translators: %s: redirect plugin name. */
					$steps[] = self::step( sprintf( __( 'Open the rule in %s and delete it, or give the page a different address.', 'strata-site-audit' ), $plugin ), $url );
				} else {
					/* translators: %s: URL path. */
					$summary = sprintf( __( 'Delete this redirect from %s, because an earlier rule for the same address matches first.', 'strata-site-audit' ), $from );
					/* translators: %s: redirect plugin name. */
					$steps[] = self::step( sprintf( __( 'Open the rules in %s and delete this one, or merge it into the earlier rule.', 'strata-site-audit' ), $plugin ), $url );
				}
				break;
			case 'duplicate-redirect':
				$targets = array();
				foreach ( (array) ( $e['rules'] ?? array() ) as $rule ) {
					if ( is_array( $rule ) && '' !== self::str( $rule, 'to' ) ) {
						$targets[ self::str( $rule, 'to' ) ] = true;
					}
				}
				/* translators: 1: URL path, 2: list of targets the rules send it to. */
				$summary = sprintf( __( 'Keep one redirect for %1$s and delete the others, which send it to %2$s.', 'strata-site-audit' ), self::str( $e, 'from' ), wp_sprintf( '%l', array_keys( $targets ) ) );
				$steps[] = self::step( __( 'Decide which plugin should own this address, then delete the rule in the others.', 'strata-site-audit' ) );
				foreach ( (array) ( $e['rules'] ?? array() ) as $rule ) {
					if ( is_array( $rule ) ) {
						/* translators: %s: redirect plugin name. */
						$steps[] = self::step( sprintf( __( 'Rule in %s', 'strata-site-audit' ), self::source_label( self::str( $rule, 'source' ) ) ), self::edit_url( $rule ) );
					}
				}
				break;
			case 'http-link-on-https':
				/* translators: %s: URL. */
				$summary = sprintf( __( 'Change the link to %s so it starts with https://.', 'strata-site-audit' ), self::str( $e, 'url' ) );
				$steps[] = self::step( __( 'Edit the pages that use it and switch the address to https://, so browsers stop warning or blocking it.', 'strata-site-audit' ) );
				break;
			case 'links-unreadable':
				$summary = __( 'Let this server load your own pages, then scan again.', 'strata-site-audit' );
				$steps[] = self::step( __( 'If the site is password protected or behind a firewall, allow requests from this server to its own address.', 'strata-site-audit' ) );
				$steps[] = self::step( __( 'Run the scan again.', 'strata-site-audit' ) );
				break;
			case 'unused-template':
				if ( 'popup' === self::str( $e, 'type' ) ) {
					/* translators: %s: popup name. */
					$summary = sprintf( __( 'Move the unused popup "%s" to the trash.', 'strata-site-audit' ), self::str( $e, 'title' ) );
				} else {
					/* translators: %s: template name. */
					$summary = sprintf( __( 'Move the unused template "%s" to the trash.', 'strata-site-audit' ), self::str( $e, 'title' ) );
				}
				$fix     = self::fix_step( $f, __( 'Move it to the trash. You can undo this until WordPress empties the trash.', 'strata-site-audit' ) );
				$steps[] = self::step( __( 'Make sure nothing needs it.', 'strata-site-audit' ), $url );
				if ( null !== $fix ) {
					$steps[] = $fix;
				}
				break;
			case 'unused-global-color':
				/* translators: %s: color name. */
				$summary = sprintf( __( 'Delete the unused global color "%s".', 'strata-site-audit' ), self::str( $e, 'title' ) );
				$fix     = self::fix_step( $f, __( 'Remove it from the site settings.', 'strata-site-audit' ) );
				$steps[] = null !== $fix ? $fix : self::step( __( 'Open the Elementor site settings, go to Global Colors and delete it.', 'strata-site-audit' ) );
				break;
			case 'unused-global-font':
				/* translators: %s: font name. */
				$summary = sprintf( __( 'Delete the unused global font "%s".', 'strata-site-audit' ), self::str( $e, 'title' ) );
				$fix     = self::fix_step( $f, __( 'Remove it from the site settings.', 'strata-site-audit' ) );
				$steps[] = null !== $fix ? $fix : self::step( __( 'Open the Elementor site settings, go to Global Fonts and delete it.', 'strata-site-audit' ) );
				break;
			case 'orphan-template-reference':
				$summary = __( 'Edit the page that includes a template which no longer exists, and remove or replace that section.', 'strata-site-audit' );
				$steps[] = self::step( __( 'Open the page in the editor and delete the empty template section, or choose a template that exists.', 'strata-site-audit' ), $url );
				break;
			case 'theme-builder-condition-overlap':
				$summary = __( 'Change the display conditions of one of the two templates so they stop covering the same pages.', 'strata-site-audit' );
				$steps[] = self::step( __( 'Open the Theme Builder, edit the conditions on one template and keep the pages apart.', 'strata-site-audit' ) );
				break;
			case 'widget-from-inactive-plugin':
				/* translators: %s: widget name. */
				$summary = sprintf( __( 'Reactivate the plugin that provides the "%s" widget, or replace the widget.', 'strata-site-audit' ), self::str( $e, 'widget' ) );
				$steps[] = self::step( __( 'Activate the plugin again, or edit the pages under Where and swap in another widget.', 'strata-site-audit' ) );
				$fix     = self::named_fix_step( $f, 'remove-widget', __( 'Or, if you no longer need it, let Strata remove the widget from every page, template and popup that uses it. You see the list first, and you can undo it.', 'strata-site-audit' ) );
				if ( null !== $fix ) {
					$steps[] = $fix;
				}
				break;
			case 'leftover-shortcode':
				$tag = self::str( $e, 'tag' );
				/* translators: %s: shortcode name. */
				$summary = sprintf( __( 'Reactivate the plugin that provides [%s], or remove the shortcode from the pages that use it.', 'strata-site-audit' ), $tag );
				if ( '' !== self::str( $e, 'plugin' ) ) {
					/* translators: %s: plugin name. */
					$steps[] = self::step( sprintf( __( 'It was most likely added by %s.', 'strata-site-audit' ), self::str( $e, 'plugin' ) ) );
				}
				$steps[] = self::step( __( 'Open the pages under Where and delete the shortcode, or activate the plugin again if you still need it.', 'strata-site-audit' ) );
				if ( empty( $e['checked'] ) ) {
					$steps[] = self::step( __( 'Strata could not see it on a live page. Check one page before you remove it.', 'strata-site-audit' ) );
				}
				/* translators: %s: shortcode name. */
				$fix = self::alt( self::fix_step( $f, sprintf( __( 'Or let Strata remove it. Text between [%1$s] and [/%1$s] is kept.', 'strata-site-audit' ), $tag ) ) );
				if ( null !== $fix ) {
					$steps[] = $fix;
				}
				break;
			case 'draft-only-usage':
				$summary = __( 'Publish the content that uses this item, or delete the item if those drafts are abandoned.', 'strata-site-audit' );
				$steps[] = self::step( __( 'Open the draft content that uses it and publish it, or delete the item if those drafts are abandoned.', 'strata-site-audit' ) );
				break;
			case 'unused-reusable-block':
				/* translators: %s: pattern name. */
				$summary = sprintf( __( 'Delete the unused synced pattern "%s", or start using it.', 'strata-site-audit' ), self::str( $e, 'title' ) );
				$steps[] = self::step( __( 'Open it to confirm nothing needs it, then move it to the trash.', 'strata-site-audit' ), $url );
				break;
			case 'missing-block-type':
				/* translators: %s: block name. */
				$summary = sprintf( __( 'Reactivate the plugin that registers the block %s, or replace the block.', 'strata-site-audit' ), self::str( $e, 'name' ) );
				$steps[] = self::step( __( 'Activate the plugin again, or edit the content under Where and swap in another block.', 'strata-site-audit' ) );
				$fix     = self::named_fix_step( $f, 'remove-block', __( 'Or, if you no longer need it, let Strata remove the block from every post that uses it. You see the list first, and you can undo it.', 'strata-site-audit' ) );
				if ( null !== $fix ) {
					$steps[] = $fix;
				}
				break;
			case 'php-syntax-error':
				$summary = $line > 0
					/* translators: 1: code name, 2: line number. */
					? sprintf( __( 'Fix the PHP syntax error in "%1$s" at line %2$d.', 'strata-site-audit' ), $label, $line )
					/* translators: %s: code name. */
					: sprintf( __( 'Fix the PHP syntax error in "%s".', 'strata-site-audit' ), $label );
				$steps[] = self::step( __( 'Open the code and correct the error.', 'strata-site-audit' ), $url );
				if ( '' !== self::str( $e, 'message' ) ) {
					/* translators: %s: PHP error message. */
					$steps[] = self::step( sprintf( __( 'PHP reports: %s', 'strata-site-audit' ), self::str( $e, 'message' ) ) );
				}
				if ( ! empty( $e['older_php'] ) ) {
					/* translators: %s: PHP version the site runs, such as 8.1. */
					$steps[] = self::step( sprintf( __( 'This code was written for an older PHP version than this site runs (%s).', 'strata-site-audit' ), self::str( $e, 'php_running' ) ) );
				}
				break;
			case 'php-removed':
			case 'php-deprecated':
				$items = isset( $e['items'] ) && is_array( $e['items'] ) ? array_values( $e['items'] ) : array();
				if ( 'php-deprecated' === $f->rule ) {
					/* translators: %s: code name. */
					$summary = sprintf( __( 'Update the listed lines in "%s". They still work, but they fill the error log and a later PHP will remove them.', 'strata-site-audit' ), $label );
				} else {
					$running = PhpCompat::version_id( self::str( $e, 'php_running' ) );
					$applies = false;
					foreach ( $items as $item ) {
						if ( is_array( $item ) && PhpCompat::applies( (string) ( $item['php'] ?? '' ), $running ) ) {
							$applies = true;
							break;
						}
					}
					$summary = $applies
						/* translators: 1: line number, 2: code name, 3: PHP version the site runs. */
						? sprintf( __( 'Fix the code at line %1$d in "%2$s". It fails on the PHP version this site runs (%3$s) when it reaches that line.', 'strata-site-audit' ), $line, $label, self::str( $e, 'php_running' ) )
						/* translators: 1: line number, 2: code name, 3: PHP version the code breaks on. */
						: sprintf( __( 'Fix the code at line %1$d in "%2$s" before the site moves to PHP %3$s.', 'strata-site-audit' ), $line, $label, self::str( $e, 'php_from' ) );
				}
				$steps[] = self::step( __( 'Open the code and change each listed line.', 'strata-site-audit' ), $url );
				foreach ( $items as $item ) {
					if ( is_array( $item ) ) {
						$steps[] = self::step( self::compat_step( $item ) );
					}
				}
				$more = (int) $f->reach - count( $items );
				if ( $more > 0 ) {
					/* translators: %d: number of further lines. */
					$steps[] = self::step( sprintf( _n( 'And %d more line like this.', 'And %d more lines like these.', $more, 'strata-site-audit' ), $more ) );
				}
				if ( 'theme' === self::str( $e, 'source' ) && 0 === strpos( self::str( $e, 'unit_id' ), 'theme:parent/' ) ) {
					$steps[] = self::step( __( 'This file belongs to the theme. Update the theme. If no update fixes it, ask its author.', 'strata-site-audit' ) );
				}
				break;
			case 'risky-code':
				/* translators: %s: code name. */
				$summary = sprintf( __( 'Review the flagged code in "%s" and remove anything you do not recognize.', 'strata-site-audit' ), $label );
				$steps[] = self::step( __( 'Open the code and read the flagged lines.', 'strata-site-audit' ), $url );
				break;
			case 'deprecated-function':
				/* translators: %s: code name. */
				$summary = sprintf( __( 'Replace the deprecated WordPress functions in "%s".', 'strata-site-audit' ), $label );
				$steps[] = self::step( __( 'Look up each deprecated function in the WordPress developer reference and switch to its replacement before a future release removes it.', 'strata-site-audit' ), $url );
				break;
			case 'disabled-snippet':
				/* translators: %s: snippet name. */
				$summary = sprintf( __( 'Delete the inactive snippet "%s" if you no longer need it.', 'strata-site-audit' ), $label );
				$steps[] = self::step( __( 'Delete it in its own plugin, or leave it if you plan to turn it back on.', 'strata-site-audit' ), $url );
				break;
			case 'php-security':
				$running = self::str( $e, 'php_running' );
				$fixed   = self::str( $e, 'php_fixed' );
				if ( 'unsupported' === self::str( $e, 'php_state' ) ) {
					/* translators: %s: PHP version with the security fixes, such as 8.3.36. */
					$summary = sprintf( __( 'Move this site to PHP %s or later.', 'strata-site-audit' ), $fixed );
					/* translators: 1: PHP version the site runs, 2: advisory ids such as CVE-2026-109618. */
					$steps[] = self::step( sprintf( __( 'PHP %1$s no longer gets security fixes from PHP, so it stays open to %2$s.', 'strata-site-audit' ), $running, self::str( $e, 'advisory' ) ) );
					$steps[] = self::step( __( "Choose a newer PHP version in your host's control panel. Try it on a staging copy first: the Code scan lists code that a newer PHP breaks.", 'strata-site-audit' ) );
				} else {
					/* translators: %s: PHP version with the security fixes, such as 8.3.36. */
					$summary = sprintf( __( 'Have PHP on this site updated to %s or later.', 'strata-site-audit' ), $fixed );
					/* translators: 1: PHP version the site runs, 2: advisory ids such as CVE-2026-109618. */
					$steps[] = self::step( sprintf( __( 'PHP %1$s is older than the releases that fix %2$s.', 'strata-site-audit' ), $running, self::str( $e, 'advisory' ) ) );
					/* translators: %s: PHP version with the security fixes, such as 8.3.36. */
					$steps[] = self::step( sprintf( __( 'On managed hosting your host installs PHP updates. Ask them when %s reaches this site.', 'strata-site-audit' ), $fixed ) );
					$steps[] = self::step( __( 'If you run the server yourself, update the PHP packages and restart PHP.', 'strata-site-audit' ) );
				}
				$steps[] = self::step( __( 'Servers that use Ubuntu, Debian or Red Hat packages can have the fixes under an older version number. Ask your host or check your distribution\'s security notices before you ignore this.', 'strata-site-audit' ) );
				$steps[] = self::step( __( 'Scan again after the update. This finding goes away when the site runs a fixed version.', 'strata-site-audit' ) );
				break;
			case 'theme-file-modified-parent':
				/* translators: %s: theme file path. */
				$summary = sprintf( __( 'Move your edits to %s into a child theme.', 'strata-site-audit' ), self::str( $e, 'path' ) );
				$steps[] = self::step( __( 'Copy the file with your changes into a child theme, then reinstall the parent theme to restore the original.', 'strata-site-audit' ) );
				break;
			case 'duplicate-rule':
				/* translators: %s: CSS selector. */
				$summary = sprintf( __( 'Keep one copy of the CSS rule for %s and delete the others.', 'strata-site-audit' ), self::str( $e, 'selector' ) );
				$steps[] = self::step( __( 'Delete the repeated rule everywhere except one place.', 'strata-site-audit' ) );
				$steps   = array_merge( $steps, CodeBlockSteps::css_steps( $f ) );
				break;
			case 'overridden-declaration':
				/* translators: 1: CSS property, 2: selector. */
				$summary = sprintf( __( 'Delete the %1$s declaration for %2$s that an !important rule always overrides.', 'strata-site-audit' ), self::str( $e, 'property' ), self::str( $e, 'selector' ) );
				$steps[] = self::step( __( 'Delete the declaration in the source that sets it.', 'strata-site-audit' ) );
				$steps   = array_merge( $steps, CodeBlockSteps::css_steps( $f ) );
				break;
			case 'important-heavy':
				/* translators: %s: CSS source name. */
				$summary = sprintf( __( 'Replace the !important rules in "%s" with more specific selectors.', 'strata-site-audit' ), $label );
				$steps[] = self::step( __( 'Open it and replace !important with more specific selectors, one rule at a time.', 'strata-site-audit' ), $url );
				break;
			case 'dead-selector':
				/* translators: %s: CSS selector. */
				$summary = sprintf( __( 'Delete the selector %s if no page needs it.', 'strata-site-audit' ), self::str( $e, 'selector' ) );
				$steps[] = self::step( __( 'Check the pages and states that use it, then delete the selector if none do.', 'strata-site-audit' ) );
				$block   = CodeBlockSteps::removal( $e + array( 'source' => explode( ':', self::str( $e, 'unit_id' ), 2 )[0] ), false );
				if ( null !== $block ) {
					$steps[] = $block['step'];
				}
				break;
			case 'invalid-css':
				$summary = $line > 0
					/* translators: 1: CSS source name, 2: line number. */
					? sprintf( __( 'Fix the CSS error in "%1$s" at line %2$d.', 'strata-site-audit' ), $label, $line )
					/* translators: %s: CSS source name. */
					: sprintf( __( 'Fix the CSS error in "%s".', 'strata-site-audit' ), $label );
				$steps[] = self::step( __( 'Open the CSS and correct the rule the browser cannot parse.', 'strata-site-audit' ), $url );
				$block   = CodeBlockSteps::removal( $e, false );
				if ( null !== $block ) {
					/* translators: %s: "Delete lines 27-98" step. */
					$block['step']['text'] = sprintf( __( 'Or delete the whole rule. %s', 'strata-site-audit' ), $block['step']['text'] );
					$block['step']         = self::alt( $block['step'] );
					$steps[]               = $block['step'];
				}
				break;
			case 'scan-error':
				$key = self::str( $e, 'key' );
				if ( BuilderInventoryScanner::LIVE_NOTE === $key ) {
					// Nothing could not be read: the live check of the builder findings had no time.
					$summary = __( 'Scan Builder again.', 'strata-site-audit' );
					$steps[] = self::step( __( 'The next scan checks these findings on your live pages when it has the time for it.', 'strata-site-audit' ) );
					break;
				}
				$summary = __( 'Run the scan again, and ignore this if the error does not come back.', 'strata-site-audit' );
				if ( 0 === strpos( $key, LinksScanner::SITEMAP_NOTE ) ) {
					// A sitemap has no editor: the step opens the sitemap itself.
					$steps[] = self::step( __( 'Open the sitemap and check that it loads.', 'strata-site-audit' ), self::str( $e, 'url' ) );
					break;
				}
				$steps[] = self::step( __( 'Open the item and check that it loads in its editor.', 'strata-site-audit' ), $url );
				if ( self::$message_held ) {
					// EvidenceAccess held the message back: say so, or the finding reads as an error with no cause.
					// A note stored with no message has nothing held back, and gets no such step.
					$steps[] = self::step( __( 'The error message is not shown: it may quote code your account is not allowed to see.', 'strata-site-audit' ) );
				}
				break;
			case 'unused-addon-plugin':
				/* translators: %s: plugin name. */
				$summary = sprintf( __( 'Deactivate the add-on plugin "%s" if you do not use its other features.', 'strata-site-audit' ), self::str( $e, 'name' ) );
				$steps[] = self::step( __( 'Check its other features, such as theme parts, extensions and forms, before deactivating it.', 'strata-site-audit' ) );
				$steps[] = self::step( __( 'Try it on a staging copy first.', 'strata-site-audit' ) );
				break;
			case 'plugin-no-use-found':
				/* translators: %s: plugin name. */
				$summary = sprintf( __( 'Deactivate %s on a staging copy, check the site, then delete it if nothing breaks.', 'strata-site-audit' ), self::str( $e, 'name' ) );
				$steps[] = self::step( __( 'Check its settings for features Strata cannot see, such as emails, schedules or admin tools.', 'strata-site-audit' ) );
				$steps[] = self::step( __( 'When you are ready, deactivate it on the Plugins screen.', 'strata-site-audit' ), self::plugins_screen( $e ) );
				break;
			case 'inactive-plugin':
				/* translators: %s: plugin name. */
				$summary = sprintf( __( 'Delete %s from the Plugins screen if you will not turn it on again.', 'strata-site-audit' ), self::str( $e, 'name' ) );
				$steps[] = self::step( __( 'Its files stay on the server and still need updates while it is installed. Deleting it may also remove its settings.', 'strata-site-audit' ), self::plugins_screen( $e ) );
				break;
			case 'unread-media-css':
				$summary = __( 'Scan Media again so Strata can read all of it.', 'strata-site-audit' );
				$steps[] = self::step( __( 'If this notice stays, a stylesheet is larger than the 1 MB Strata reads, the plugin that holds it is off, or a page cannot be read. Until then, check by hand before you delete a media file.', 'strata-site-audit' ) );
				break;
			case 'unused-media':
				/* translators: %s: file name. */
				$summary  = sprintf( __( 'Move %s to the trash after checking nothing else uses it.', 'strata-site-audit' ), $label );
				$builders = UnreadBuilders::active();
				if ( array() !== $builders ) {
					// The trash is held back on this site (TrashMediaFixer is not offered): say why before anything else.
					/* translators: %s: file name. */
					$summary = sprintf( __( 'Check by hand whether %s is used before you delete it.', 'strata-site-audit' ), $label );
					$steps[] = self::step( UnreadBuilders::message( $builders ), $url );
					break;
				}
				$steps[] = self::step( __( 'Check that no other site, email or code links to it.', 'strata-site-audit' ), $url );
				$fix     = self::fix_step( $f, __( 'Move it to the trash. You can undo this until WordPress empties the trash.', 'strata-site-audit' ) );
				if ( null !== $fix ) {
					$steps[] = $fix;
				}
				break;
			case 'oversized-image':
				$wide  = max( (int) ( $e['width'] ?? 0 ), (int) ( $e['height'] ?? 0 ) ) > MediaScanner::MAX_PIXELS;
				$heavy = (int) ( $e['bytes'] ?? 0 ) > MediaScanner::MAX_BYTES;
				$dims  = (int) ( $e['width'] ?? 0 ) . ' × ' . (int) ( $e['height'] ?? 0 );
				$size  = size_format( (int) ( $e['bytes'] ?? 0 ), 1 );
				if ( $wide && $heavy ) {
					/* translators: 1: file name, 2: dimensions, 3: file size. */
					$summary = sprintf( __( 'Resize %1$s (%2$s) to about 2560 px on its longest side, compress it (%3$s) and upload it again.', 'strata-site-audit' ), $label, $dims, $size );
				} elseif ( $heavy ) {
					/* translators: 1: file name, 2: file size. */
					$summary = sprintf( __( 'Compress %1$s, which is %2$s, and upload it again.', 'strata-site-audit' ), $label, $size );
				} else {
					/* translators: 1: file name, 2: dimensions. */
					$summary = sprintf( __( 'Resize %1$s, which is %2$s, to about 2560 px on its longest side and upload it again.', 'strata-site-audit' ), $label, $dims );
				}
				$steps[] = self::step( __( 'Open the file, upload the resized version and update the pages that use it.', 'strata-site-audit' ), $url );
				// Pro adds the resize fixer; its size comes from the Pro settings.
				/**
				 * Filters whether the resize is offered for an oversized image. Pro answers from the size and
				 * type the scan recorded and its own settings, so a screen never shows a fix that would only
				 * refuse (an image that is heavy but not wide while no compression is set, a type it leaves alone).
				 *
				 * @param bool                $offered  Whether the step is shown.
				 * @param array<string,mixed> $evidence Evidence of the finding: attachment_id, width, height, bytes.
				 */
				if ( in_array( 'resize-image', Plugin::container()->get( 'fixes' )->types(), true ) && apply_filters( 'strata_resize_offered', true, $e ) ) {
					$max     = (int) Plugin::container()->get( 'settings' )->get( 'image_max_px' );
					$max     = $max > 0 ? $max : MediaScanner::MAX_PIXELS;
					$steps[] = array(
						'alt'    => true,
						/* translators: %d: longest side in pixels. */
						'text'   => sprintf( __( 'Or let Strata save a copy %d px on its longest side, the way WordPress scales big uploads. Places that show the image through WordPress, such as featured images, galleries and page builder widgets, get the copy; an image address typed into a post keeps loading the original. The original file stays, and Undo puts it back.', 'strata-site-audit' ), $max ),
						'action' => array(
							'fixer' => 'resize-image',
							/* translators: %d: longest side in pixels. */
							'label' => sprintf( __( 'Resize to %d px', 'strata-site-audit' ), $max ),
						),
					);
				}
				break;
			case 'missing-alt':
				/* translators: %s: file name. */
				$summary = sprintf( __( 'Add alt text to %s.', 'strata-site-audit' ), $label );
				// A run that stopped saved the text and left pages (the mark on the image, one meta read that a
				// list has loaded for all its rows in prime()): the step then finishes with the saved text and
				// asks for none.
				$left = 'set-alt-text' === $f->fix_type ? \Strata\Fixes\Fixers\SetAltTextFixer::left( (int) ( $e['attachment_id'] ?? 0 ) ) : 0;
				if ( $left > 0 ) {
					/* translators: %s: file name. */
					$summary = sprintf( __( 'Finish adding alt text to %s.', 'strata-site-audit' ), $label );
				}
				$fix = self::fix_step(
					$f,
					$left > 0
						/* translators: %d: number of pages. */
						? sprintf( _n( '%d page still shows the image without it.', '%d pages still show the image without it.', $left, 'strata-site-audit' ), $left )
						: __( 'Describe what the image shows, in up to 250 characters.', 'strata-site-audit' )
				);
				if ( null !== $fix && $left > 0 ) {
					$fix['action']['label'] = __( 'Finish adding alt text', 'strata-site-audit' );
					$fix['action']['input'] = false;
				}
				$steps[] = null !== $fix ? $fix : self::step( __( 'Describe what the image shows in its media library entry.', 'strata-site-audit' ), $url );
				break;
			case 'duplicate-media':
				$kept = (array) ( $e['keep'] ?? array() );
				$name = '' !== $label ? $label : wp_basename( self::str( $kept, 'file' ) );
				/* translators: %s: file name. */
				$summary = sprintf( __( 'Merge the duplicate copies of %s into one.', 'strata-site-audit' ), $name );
				$steps[] = self::step( __( 'Point every use at one copy.', 'strata-site-audit' ) );
				$fix     = self::fix_step( $f, 'merge-and-trash' === $f->fix_type ? __( 'Let Strata point every use at the kept copy and move the extra copies to the trash.', 'strata-site-audit' ) : __( 'Let Strata merge them for you.', 'strata-site-audit' ) );
				if ( null !== $fix ) {
					$steps[] = $fix;
				}
				break;
			case 'search-engines-discouraged':
				$summary = __( 'Let search engines list the site, unless it is a staging copy.', 'strata-site-audit' );
				$steps[] = self::step( __( 'In Settings > Reading, clear "Discourage search engines from indexing this site" and save.', 'strata-site-audit' ), $url );
				$steps[] = self::step( __( 'If this is a staging site, ignore this finding. It stays ignored on later scans.', 'strata-site-audit' ) );
				break;
			case 'page-noindex':
				if ( 'home' === self::str( $e, 'key' ) ) {
					$summary = __( 'Let search engines list your home page.', 'strata-site-audit' );
					$steps[] = self::step( __( "Open the home page in the editor and allow search engines to index it in your SEO plugin's settings for the page.", 'strata-site-audit' ) );
				} else {
					$summary = __( 'Check that these pages are meant to be hidden from search engines.', 'strata-site-audit' );
					$steps[] = self::step( __( 'Thank-you and landing pages are often hidden on purpose. For any other page, allow indexing in its SEO settings.', 'strata-site-audit' ) );
				}
				break;
			case 'canonical-other-host':
				/* translators: %s: the other site's host name. */
				$summary = sprintf( __( 'Make these pages name this site as their main address, not %s.', 'strata-site-audit' ), self::str( $e, 'host' ) );
				$steps[] = self::step( __( "Check your SEO plugin's settings for an address left over from another site, such as a staging copy, and change it to this site's address.", 'strata-site-audit' ) );
				break;
			case 'title-missing':
				$summary = __( 'Give these pages a title.', 'strata-site-audit' );
				$steps[] = self::step( __( 'Most themes print the title for you. If yours does not, ask the theme author, or set a title for each page in your SEO plugin.', 'strata-site-audit' ) );
				break;
			case 'title-duplicate':
				$summary = __( 'Give each of these pages its own title.', 'strata-site-audit' );
				$steps[] = self::step( __( 'Edit each page and change its title, or its SEO title, so search results tell them apart.', 'strata-site-audit' ) );
				break;
			case 'link-no-text':
			case 'button-no-text':
			case 'field-no-label':
				$summary = array(
					'link-no-text'   => __( 'Give this link a name screen readers can announce.', 'strata-site-audit' ),
					'button-no-text' => __( 'Give this button a name screen readers can announce.', 'strata-site-audit' ),
					'field-no-label' => __( 'Add a label to this form field.', 'strata-site-audit' ),
				)[ $f->rule ];
				if ( (int) ( $e['template_id'] ?? 0 ) > 0 ) {
					$steps[] = self::step( __( 'Open the template in Elementor and add text or an ARIA label to the widget.', 'strata-site-audit' ), $url );
				} elseif ( 'field-no-label' === $f->rule ) {
					$steps[] = self::step( __( 'Edit the form and give the field a visible label.', 'strata-site-audit' ) );
				} else {
					$steps[] = self::step( __( 'Edit the theme template or block that prints it and add text, an aria-label or a title.', 'strata-site-audit' ) );
				}
				break;
			case 'html-lang-missing':
				$summary = __( 'Make your theme say the site language on the html tag.', 'strata-site-audit' );
				$steps[] = self::step( __( "The theme's header should print language_attributes() inside the html tag. Ask the theme author, or fix it in a child theme.", 'strata-site-audit' ) );
				break;
			default:
				$summary = '' !== self::str( $e, 'explanation' ) ? self::str( $e, 'explanation' ) : $f->title;
				$steps[] = self::step( __( 'Open the details, decide whether this needs changing, and ignore it if it does not.', 'strata-site-audit' ), $url );
		}
		return array(
			'summary' => $summary,
			'steps'   => $steps,
		);
	}
}
