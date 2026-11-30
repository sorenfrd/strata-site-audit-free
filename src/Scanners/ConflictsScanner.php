<?php
/**
 * Conflicts between code sources.
 *
 * @package Strata
 */

namespace Strata\Scanners;

defined( 'ABSPATH' ) || exit;

use Strata\Analysis\SignatureMatcher;
use Strata\Analysis\SourceRank;
use Strata\Contracts\Scanner;
use Strata\Domain\Asset;
use Strata\Domain\Finding;
use Strata\Domain\PhpFacts;
use Strata\Domain\ScanContext;
use Strata\Domain\WorkItem;

/**
 * Finds code that competes, duplicates or cancels other code, across every source.
 */
class ConflictsScanner implements Scanner {
	const ID = 'conflicts';

	/**
	 * PHP load order: snippet plugins run first, then builder code, then the child theme, then the parent theme.
	 * At equal priority, a callback added later runs later and its return value wins.
	 */
	const PHP_RANK = array(
		'code-snippets'         => 0,
		'wpcode'                => 0,
		'simple-css-js'         => 0,
		'elementor-custom-code' => 1,
		'astra-hooks'           => 1,
		'theme:child'           => 2,
		'theme:parent'          => 3,
	);

	/**
	 * Root files of a theme that WordPress finds with locate_template(). Core builds a suffixed name
	 * (`page-about.php`) only for archive, author, category, tag, taxonomy, page, single and embed
	 * (template.php get_*_template) and for header, footer and sidebar (general-template.php get_header,
	 * get_footer, get_sidebar). index, 404, date, home, front-page, privacy-policy, search, singular and
	 * attachment are looked up by the bare name only, and so is the search form, so `search-x.php` is a file
	 * that theme code includes, not a template.
	 *
	 * `comments.php` is not found with locate_template(), but the same way round: comments_template()
	 * (comment-template.php) requires the child theme's file when it exists and the parent's only otherwise.
	 *
	 * Two more kinds of file are found with locate_template() and have no fixed name, so they are not in this
	 * pattern: see attachment_templates() and parent_page_templates().
	 *
	 * Read in WordPress 7.1.2, the copy of the local test site.
	 */
	const LOCATED_TEMPLATE = '/^(?:(?:archive|author|category|tag|taxonomy|page|single|embed|header|footer|sidebar)(?:-[^\/]+)?|index|404|date|home|front-page|privacy-policy|search|singular|attachment|searchform|comments)\.php$/';

	/** @var SignatureMatcher */
	private $signatures;
	/** @var string[] */
	private $replacing;
	/**
	 * Option that says a scan of this site has built the keys of library findings with every version of a unit
	 * listed (LIBRARY_KEYS). Until it is set, a finding whose key grew by a source is the finding the scans
	 * before reported under a shorter key, and its ignore follows it; once it is set, such a finding is new.
	 */
	const LIBRARY_KEYS_OPTION = 'strata_library_keys';
	const LIBRARY_KEYS        = 2;

	/**
	 * The parent theme files of this scan that took part in conflicts until comments.php, the attachment
	 * templates and the page templates joined the files a child theme replaces, by unit key. A finding of three
	 * or more copies named such a file in its key, so its marks are carried to the shorter key (carry_marks()).
	 *
	 * @var array<string,Asset>
	 */
	private $replaced = array();
	/**
	 * The enabled units as they were judged before that change: the units of this scan plus $replaced, in
	 * scan order. Only duplicate_libraries() needs the order.
	 *
	 * @var Asset[]
	 */
	private $enabled_before = array();

	/**
	 * @param SignatureMatcher $signatures        Signature matcher.
	 * @param string[]         $replacing_filters Filters whose callbacks replace their input.
	 */
	public function __construct( SignatureMatcher $signatures, array $replacing_filters ) {
		$this->signatures = $signatures;
		$this->replacing  = $replacing_filters;
	}

	/**
	 * Scanner id.
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * Modules this one reads from.
	 *
	 * @return string[]
	 */
	public function requires(): array {
		return \Strata\Engine\ModuleCatalog::requires( self::ID );
	}

	/**
	 * No per-item work.
	 *
	 * @param ScanContext $ctx Context.
	 * @return iterable<array<string,mixed>>
	 */
	public function discover( ScanContext $ctx ): iterable {
		return array();
	}

	/**
	 * Unused.
	 *
	 * @param WorkItem    $item Item.
	 * @param ScanContext $ctx  Context.
	 */
	public function process( WorkItem $item, ScanContext $ctx ): void {
	}

	/**
	 * All conflict rules.
	 *
	 * @param ScanContext $ctx Context.
	 */
	public function finalize( ScanContext $ctx ): void {
		$units                = $ctx->assets()->code_unit_assets( $ctx->scan_id() );
		$all                  = $this->loaded_together( $units );
		$is_on                = static function ( Asset $u ) {
			return ! empty( $u->meta['enabled'] );
		};
		$enabled              = array_values( array_filter( $all, $is_on ) );
		$kept                 = array_fill_keys( array_column( $all, 'key' ), true );
		$replaced             = $this->replaced;
		$this->enabled_before = array_values(
			array_filter(
				$units,
				static function ( Asset $u ) use ( $kept, $replaced, $is_on ) {
					return $is_on( $u ) && ( isset( $kept[ $u->key ] ) || isset( $replaced[ $u->key ] ) );
				}
			)
		);
		$this->competing_hooks( $ctx, $enabled );
		$this->removed_hooks( $ctx, $enabled );
		$this->duplicate_definitions( $ctx, $all );
		$this->duplicate_tracking( $ctx, $enabled );
		$this->duplicate_libraries( $ctx, $enabled );
		$this->redundant( $ctx, $enabled );
		$this->css_fights( $ctx );
		$this->enqueue_fights( $ctx, $enabled );
	}

