<?php
/**
 * Remove a leftover shortcode wherever it is stored.
 *
 * @package Strata
 */

namespace Strata\Fixes\Fixers;

defined( 'ABSPATH' ) || exit;

use Strata\Analysis\LinkPlaces;
use Strata\Analysis\ShortcodeFinder;
use Strata\Analysis\ShortcodePlaces;
use Strata\Analysis\ShortcodeStripper;
use Strata\Contracts\OfferableFixer;
use Strata\Contracts\VerifiableFixer;
use Strata\Fixes\LiveVerify;
use Strata\Domain\Finding;
use Strata\Domain\FixResult;
use Strata\Fixes\PlaceSnapshot;
use Strata\Scanners\ShortcodesScanner;

/**
 * Removes one shortcode tag from every place that stores it (see ShortcodePlaces) and keeps the text the
 * shortcode enclosed. It never runs while a plugin or theme provides the tag, since the shortcode then works.
 * Each place is snapshotted before it changes, up to SNAPSHOT_BYTES, and undo puts a place back only while it
 * still holds what the fix wrote. A place it cannot change safely is left whole and named in the result, and
 * the finding stays open.
 */
class RemoveShortcodeFixer implements OfferableFixer, VerifiableFixer {
	/** Most bytes of encoded original values one fix keeps for undo. */
	const SNAPSHOT_BYTES = 4194304;

	/** Bytes of a database row kept for the rest of the action row: label, JSON and SQL around the copy. */
	const ROW_MARGIN = PlaceSnapshot::ROW_MARGIN;

	/** The copy grows by about this much on its way into the action row (JSON and SQL escaping). */
	const ESCAPE_FACTOR = PlaceSnapshot::ESCAPE_FACTOR;

	/** Seconds apply keeps writing places; the finding stays open for the rest, so a request and its Undo stay short. */
	const WRITE_SECONDS = 3.0;

	/**
	 * Seconds apply keeps writing, for tests to set; null uses WRITE_SECONDS.
	 *
	 * @internal A test seam: only tests set it, and each puts it back. Production code never writes it.
	 * @var float|null
	 */
	public static $write_budget = null;

	/**
	 * Largest packet the database takes, for tests to set; null reads `@@max_allowed_packet`.
	 *
	 * @internal A test seam: only tests set it, and each puts it back. Production code never writes it.
	 * @var int|null
	 */
	public static $packet_limit = null;

	/**
	 * Labels of places too large to copy in the last snapshot.
	 *
	 * @var string[]
	 */
	private $too_big = array();

	/**
	 * Labels of places that hold the shortcode where it cannot be removed safely: the same text is in more than
	 * one widget of the place, and Strata cannot tell which one it read.
	 *
	 * @var string[]
	 */
	private $unsure = array();

	/**
	 * Reads the data file of known providers.
	 *
	 * @var ShortcodeFinder
	 */
	private $finder;

	/**
	 * Set when the last snapshot could not store a value; apply then changes nothing.
	 *
	 * @var bool
	 */
	private $unstored = false;

	/**
	 * The places the last snapshot kept: apply writes these and no others.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private $kept = array();

	/**
	 * Whether the last snapshot left places out, or the search stopped early.
	 *
	 * @var bool
	 */
	private $left_out = false;

	/**
	 * Places for one tag, kept while one fix runs and dropped when it has written anything.
	 *
	 * @var array<string,array{places:array<int,array<string,mixed>>,capped:bool}>
	 */
	private $memo = array();

	/**
	 * Constructor.
	 *
	 * @param ShortcodeFinder $finder Data file reader.
	 */
	public function __construct( ShortcodeFinder $finder ) {
		$this->finder = $finder;
	}

	/** Type. */
	public function type(): string {
		return 'remove-shortcode';
	}

	/**
	 * The shortcode tag of a finding.
	 *
	 * @param Finding $f Finding.
	 */
	private function tag( Finding $f ): string {
		return (string) ( $f->evidence['tag'] ?? $f->evidence['key'] ?? '' );
	}

	/**
	 * Whether a plugin or theme provides the tag now: it is registered, or a provider the data file names is
	 * active (a front end only builder registers nothing in the admin).
	 *
	 * @param string $tag Tag.
	 */
	private function provided( string $tag ): bool {
		return shortcode_exists( $tag ) || null !== ShortcodesScanner::active_provider( $tag, $this->finder );
	}

	/**
	 * Only while nothing provides the tag.
	 *
	 * @param Finding $f Finding.
	 */
	public function offerable( Finding $f ): bool {
		$tag = $this->tag( $f );
		return '' !== $tag && ! $this->provided( $tag );
	}