	/**
	 * The units without any parent theme file that a child theme file replaces. WordPress finds the files of
	 * its template hierarchy (and header.php, footer.php, sidebar.php) with locate_template(), which takes the
	 * child theme's file when it has one and the parent's only otherwise, so the parent's copy never runs.
	 * The same holds for comments.php, for the templates of a kind of attachment and for a page template of
	 * the same path in both themes. functions.php is loaded from both themes, and any other file is only
	 * loaded when the theme's own code includes it, so those stay.
	 *
	 * @param Asset[] $units Units.
	 * @return Asset[]
	 */
	private function loaded_together( array $units ): array {
		$this->replaced = array();
		$child          = array();
		foreach ( $units as $u ) {
			if ( 0 === strpos( $u->key, 'theme:child/' ) ) {
				$child[ substr( $u->key, 12 ) ] = true;
			}
		}
		if ( array() === $child ) {
			return $units;
		}
		$named = null; // Read only when a file in both themes has no fixed template name.
		return array_values(
			array_filter(
				$units,
				function ( Asset $u ) use ( $child, &$named ) {
					if ( 0 !== strpos( $u->key, 'theme:parent/' ) ) {
						return true;
					}
					$rel = substr( $u->key, 13 );
					if ( ! isset( $child[ $rel ] ) ) {
						return true;
					}
					if ( 'comments.php' !== $rel && 1 === preg_match( self::LOCATED_TEMPLATE, $rel ) ) {
						return false; // Replaced from the start: no key ever named it.
					}
					if ( 'comments.php' !== $rel ) {
						if ( null === $named ) {
							$named = array_fill_keys( array_merge( self::attachment_templates(), $this->parent_page_templates() ), true );
						}
						if ( ! isset( $named[ $rel ] ) ) {
							return true;
						}
					}
					$this->replaced[ $u->key ] = $u;
					return false;
				}
			)
		);
	}

	/**
	 * Carries what a person decided about a finding (ignored, or intentional with its reason) from the key it
	 * had while a parent file in $replaced was one of its copies to the key it has now. The old key is this
	 * key plus those files, because the rule listed every copy. With no such file nothing is asked. The move
	 * happens once and never replaces a mark on the new key (FindingRepository::move_marks()).
	 *
	 * @param ScanContext $ctx          Context.
	 * @param Finding     $finding      The finding about to be reported.
	 * @param string      $prefix       Its key up to the unit ids, without the bar.
	 * @param string[]    $unit_keys    The unit keys in its key.
	 * @param callable    $holds        fn( Asset ): bool, whether a unit holds the fact the finding is about.
	 * @param bool        $enabled_only Whether the rule only looks at enabled units.
	 */
	private function carry_marks( ScanContext $ctx, Finding $finding, string $prefix, array $unit_keys, callable $holds, bool $enabled_only ): void {
		$before = $unit_keys;
		foreach ( $this->replaced as $key => $unit ) {
			if ( ( ! $enabled_only || ! empty( $unit->meta['enabled'] ) ) && $holds( $unit ) ) {
				$before[] = (string) $key;
			}
		}
		if ( count( $before ) > count( $unit_keys ) ) {
			$ctx->findings()->move_marks( sha1( $finding->rule . '|' . $prefix . '|' . $this->ids( $before ) ), $finding->fingerprint() );
		}
	}

	/**
	 * The root file names WordPress looks for when it shows an attachment: for the type `image/jpeg` they are
	 * `image-jpeg.php`, `jpeg.php` and `image.php` (template.php get_attachment_template(), which hands them to
	 * locate_template() through get_query_template()). The types are the ones WordPress knows a file can have
	 * (wp_get_mime_types()), so a name no file type gives, such as `image-helpers.php`, stays a file that
	 * theme code includes.
	 *
	 * @return string[]
	 */
	private static function attachment_templates(): array {
		$names = array();
		foreach ( array_unique( array_map( 'strval', array_values( (array) wp_get_mime_types() ) ) ) as $mime ) {
			$parts = explode( '/', $mime, 2 );
			if ( '' === $parts[0] ) {
				continue;
			}
			$names[] = $parts[0] . '.php';
			if ( isset( $parts[1] ) && '' !== $parts[1] ) {
				$names[] = $parts[0] . '-' . $parts[1] . '.php';
				$names[] = $parts[1] . '.php';
			}
		}
		return array_values( array_unique( $names ) );
	}

	/**
	 * The files of the parent theme that are page templates: the ones with a `Template Name` header, by their
	 * path in the theme (WP_Theme::get_post_templates()). A post names its template by that path, and
	 * get_page_template() and get_single_template() (template.php) look the path up with locate_template()
	 * before any other name, so a child theme file of the same path is the one WordPress loads.
	 *
	 * @return string[]
	 */
	protected function parent_page_templates(): array {
		$files = array();
		foreach ( (array) wp_get_theme( get_template() )->get_post_templates() as $templates ) {
			foreach ( array_keys( (array) $templates ) as $file ) {
				$files[] = (string) $file;
			}
		}
		return array_values( array_unique( $files ) );
	}

	/**
	 * Replacing filters hooked from more than one unit.
	 *
	 * @param ScanContext $ctx   Context.
	 * @param Asset[]     $units Units.
	 */
	private function competing_hooks( ScanContext $ctx, array $units ): void {
		$by_hook = array();
		foreach ( $units as $u ) {
			foreach ( $this->facts( $u )->hooks_added as $h ) {
				if ( in_array( $h['hook'], $this->replacing, true ) ) {
					$by_hook[ $h['hook'] ][ $u->key ] = array( $u, $h );
				}
			}
		}
		foreach ( $this->request_groups( $by_hook, array( $this, 'first_of' ) ) as list( $hook, $entries ) ) {
			$returns = array_map(
				static function ( $e ) {
					return $e[1]['returns'];
				},
				$entries
			);
			if ( ! in_array( null, $returns, true ) && 1 === count( array_unique( $returns ) ) ) {
				continue; // They all return the same value, so nothing competes; redundant-snippet covers the duplication.
			}
			$sorted = array_values( $entries );
			usort(
				$sorted,
				function ( $a, $b ) {
					return array( (int) $a[1]['priority'], $this->rank( $a[0] ) ) <=> array( (int) $b[1]['priority'], $this->rank( $b[0] ) );
				}
			);
			$winner  = end( $sorted );
			$sides   = array_map(
				function ( $e ) {
					return $this->side( $e[0], (int) $e[1]['line'], sprintf( 'priority %d%s', (int) $e[1]['priority'], null !== $e[1]['returns'] ? ', returns ' . $e[1]['returns'] : '' ), $e[1] );
				},
				$sorted
			);
			$finding = new Finding(
				self::ID,
				'same-hook-competing',
				'warning',
				/* translators: %s: filter name. */
				sprintf( __( 'Several sources set the %s filter; only one result is used', 'strata-site-audit' ), $hook ),
				array(
					'key'         => 'hook:' . $hook . '|' . $this->ids( array_keys( $entries ) ),
					'hook'        => $hook,
					'sides'       => $sides,
					'winner'      => $winner[0]->key,
					/* translators: 1: winning source, 2: priority. */
					'explanation' => sprintf( __( '%1$s runs last (priority %2$d), so its value replaces the others.', 'strata-site-audit' ), $winner[0]->label, (int) $winner[1]['priority'] ),
				),
				(int) $winner[0]->id,
				null,
				count( $entries )
			);
			$this->carry_marks(
				$ctx,
				$finding,
				'hook:' . $hook,
				array_map( 'strval', array_keys( $entries ) ),
				function ( Asset $u ) use ( $hook ) {
					return in_array( $hook, array_column( $this->facts( $u )->hooks_added, 'hook' ), true );
				},
				true
			);
			$ctx->report( $finding );
		}
	}

	/**
	 * Callbacks added in one unit and removed in another.
	 *
	 * @param ScanContext $ctx   Context.
	 * @param Asset[]     $units Units.
	 */
	private function removed_hooks( ScanContext $ctx, array $units ): void {
		foreach ( $units as $remover ) {
			foreach ( $this->facts( $remover )->hooks_removed as $r ) {
				// A callback Strata could not name is recorded by its line ("dynamic@12", "closure@12"): the same
				// line number in another unit is another callback.
				if ( 1 === preg_match( '/^(dynamic|closure)@/i', (string) $r['callback'] ) ) {
					continue;
				}
				foreach ( $units as $adder ) {
					if ( $adder->key === $remover->key || ! $this->can_load_together( $adder, $remover ) ) {
						continue;
					}
					foreach ( $this->facts( $adder )->hooks_added as $a ) {
						if ( $a['hook'] !== $r['hook'] || strtolower( (string) $a['callback'] ) !== strtolower( (string) $r['callback'] ) ) {
							continue;
						}
						$same_priority = (int) $a['priority'] === (int) $r['priority'];
						$ctx->report(
							new Finding(
								self::ID,
								'hook-removed-elsewhere',
								'warning',
								/* translators: 1: callback, 2: hook. */
								sprintf( __( '%1$s is added to %2$s in one place and removed in another', 'strata-site-audit' ), $a['callback'], $a['hook'] ),
								array(
									'key'           => 'remove:' . $a['hook'] . ':' . $a['callback'] . '|' . $this->ids( array( $adder->key, $remover->key ) ),
									'hook'          => $a['hook'],
									'callback'      => $a['callback'],
									'sides'         => array( $this->side( $adder, (int) $a['line'], 'adds', $a ), $this->side( $remover, (int) $r['line'], 'removes', $r ) ),
									'same_priority' => $same_priority,
									'explanation'   => $same_priority
										? __( 'The removal matches, so the added callback may never run, depending on load order.', 'strata-site-audit' )
										: __( 'The priorities differ, so the removal silently does nothing.', 'strata-site-audit' ),
								),
								(int) $remover->id
							)
						);
					}
				}
			}
		}
	}

	/**
	 * Functions, classes, constants or shortcodes defined twice.
	 *
	 * @param ScanContext $ctx   Context.
	 * @param Asset[]     $units All units, enabled or not.
	 */
	private function duplicate_definitions( ScanContext $ctx, array $units ): void {
		$kinds = array(
			'functions'  => 'function',
			'classes'    => 'class',
			'constants'  => 'constant',
			'shortcodes' => 'shortcode',
		);
		foreach ( $kinds as $prop => $label ) {
			$defs = array();
			foreach ( $units as $u ) {
				foreach ( $this->facts( $u )->$prop as $d ) {
					$name = 'shortcodes' === $prop ? (string) $d['tag'] : (string) $d['name'];
					$key  = 'constants' === $prop ? $name : strtolower( $name );
					if ( ! isset( $defs[ $key ][ $u->key ] ) ) {
						$defs[ $key ][ $u->key ] = array( $u, $d, $name );
					}
				}
			}
			foreach ( $this->request_groups( $defs, array( $this, 'first_of' ) ) as list( , $entries ) ) {
				$list          = array_values( $entries );
				$enabled_count = count(
					array_filter(
						$list,
						static function ( $e ) {
							return ! empty( $e[0]->meta['enabled'] );
						}
					)
				);
				$name          = $list[0][2];
				$fn            = in_array( $prop, array( 'functions', 'classes' ), true );
				$keep          = null;
				$case          = 'inactive';
				if ( $enabled_count > 1 ) {
					list( $case, $keep ) = $fn ? $this->definition_case( $list ) : array( 'plain', null );
				}
				$unsure = in_array( $case, array( 'tie', 'all-guarded' ), true );
				if ( 'inactive' === $case ) {
					$severity    = 'info';
					$explanation = __( 'One copy is inactive. Turning it back on would clash.', 'strata-site-audit' );
				} elseif ( 'duplicate' === $case ) {
					$severity    = 'critical';
					$explanation = __( 'Declaring the same function or class twice is a fatal error the moment both load.', 'strata-site-audit' );
				} elseif ( 'fatal' === $case ) {
					$severity    = 'critical';
					$explanation = __( 'A guarded copy loads first, so the copy without a guard declares the same name again when it loads, and the site stops.', 'strata-site-audit' );
				} elseif ( 'harmless' === $case ) {
					$severity    = 'notice';
					$explanation = __( 'The copy without a guard loads first, so the guarded copies are skipped.', 'strata-site-audit' );
				} elseif ( 'guarded-first' === $case ) {
					$severity    = 'notice';
					$explanation = __( 'All copies are guarded, so the first one to load runs and the others are skipped.', 'strata-site-audit' );
				} elseif ( 'tie' === $case ) {
					$severity    = 'warning';
					$explanation = __( 'If the guarded copy loads second, it is skipped. If it loads first, the other copy causes a fatal error.', 'strata-site-audit' );
				} elseif ( 'all-guarded' === $case ) {
					$severity    = 'notice';
					$explanation = __( 'All copies are guarded, so the first one to load runs and the others are skipped.', 'strata-site-audit' );
				} else {
					// A guard only softens the clash on a copy that runs: a disabled copy defines nothing.
					$any_guarded = false;
					foreach ( $list as $e ) {
						if ( ! empty( $e[1]['guarded'] ) && ! empty( $e[0]->meta['enabled'] ) ) {
							$any_guarded = true;
						}
					}
					$severity    = $any_guarded ? 'notice' : 'warning';
					$explanation = 'shortcodes' === $prop
						? __( 'The last definition to load wins and replaces the others.', 'strata-site-audit' )
						: __( 'The first definition wins and the other is skipped or ignored.', 'strata-site-audit' );
				}
				$members = array_map(
					static function ( $e ) {
						return $e[0];
					},
					$list
				);
				// A notice that keeps the copy that runs offers no button: the other copies are skipped and may stay.
				$disable = in_array( $case, array( 'inactive', 'tie', 'all-guarded', 'harmless', 'guarded-first' ), true ) ? null : $this->disable_target( $members );
				$finding = new Finding(
					self::ID,
					'duplicate-definition',
					$severity,
					/* translators: 1: kind, 2: name. */
					sprintf( __( 'The %1$s %2$s is defined in more than one place', 'strata-site-audit' ), $label, $name ),
					array(
						'key'         => $label . ':' . strtolower( $name ) . '|' . $this->ids( array_keys( $entries ) ),
						'kind'        => $label,
						'name'        => $name,
						'sides'       => array_map(
							function ( $e ) use ( $unsure ) {
								// With no copy to keep there is no line range to offer for deleting either.
								return $this->side( $e[0], (int) $e[1]['line'], ! empty( $e[1]['guarded'] ) ? 'guarded' : 'unguarded', $unsure ? array() : $e[1] );
							},
							$list
						),
						'disable'     => null === $disable ? null : $disable->key,
						'explanation' => $explanation,
					) + ( $unsure ? array( 'load_order' => 'unknown' ) : array() ) + ( null === $keep ? array() : array( 'keep' => $keep ) ),
					null === $disable ? (int) $list[0][0]->id : (int) $disable->id,
					null === $disable ? null : 'disable-snippet',
					count( $entries )
				);
				$group = 'constants' === $prop ? $name : strtolower( $name );
				$this->carry_marks(
					$ctx,
					$finding,
					$label . ':' . strtolower( $name ),
					array_map( 'strval', array_keys( $entries ) ),
					function ( Asset $u ) use ( $prop, $group ) {
						foreach ( $this->facts( $u )->$prop as $d ) {
							$own = 'shortcodes' === $prop ? (string) $d['tag'] : (string) $d['name'];
							if ( ( 'constants' === $prop ? $own : strtolower( $own ) ) === $group ) {
								return true;
							}
						}
						return false;
					},
					false
				);
				$ctx->report( $finding );
			}
		}
	}