	/**
	 * Refuses a tag a plugin provides, or one stored nowhere Strata can edit.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function refusal( Finding $f, array $args ): ?string {
		// The first call of every fix: start from fresh lookups, never ones a refused fix left behind.
		$this->memo = array();
		$tag        = $this->tag( $f );
		if ( '' !== $tag && $this->provided( $tag ) ) {
			return sprintf(
				/* translators: %s: shortcode name. */
				__( 'A plugin now provides [%s], so Strata left it in place. The next scan clears this.', 'strata-site-audit' ),
				$tag
			);
		}
		if ( ! $this->can_apply( $f, $args ) ) {
			$capped     = $this->capped( $f );
			$this->memo = array();
			if ( $capped ) {
				return __( 'Strata could not search everywhere this shortcode may be stored in the time it has, and the part it searched does not hold it. Edit the pages under Where, or try again later.', 'strata-site-audit' );
			}
			return __( 'Strata found this shortcode nowhere it can edit any more. If you already removed it, the next scan clears it.', 'strata-site-audit' );
		}
		return null;
	}

	/**
	 * Post ids where the shortcode was found.
	 *
	 * @param Finding $f Finding.
	 * @return int[]
	 */
	private function found_on( Finding $f ): array {
		$ids = array();
		foreach ( (array) ( $f->evidence['found_on'] ?? array() ) as $entry ) {
			if ( ! empty( $entry['post_id'] ) ) {
				$ids[] = (int) $entry['post_id'];
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Memo key of a finding.
	 *
	 * @param Finding $f Finding.
	 */
	private function key( Finding $f ): string {
		return $this->tag( $f ) . '|' . implode( ',', $this->found_on( $f ) );
	}

	/**
	 * Every place the tag is stored, memoized for one fix.
	 *
	 * @param Finding $f Finding.
	 * @return array<int,array<string,mixed>>
	 */
	private function places( Finding $f ): array {
		$key = $this->key( $f );
		if ( ! isset( $this->memo[ $key ] ) ) {
			$capped             = false;
			$places             = ShortcodePlaces::find( $this->tag( $f ), $this->found_on( $f ), $capped );
			$this->memo[ $key ] = array(
				'places' => $places,
				'capped' => $capped,
			);
		}
		return $this->memo[ $key ]['places'];
	}

	/**
	 * Whether the search stopped before it saw every place.
	 *
	 * @param Finding $f Finding.
	 */
	private function capped( Finding $f ): bool {
		$this->places( $f );
		return (bool) $this->memo[ $this->key( $f ) ]['capped'];
	}

	/**
	 * Only while some place still holds the tag.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function can_apply( Finding $f, array $args ): bool {
		return array() !== $this->places( $f );
	}

	/**
	 * Whether a place holds Elementor data.
	 *
	 * @param array<string,mixed> $place Place.
	 */
	private static function is_elementor( array $place ): bool {
		return 'postmeta' === $place['kind'] && '_elementor_data' === $place['key'];
	}

	/**
	 * The places the fix will change, each with its exact value before, as many as fit in SNAPSHOT_BYTES. A
	 * place that does not fit beside the ones before it waits for the next run; a place too large to copy on its
	 * own is skipped and named in the result, since no run can take it. So is a place that cannot be changed
	 * safely (see ShortcodeStripper::strip()).
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 * @return array<string,mixed>
	 */
	public function snapshot( Finding $f, array $args ): array {
		$places         = array();
		$bytes          = 0;
		$limit          = PlaceSnapshot::byte_limit( self::SNAPSHOT_BYTES, self::$packet_limit );
		$this->unstored = false;
		$this->too_big  = array();
		$this->unsure   = array();
		$this->left_out = $this->capped( $f );
		foreach ( $this->places( $f ) as $place ) {
			if ( ! empty( $place['unsure'] ) ) {
				// Nothing will be written here, so no copy is kept: it is named, and the places after it go on.
				$this->unsure[] = (string) $place['label'];
				continue;
			}
			$before = PlaceSnapshot::encode( LinkPlaces::read( $place ) );
			if ( null === $before ) {
				$this->unstored = true;
				continue;
			}
			if ( strlen( $before ) > $limit ) {
				// No run could keep a copy of this place: it is skipped and named, and the places after it go on.
				$this->too_big[] = (string) $place['label'];
				continue;
			}
			if ( $bytes + strlen( $before ) > $limit ) {
				$this->left_out = true;
				continue;
			}
			$bytes            += strlen( $before );
			$place['before']   = $before;
			$place['encoding'] = PlaceSnapshot::ENCODING;
			$places[]          = $place;
		}
		$this->kept = $places;
		return array(
			'tag'        => $this->tag( $f ),
			'places'     => $places,
			'finding_id' => $f->id,
			'capped'     => $this->left_out,
		);
	}

	/**
	 * Removes the tag from every place the snapshot kept.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function apply( Finding $f, array $args ): FixResult {
		$this->memo = array();
		if ( array() === $this->kept && array() !== $this->too_big ) {
			return new FixResult(
				false,
				sprintf(
					/* translators: %s: where the shortcode is stored, such as "Post: About (content)". */
					__( '%s is too large for Strata to keep a copy for Undo, so it was left as it is. Remove the shortcode there by hand.', 'strata-site-audit' ),
					$this->too_big[0]
				)
			);
		}
		if ( array() === $this->kept && array() !== $this->unsure ) {
			return new FixResult(
				false,
				sprintf(
					/* translators: %s: where the shortcode is stored, such as "Post: About (Elementor)". */
					__( 'Strata could not tell which widget to change in %s, so it was left as it is. Remove the shortcode there by hand.', 'strata-site-audit' ),
					$this->unsure[0]
				)
			);
		}
		if ( $this->unstored || array() === $this->kept ) {
			return new FixResult( false, __( 'Strata could not keep a copy of the current values for Undo, so nothing was changed.', 'strata-site-audit' ) );
		}
		$stripper  = new ShortcodeStripper( $this->tag( $f ) );
		$written   = array();
		$elementor = false;
		$deadline  = microtime( true ) + ( null === self::$write_budget ? self::WRITE_SECONDS : self::$write_budget );
		$started   = array(); // Posts the fix began on: their other places are written too, so a page is never half fixed.
		foreach ( $this->kept as $i => $place ) {
			$post = in_array( $place['kind'], array( 'post_content', 'postmeta' ), true ) ? (int) $place['id'] : 0;
			if ( array() !== $written && ( 0 === $post || ! isset( $started[ $post ] ) ) && microtime( true ) >= $deadline ) {
				$this->left_out = true; // Places not written are not in `written`, so Undo skips them.
				continue;
			}
			$value   = null;
			$current = null;
			$is_el   = false;
			try {
				$current = LinkPlaces::read( $place );
				if ( null === $current ) {
					continue;
				}
				$is_el = self::is_elementor( $place );
				$doubt = false;
				$value = isset( $place['widgets'] )
					? $stripper->strip_widgets( $current, ShortcodePlaces::fields( $place ) )
					: $stripper->strip( $current, $is_el, $doubt );
				if ( $value === $current ) {
					if ( $doubt ) {
						// It changed since the snapshot into a value that cannot be changed safely: left and named.
						$this->unsure[] = (string) $place['label'];
					}
					continue;
				}
				PlaceSnapshot::note( $written, $i, $value );
				if ( ! LinkPlaces::write( $place, $value ) ) {
					if ( $elementor ) {
						RemoveGlobalFixer::clear_elementor_cache();
					}
					// Places changed so far stay changed; FixService logs a partial, undoable action for them.
					return new FixResult(
						false,
						/* translators: %s: where the shortcode is stored, such as "Post: About (content)". */
						sprintf( __( 'WordPress did not save the change to %s.', 'strata-site-audit' ), (string) $place['label'] ),
						array() === $written ? array() : array( 'written' => $written )
					);
				}
				$now = LinkPlaces::read( $place );
				if ( ! PlaceSnapshot::wrote( $written, $i, $value, $now ) ) {
					$stopped = PlaceSnapshot::used_up( $place, $i, $now, $written, array( LinkPlaces::class, 'read' ) );
					if ( $elementor || $is_el ) {
						RemoveGlobalFixer::clear_elementor_cache();
					}
					return $stopped;
				}
				if ( $post > 0 ) {
					$started[ $post ] = true;
				}
				$elementor = $elementor || $is_el;
			} catch ( \Throwable $e ) {
				// Places written so far stay written; the result lists them so Undo can put them back.
				if ( $elementor || $is_el ) {
					RemoveGlobalFixer::clear_elementor_cache();
				}
				return PlaceSnapshot::stopped( $place, $i, $current, $value, null === $value ? null : LinkPlaces::read( $place ), $written, $e );
			}
		}
		if ( $elementor ) {
			RemoveGlobalFixer::clear_elementor_cache();
		}
		if ( array() === $written && array() !== $this->unsure ) {
			// A place turned into one that cannot be changed safely after its copy was taken, and nothing else
			// was written: nothing was removed, so the fix does not succeed and the finding stays open.
			return new FixResult(
				false,
				sprintf(
					/* translators: %s: where the shortcode is stored, such as "Post: About (Elementor)". */
					__( 'Strata could not tell which widget to change in %s, so it was left as it is. Remove the shortcode there by hand.', 'strata-site-audit' ),
					$this->unsure[0]
				)
			);
		}
		$count = count( $written );
		/* translators: %d: number of places. */
		$message = sprintf( _n( 'Removed from %d place.', 'Removed from %d places.', $count, 'strata-site-audit' ), $count );
		if ( $this->left_out ) {
			$message .= ' ' . __( 'Some places are left. Run Remove shortcode again to carry on.', 'strata-site-audit' );
		}
		if ( array() !== $this->too_big ) {
			$message .= ' ' . sprintf(
				/* translators: %s: where the shortcode is stored, such as "Post: About (content)". */
				_n( 'Too large for Strata to keep a copy for Undo, so left as it is: %s. Remove the shortcode there by hand.', 'Too large for Strata to keep a copy for Undo, so left as they are: %s. Remove the shortcode there by hand.', count( $this->too_big ), 'strata-site-audit' ),
				PlaceSnapshot::names( $this->too_big )
			);
		}
		if ( array() !== $this->unsure ) {
			$message .= ' ' . sprintf(
				/* translators: %s: where the shortcode is stored, such as "Post: About (Elementor)". */
				_n( 'Strata could not tell which widget to change, so left as it is: %s. Remove the shortcode there by hand.', 'Strata could not tell which widget to change, so left as they are: %s. Remove the shortcode there by hand.', count( $this->unsure ), 'strata-site-audit' ),
				PlaceSnapshot::names( $this->unsure )
			);
		}
		$result = new FixResult( true, $message, array( 'written' => $written ) );
		// Places were left, or a place too large to copy or one that cannot be changed safely still holds the
		// shortcode: the finding stays open, so the fix is offered again at once. Each run is its own Undo.
		$result->keep_open = array() !== $this->unsure || ( ( $this->left_out || array() !== $this->too_big ) && array() !== $written );
		return $result;
	}

	/**
	 * Puts back every place that still holds what the fix wrote. A place edited since is left as it is and named
	 * in the message.
	 *
	 * @param array<string,mixed> $snapshot Snapshot.
	 */
	public function undo( array $snapshot ): FixResult {
		$unlisted = PlaceSnapshot::unlisted( $snapshot );
		if ( null !== $unlisted ) {
			return $unlisted;
		}
		$written   = (array) ( $snapshot['written'] ?? array() );
		$left      = array();
		$failed    = array();
		$restored  = 0;
		$elementor = false;
		foreach ( (array) ( $snapshot['places'] ?? array() ) as $i => $place ) {
			if ( ! isset( $written[ $i ] ) ) {
				continue; // A partial fix never reached this place.
			}
			$place = (array) $place;
			$did   = PlaceSnapshot::put_back( $place, LinkPlaces::read( $place ), (string) $written[ $i ], array( LinkPlaces::class, 'read' ) );
			if ( PlaceSnapshot::RESTORED === $did ) {
				++$restored;
				$elementor = $elementor || self::is_elementor( $place );
			} elseif ( PlaceSnapshot::FAILED === $did ) {
				$failed[] = (string) $place['label'];
			} elseif ( PlaceSnapshot::LEFT === $did ) {
				$left[] = (string) $place['label'];
			}
		}
		if ( $elementor ) {
			RemoveGlobalFixer::clear_elementor_cache();
		}
		$this->memo = array();
		return PlaceSnapshot::undone( __( 'Original shortcode restored.', 'strata-site-audit' ), $restored, $left, $failed, ! empty( $snapshot['pending'] ) );
	}

	/**
	 * Where to look on the live site after this fix, and for what (see Fixes\LiveVerify).
	 *
	 * @param Finding             $f      Finding.
	 * @param array<string,mixed> $args   The fix's arguments.
	 * @param FixResult           $result Its result.
	 * @return array{url:string,kind:string,needle:string}|null
	 */
	public function verify_target( Finding $f, array $args, FixResult $result ): ?array {
		$page = LiveVerify::page_of( $f );
		$tag  = $this->tag( $f );
		// The raw tag must not be in what a visitor reads on a page it was used on.
		return '' === $page || '' === $tag ? null : array(
			'url'    => $page,
			'kind'   => LiveVerify::NO_TEXT,
			'needle' => '[' . $tag,
		);
	}
}