	/**
	 * How a duplicate function or class stands, judged over the enabled copies by when each unit runs (see
	 * load_rank(); a unit whose time is not known makes every comparison with it a tie):
	 * - `duplicate`: two or more enabled copies without a guard (function_exists, class_exists), whatever else
	 *   is guarded; a redeclare error.
	 * - `fatal`: one copy without a guard that surely loads after a guarded copy, which has already defined the name.
	 * - `harmless`: one copy without a guard that surely loads before every guarded copy, so those are skipped.
	 * - `tie`: one copy without a guard that may load before or after a guarded one, so the outcome is not known.
	 * - `guarded-first`: every enabled copy has a guard and one surely loads first, so it runs.
	 * - `all-guarded`: every enabled copy has a guard and the first to load is not known.
	 * The second element is the unit key of the copy that runs, for `harmless` and `guarded-first`.
	 *
	 * @param array<int,array{0:Asset,1:array<string,mixed>,2:string}> $copies Copies: unit, definition, name.
	 * @return array{0:string,1:?string}
	 */
	private function definition_case( array $copies ): array {
		$unguarded = array();
		$guarded   = array();
		foreach ( $copies as $e ) {
			if ( empty( $e[0]->meta['enabled'] ) ) {
				continue;
			}
			if ( empty( $e[1]['guarded'] ) ) {
				$unguarded[] = $e[0];
			} else {
				$guarded[] = $e[0];
			}
		}
		if ( count( $unguarded ) > 1 ) {
			return array( 'duplicate', null );
		}
		if ( array() === $unguarded ) {
			$first = $this->surely_first( $guarded );
			return null === $first ? array( 'all-guarded', null ) : array( 'guarded-first', $first->key );
		}
		$mine = $this->load_rank( $unguarded[0] );
		$tie  = false;
		foreach ( $guarded as $g ) {
			$theirs = $this->load_rank( $g );
			if ( null === $mine || null === $theirs || $theirs === $mine ) {
				$tie = true;
			} elseif ( $theirs < $mine ) {
				return array( 'fatal', null );
			}
		}
		return $tie ? array( 'tie', null ) : array( 'harmless', $unguarded[0]->key );
	}

	/**
	 * When a unit runs, as a rank (lower is earlier), only where that is certain: Code Snippets PHP snippets
	 * of the global, admin and front-end scopes and WPCode PHP snippets at everywhere, admin_only and
	 * frontend_only all run on plugins_loaded (rank 0, so two of them tie, and so does one of each plugin: only
	 * WPCode's priority 5 was read, not Code Snippets'); then the child theme's functions.php (1), then the
	 * parent theme's (2). Any other unit is null, the order is not known: Astra hooks run at render time,
	 * WPCode at other locations and Elementor code run later or elsewhere, and a theme file other than
	 * functions.php may be a template (not loaded at all) or be included by functions.php (indistinguishable
	 * here). An unknown source is null too.
	 *
	 * @param Asset $u Unit.
	 */
	private function load_rank( Asset $u ): ?int {
		$source   = (string) ( $u->meta['source'] ?? $u->source );
		$location = (string) ( $u->meta['location'] ?? '' );
		if ( 'code-snippets' === $source && in_array( $location, array( 'global', 'admin', 'front-end' ), true ) ) {
			return 0;
		}
		if ( 'wpcode' === $source && in_array( $location, array( 'everywhere', 'admin_only', 'frontend_only' ), true ) ) {
			return 0;
		}
		if ( 'theme:child/functions.php' === $u->key ) {
			return 1;
		}
		return 'theme:parent/functions.php' === $u->key ? 2 : null;
	}

	/**
	 * The one unit that surely loads before all the others, or null when the order is not known.
	 *
	 * @param Asset[] $units Units.
	 */
	private function surely_first( array $units ): ?Asset {
		$best = null;
		$rank = null;
		$tied = false;
		foreach ( $units as $u ) {
			$r = $this->load_rank( $u );
			if ( null === $r ) {
				return null;
			}
			if ( null === $rank || $r < $rank ) {
				$best = $u;
				$rank = $r;
				$tied = false;
			} elseif ( $r === $rank ) {
				$tied = true;
			}
		}
		return $tied ? null : $best;
	}

	/**
	 * The source and location of a unit, as SourceRank reads them.
	 *
	 * @param Asset $u Unit.
	 * @return array<string,bool|string>
	 */
	private function rank_row( Asset $u ): array {
		return array(
			'source'   => (string) ( $u->meta['source'] ?? $u->source ),
			'location' => (string) ( $u->meta['location'] ?? '' ),
			'enabled'  => ! empty( $u->meta['enabled'] ),
		);
	}

	/**
	 * Same tracking id loaded from several places.
	 *
	 * @param ScanContext $ctx   Context.
	 * @param Asset[]     $units Units.
	 */
	private function duplicate_tracking( ScanContext $ctx, array $units ): void {
		$by = array();
		foreach ( $units as $u ) {
			foreach ( (array) ( $u->meta['tracking'] ?? array() ) as $t ) {
				$by[ $t['vendor'] . ':' . $t['id'] ][ $u->key ] = array( $u, $t );
			}
		}
		foreach ( $by as $key => $list ) {
			if ( count( $list ) < 2 ) {
				continue;
			}
			list( $vendor, $id ) = explode( ':', $key, 2 );
			$ctx->report(
				new Finding(
					self::ID,
					'duplicate-tracking',
					'warning',
					/* translators: %s: tracking id. */
					sprintf( __( 'Tracking tag %s is loaded more than once, which double-counts visits', 'strata-site-audit' ), $id ),
					array(
						'key'         => 'tracking:' . $key,
						'vendor'      => $vendor,
						'id'          => $id,
						'sides'       => array_map(
							function ( $e ) {
								return $this->side( $e[0], (int) ( $e[1]['start_line'] ?? 0 ), '', $e[1] );
							},
							array_values( $list )
						),
						'explanation' => __( 'The same tag fires more than once per visit, so visits are counted twice.', 'strata-site-audit' ),
					),
					null,
					null,
					count( $list )
				)
			);
		}
	}

	/**
	 * Same library loaded by several units, or in more than one version by one unit.
	 *
	 * Each unit has one entry of its own, its last, and those are folded per handle (one_per_handle()): this is
	 * how a finding was always built, so a finding of two units keeps its sides, its key and its fingerprint.
	 * A unit that names two or more versions then adds one entry for each further version, unless that entry
	 * is a registration of a handle already listed, which WordPress loads once. The key names each unit once.
	 *
	 * Where the key of a finding differs from the one it had because a parent file in $replaced left it, what a
	 * person decided about it is carried over (move_marks()): it is the same finding without a copy that never
	 * ran. A key that grew because a further version added a unit is carried over once, by the first scan that
	 * lists every version (LIBRARY_KEYS_OPTION): that scan gives the same site state a longer key. In every scan
	 * after it a unit that joins a finding loads something it did not load before, and the finding is open.
	 *
	 * @param ScanContext $ctx   Context.
	 * @param Asset[]     $units Units.
	 */
	private function duplicate_libraries( ScanContext $ctx, array $units ): void {
		$own     = array();
		$further = array();
		foreach ( $units as $u ) {
			foreach ( self::libraries_of( $u ) as $library => $entries ) {
				$own[ $library ][ $u->key ] = array( $u, end( $entries ) );
				foreach ( self::further_versions( $entries ) as $i => $l ) {
					$further[ $library ][ $u->key . '#' . $i ] = array( $u, $l );
				}
			}
		}
		$before = null; // The entries as they were judged before, by library; built when a key may have changed.
		// Whether a scan of this site has listed every version of a unit before (see LIBRARY_KEYS_OPTION).
		$listed_before = (int) get_option( self::LIBRARY_KEYS_OPTION, 0 ) >= self::LIBRARY_KEYS;
		foreach ( $own as $library => $firsts ) {
			$list = $this->one_per_handle( $firsts );
			foreach ( $further[ $library ] ?? array() as $key => $entry ) {
				if ( ! $this->handle_listed( $entry[1], $list ) ) {
					$list[ $key ] = $entry;
				}
			}
			if ( count( $list ) < 2 ) {
				continue;
			}
			$unit_keys = array_values(
				array_unique(
					array_map(
						static function ( $e ) {
							return $e[0]->key;
						},
						$list
					)
				)
			);
			$versions  = array_values(
				array_unique(
					array_filter(
						array_map(
							static function ( $e ) {
								return $e[1]['version'];
							},
							$list
						)
					)
				)
			);
			$finding   = new Finding(
				self::ID,
				'duplicate-library',
				'warning',
				1 === count( $unit_keys )
					/* translators: %s: library. */
					? sprintf( __( '%s is loaded in more than one version by one source', 'strata-site-audit' ), $library )
					/* translators: %s: library. */
					: sprintf( __( '%s is loaded by more than one source', 'strata-site-audit' ), $library ),
				array(
					'key'         => 'library:' . $library . '|' . $this->ids( $unit_keys ),
					'library'     => $library,
					'versions'    => $versions,
					'sides'       => array_map(
						function ( $e ) {
							return $this->side( $e[0], (int) ( $e[1]['start_line'] ?? 0 ), (string) ( $e[1]['version'] ?? '' ), $e[1] );
						},
						array_values( $list )
					),
					'explanation' => $this->library_explanation( $list, $versions ),
				),
				null,
				null,
				count( $list )
			);
			if ( isset( $further[ $library ] ) || array() !== $this->replaced ) {
				if ( null === $before ) {
					$before = array();
					foreach ( $this->enabled_before as $u ) {
						foreach ( self::libraries_of( $u ) as $name => $entries ) {
							$before[ $name ][ $u->key ] = array( $u, end( $entries ) );
						}
					}
				}
				$was = array_map( 'strval', array_keys( $this->one_per_handle( $before[ $library ] ?? array() ) ) );
				// The same finding under another key: it only lost parent files that never ran. Or, on the first
				// scan that lists every version, it gained the source of a version that was there all along.
				// After that scan a source that joins a finding is news: a new version somewhere is another
				// situation than the one the person decided about, so it arrives open.
				$only_lost = array() === array_diff( $unit_keys, $was ) && array() === array_diff( $was, $unit_keys, array_map( 'strval', array_keys( $this->replaced ) ) );
				if ( count( $was ) > 1 && ( $only_lost || ! $listed_before ) ) {
					$ctx->findings()->move_marks( sha1( $finding->rule . '|library:' . $library . '|' . $this->ids( $was ) ), $finding->fingerprint() );
				}
			}
			$ctx->report( $finding );
		}
		if ( ! $listed_before ) {
			update_option( self::LIBRARY_KEYS_OPTION, self::LIBRARY_KEYS, false );
		}
	}

	/**
	 * The library entries of a unit, by library.
	 *
	 * @param Asset $u Unit.
	 * @return array<string,array<int,array<string,mixed>>>
	 */
	private static function libraries_of( Asset $u ): array {
		$out = array();
		foreach ( (array) ( $u->meta['libraries'] ?? array() ) as $l ) {
			$out[ (string) $l['library'] ][] = $l;
		}
		return $out;
	}

	/**
	 * The entries of one library in one unit that are loads beside the unit's own entry (its last): when the
	 * unit names two or more versions, one entry per version (the last that names it), without the version of
	 * the unit's own entry. A unit that names one version, or none, has no further load: the stylesheet and the
	 * script of a library, or the files a library is split into, are one copy of it and not a duplicate.
	 *
	 * @param array<int,array<string,mixed>> $entries Library entries of one unit, all of one library.
	 * @return array<int,array<string,mixed>>
	 */
	private static function further_versions( array $entries ): array {
		$versions = array();
		foreach ( $entries as $entry ) {
			$version = (string) ( $entry['version'] ?? '' );
			if ( '' !== $version ) {
				$versions[ $version ] = $entry;
			}
		}
		if ( count( $versions ) < 2 ) {
			return array();
		}
		$last = end( $entries );
		unset( $versions[ (string) ( $last['version'] ?? '' ) ] );
		return array_values( $versions );
	}

	/**
	 * Whether an entry is a registration of a handle that is already listed with the same source and version,
	 * which WordPress loads once. A hard-coded tag has no handle and is always its own load.
	 *
	 * @param array<string,mixed>                                     $library Library entry.
	 * @param array<string,array{0:Asset,1:array<string,mixed>}> $listed  Entries listed so far.
	 */
	private function handle_listed( array $library, array $listed ): bool {
		$handle = $this->handle_id( $library );
		if ( '' === $handle ) {
			return false;
		}
		foreach ( $listed as $other ) {
			if ( $this->handle_id( $other[1] ) === $handle && $this->same_registration( $other[1], $library ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * What is wrong with a library loaded more than once. When every entry is the same handle (registered with
	 * another source or version), WordPress uses only the first registration and ignores the rest.
	 *
	 * @param array<string,array{0:Asset,1:array<string,mixed>}> $entries  Entries by unit key.
	 * @param string[]                                           $versions Versions found.
	 */
	private function library_explanation( array $entries, array $versions ): string {
		$handles = array();
		foreach ( $entries as $entry ) {
			$handles[ $this->handle_id( $entry[1] ) ] = true;
		}
		if ( 1 === count( $handles ) && '' !== (string) key( $handles ) ) {
			return __( 'The same handle is registered more than once with a different source or version. WordPress uses only the first one and ignores the rest, which may not be the one the author expects.', 'strata-site-audit' );
		}
		return count( $versions ) > 1
			/* translators: %s: versions. */
			? sprintf( __( 'Different versions (%s) can break each other.', 'strata-site-audit' ), implode( ', ', $versions ) )
			: __( 'Loading it twice wastes bandwidth and can run initializers twice.', 'strata-site-audit' );
	}

	/**
	 * Library entries with the copies of one enqueued handle collapsed: WordPress loads a handle once, so the
	 * same handle with the same source and version is one library, and a bare enqueue of a registered handle
	 * (no source, no version) is that registration. The same handle registered with another source or version
	 * stays a separate entry, because WordPress ignores the later registration and the site gets only the
	 * first. The entry that carries the source and version is the one kept. A hard-coded tag has no handle and
	 * is always its own load.
	 *
	 * @param array<string,array{0:Asset,1:array<string,mixed>}> $entries Entries by unit key.
	 * @return array<string,array{0:Asset,1:array<string,mixed>}>
	 */
	private function one_per_handle( array $entries ): array {
		$kept = array();
		foreach ( $entries as $key => $entry ) {
			$handle = $this->handle_id( $entry[1] );
			if ( '' === $handle || ! $this->carries_source( $entry[1] ) ) {
				continue;
			}
			$found = false;
			foreach ( $kept[ $handle ] ?? array() as $i => $other ) {
				if ( $this->same_registration( $entries[ $other ][1], $entry[1] ) ) {
					$found = true;
					if ( '' === (string) ( $entries[ $other ][1]['version'] ?? '' ) && '' !== (string) ( $entry[1]['version'] ?? '' ) ) {
						$kept[ $handle ][ $i ] = $key;
					}
					break;
				}
			}
			if ( ! $found ) {
				$kept[ $handle ][] = $key;
			}
		}
		$keep_keys = array();
		foreach ( $kept as $keys ) {
			$keep_keys = array_merge( $keep_keys, $keys );
		}
		$bare_done = array();
		$out       = array();
		foreach ( $entries as $key => $entry ) {
			$handle = $this->handle_id( $entry[1] );
			if ( '' !== $handle ) {
				if ( $this->carries_source( $entry[1] ) ) {
					if ( ! in_array( $key, $keep_keys, true ) ) {
						continue;
					}
				} elseif ( isset( $kept[ $handle ] ) || isset( $bare_done[ $handle ] ) ) {
					continue;
				} else {
					$bare_done[ $handle ] = true;
				}
			}
			$out[ $key ] = $entry;
		}
		return $out;
	}

	/**
	 * Whether two registrations of a handle are the same: the same source, and the same version unless one of
	 * them has none (an unknown version matches any version).
	 *
	 * @param array<string,mixed> $a Library entry.
	 * @param array<string,mixed> $b Library entry.
	 */
	private function same_registration( array $a, array $b ): bool {
		$va = (string) ( $a['version'] ?? '' );
		$vb = (string) ( $b['version'] ?? '' );
		return (string) ( $a['src'] ?? '' ) === (string) ( $b['src'] ?? '' ) && ( $va === $vb || '' === $va || '' === $vb );
	}

	/**
	 * The type and handle that name one WordPress load, or an empty string for a hard-coded tag.
	 *
	 * @param array<string,mixed> $library Library entry.
	 */
	private function handle_id( array $library ): string {
		$handle = (string) ( $library['handle'] ?? '' );
		return '' === $handle ? '' : (string) ( $library['type'] ?? '' ) . ':' . $handle;
	}

	/**
	 * Whether a library entry names a source or a version, which a bare enqueue of a registered handle does not.
	 *
	 * @param array<string,mixed> $library Library entry.
	 */
	private function carries_source( array $library ): bool {
		return '' !== (string) ( $library['src'] ?? '' ) || '' !== (string) ( $library['version'] ?? '' );
	}

	/**
	 * Units doing the same known job.
	 *
	 * @param ScanContext $ctx   Context.
	 * @param Asset[]     $units Units.
	 */
	private function redundant( ScanContext $ctx, array $units ): void {
		$by = array();
		foreach ( $units as $u ) {
			if ( 'php' !== ( $u->meta['language'] ?? '' ) ) {
				continue;
			}
			foreach ( $this->signatures->match( $this->facts( $u ) ) as $sig ) {
				$by[ $sig ][ $u->key ] = $u;
			}
		}
		foreach ( $this->request_groups( $by, array( $this, 'same_unit' ) ) as list( $sig, $list ) ) {
			$list    = array_values( $list );
			$disable = $this->disable_target( $list );
			$keys    = array_map(
				static function ( Asset $u ) {
					return $u->key;
				},
				$list
			);
			$finding = new Finding(
				self::ID,
				'redundant-snippet',
				'notice',
				/* translators: %s: what the code does. */
				sprintf( __( 'Two sources do the same thing: %s', 'strata-site-audit' ), $this->signatures->label( $sig ) ),
				array(
					'key'         => 'signature:' . $sig . '|' . $this->ids( $keys ),
					'signature'   => $sig,
					'label'       => $this->signatures->label( $sig ),
					'sides'       => array_map(
						function ( Asset $u ) {
							return $this->side( $u, 0, '' );
						},
						$list
					),
					'disable'     => null === $disable ? null : $disable->key,
					'explanation' => __( 'Two sources do the same job, so one of them is not needed.', 'strata-site-audit' ),
				),
				null === $disable ? null : (int) $disable->id,
				null === $disable ? null : 'disable-snippet',
				count( $list )
			);
			$this->carry_marks(
				$ctx,
				$finding,
				'signature:' . $sig,
				$keys,
				function ( Asset $u ) use ( $sig ) {
					return 'php' === ( $u->meta['language'] ?? '' ) && in_array( $sig, $this->signatures->match( $this->facts( $u ) ), true );
				},
				true
			);
			$ctx->report( $finding );
		}
	}

	/**
	 * The copy the one-click fix may switch off: the last listed unit that can be toggled, is on, and is not
	 * the copy the shared keep order keeps. Null when there is none.
	 *
	 * @param Asset[] $units Units doing the same thing, in evidence order.
	 */
	private function disable_target( array $units ): ?Asset {
		$units = array_values( $units );
		$keep  = SourceRank::keep_index( array_map( array( $this, 'rank_row' ), $units ) );
		unset( $units[ $keep ] );
		return $this->last_switchable( $units );
	}

	/**
	 * The last of these units that can be toggled and is on.
	 *
	 * @param Asset[] $units Units.
	 */
	private function last_switchable( array $units ): ?Asset {
		foreach ( array_reverse( array_values( $units ) ) as $u ) {
			if ( ! empty( $u->meta['toggleable'] ) && ! empty( $u->meta['enabled'] ) ) {
				return $u;
			}
		}
		return null;
	}

	/**
	 * CSS declarations where load order alone decides.
	 *
	 * @param ScanContext $ctx Context.
	 */
	private function css_fights( ScanContext $ctx ): void {
		foreach ( CssAnalysisScanner::fights( $ctx ) as $g ) {
			$winner = $g['winner'];
			$ctx->report(
				new Finding(
					self::ID,
					'css-cross-source-fight',
					'warning',
					/* translators: 1: property, 2: selector. */
					sprintf( __( '%1$s on %2$s is set differently in several places', 'strata-site-audit' ), $g['property'], $g['selector'] ),
					array(
						// The reach tells the fight inside one Elementor document from the site-wide one.
						'key'         => 'css:' . sha1( (string) ( $g['reach'] ?? '' ) . $g['media'] . '|' . $g['selector'] . '|' . $g['property'] ),
						'selector'    => $g['selector'],
						'property'    => $g['property'],
						'media'       => $g['media'],
						'sides'       => array_map(
							static function ( $e ) {
								return array(
									'unit_id'    => $e['unit_id'],
									'source'     => $e['source'],
									'label'      => $e['label'],
									'line'       => $e['line'],
									'detail'     => $e['value'] . ( $e['important'] ? ' !important' : '' ),
									'start_line' => (int) ( $e['start_line'] ?? 0 ),
									'end_line'   => (int) ( $e['end_line'] ?? 0 ),
									'code_hash'  => (string) ( $e['code_hash'] ?? '' ),
								);
							},
							$g['entries']
						),
						'winner'      => null === $winner ? null : $winner['unit_id'],
						'explanation' => null === $winner
							? __( 'Which value shows depends on stylesheet order that Strata cannot determine.', 'strata-site-audit' )
							/* translators: 1: source, 2: value. */
							: sprintf( __( '%1$s loads last, so %2$s is what visitors see.', 'strata-site-audit' ), $winner['label'], $winner['value'] ),
					),
					null,
					null,
					count( $g['entries'] )
				)
			);
		}
	}

	/**
	 * Handles enqueued in one unit and dequeued in another.
	 *
	 * @param ScanContext $ctx   Context.
	 * @param Asset[]     $units Units.
	 */
	private function enqueue_fights( ScanContext $ctx, array $units ): void {
		$enq = array();
		foreach ( $units as $u ) {
			foreach ( $this->facts( $u )->enqueues as $e ) {
				$enq[ $e['type'] . ':' . $e['handle'] ][ $u->key ] = array( $u, $e );
			}
		}
		foreach ( $units as $u ) {
			foreach ( $this->facts( $u )->dequeues as $d ) {
				$k = $d['type'] . ':' . $d['handle'];
				foreach ( $enq[ $k ] ?? array() as $key => $pair ) {
					if ( $key === $u->key || ! $this->can_load_together( $pair[0], $u ) ) {
						continue;
					}
					$ctx->report(
						new Finding(
							self::ID,
							'enqueue-dequeue-fight',
							'notice',
							/* translators: %s: handle. */
							sprintf( __( 'The %s asset is loaded in one place and removed in another', 'strata-site-audit' ), $d['handle'] ),
							array(
								'key'         => 'enqueue:' . $k . '|' . $this->ids( array( $key, $u->key ) ),
								'handle'      => $d['handle'],
								'sides'       => array( $this->side( $pair[0], (int) $pair[1]['line'], 'loads', $pair[1] ), $this->side( $u, (int) $d['line'], 'removes', $d ) ),
								'explanation' => __( 'Whichever runs last wins, so the asset may silently disappear.', 'strata-site-audit' ),
							),
							(int) $u->id
						)
					);
				}
			}
		}
	}

	/**
	 * Whether two units can run on the same request. A snippet for the admin side and one for the front end
	 * never do (see SourceRank::REQUEST_KIND), so code they both hold does not clash.
	 *
	 * @param Asset $a Unit.
	 * @param Asset $b Unit.
	 */
	private function can_load_together( Asset $a, Asset $b ): bool {
		$ka = $this->request_kind( $a );
		$kb = $this->request_kind( $b );
		return '' === $ka || '' === $kb || $ka === $kb;
	}

	/**
	 * Splits groups of copies into the sets that can run on one request: the admin side (admin only units plus
	 * the units for both sides) and the front end (front only units plus the units for both sides). Each set
	 * with two or more units is judged on its own, so a front end only copy is never listed beside admin only
	 * ones. A set held whole by a bigger one is dropped, and equal sets count once; the sets of a group have
	 * different unit lists, so their finding keys differ. Groups keep their name.
	 *
	 * @param array<string|int,array<string|int,mixed>> $groups  Items by group name, each keyed by unit key.
	 * @param callable                                  $unit_of Gives the unit (Asset) of an item.
	 * @return array<int,array{0:string|int,1:array<string|int,mixed>}> Name and items of each set.
	 */
	private function request_groups( array $groups, callable $unit_of ): array {
		$out = array();
		foreach ( $groups as $name => $items ) {
			$sets = array();
			foreach ( array( 'admin', 'front' ) as $side ) {
				$set = array_filter(
					$items,
					function ( $item ) use ( $unit_of, $side ) {
						$kind = $this->request_kind( $unit_of( $item ) );
						return '' === $kind || $side === $kind;
					}
				);
				if ( count( $set ) > 1 ) {
					$sets[ $side ] = $set;
				}
			}
			if ( 2 === count( $sets ) ) {
				$a = array_keys( $sets['admin'] );
				$f = array_keys( $sets['front'] );
				if ( array() === array_diff( $f, $a ) ) {
					unset( $sets['front'] );
				} elseif ( array() === array_diff( $a, $f ) ) {
					unset( $sets['admin'] );
				}
			}
			foreach ( $sets as $set ) {
				$out[] = array( $name, $set );
			}
		}
		return $out;
	}

	/**
	 * The unit of an item that starts with it.
	 *
	 * @param array<int,mixed> $item Item.
	 */
	private function first_of( array $item ): Asset {
		return $item[0];
	}

	/**
	 * The unit of an item that is the unit.
	 *
	 * @param Asset $item Item.
	 */
	private function same_unit( Asset $item ): Asset {
		return $item;
	}

	/**
	 * The one kind of request a unit runs on (admin or front), or an empty string when it runs on both.
	 *
	 * @param Asset $u Unit.
	 */
	private function request_kind( Asset $u ): string {
		return SourceRank::request_kind( (string) ( $u->meta['source'] ?? $u->source ), (string) ( $u->meta['location'] ?? '' ) );
	}

	/**
	 * Facts of a PHP unit (empty for others).
	 *
	 * @param Asset $u Unit.
	 */
	private function facts( Asset $u ): PhpFacts {
		return is_array( $u->meta['facts'] ?? null ) ? PhpFacts::from_array( $u->meta['facts'] ) : new PhpFacts();
	}

	/**
	 * Registration rank for PHP ordering.
	 *
	 * @param Asset $u Unit.
	 */
	private function rank( Asset $u ): int {
		$source = (string) ( $u->meta['source'] ?? $u->source );
		return self::PHP_RANK[ $source . ':' . ( $u->meta['location'] ?? '' ) ] ?? self::PHP_RANK[ $source ] ?? 1;
	}

	/**
	 * Evidence entry for one side, with the lines of the whole block to delete to remove this copy
	 * (start_line and end_line, 0 when unknown) and the fingerprint of the unit's code at scan time.
	 *
	 * @param Asset                $u      Unit.
	 * @param int                  $line   Line.
	 * @param string               $detail Detail.
	 * @param array<string, mixed> $entry  The fact the side comes from, with its start_line and end_line.
	 * @return array<string,mixed>
	 */
	private function side( Asset $u, int $line, string $detail, array $entry = array() ): array {
		return array(
			'unit_id'    => $u->key,
			'source'     => (string) ( $u->meta['source'] ?? $u->source ),
			'location'   => (string) ( $u->meta['location'] ?? '' ),
			'enabled'    => ! empty( $u->meta['enabled'] ),
			'label'      => $u->label,
			'file'       => $u->meta['file'] ?? null,
			'line'       => $line,
			'detail'     => $detail,
			'edit_url'   => $u->meta['edit_url'] ?? null,
			'start_line' => (int) ( $entry['start_line'] ?? 0 ),
			'end_line'   => (int) ( $entry['end_line'] ?? 0 ),
			'code_hash'  => (string) ( $u->meta['code_hash'] ?? '' ),
		);
	}

	/**
	 * Stable joined id list.
	 *
	 * @param string[] $ids Ids.
	 */
	private function ids( array $ids ): string {
		sort( $ids );
		return implode( '|', $ids );
	}
}
