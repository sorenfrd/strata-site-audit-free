<?php
/**
 * Remove every reference to a missing page or file.
 *
 * @package Strata
 */

namespace Strata\Fixes\Fixers;

defined( 'ABSPATH' ) || exit;

use Strata\Adapters\Builder\ElementorData;
use Strata\Analysis\LinkPlaces;
use Strata\Analysis\ReferenceRemover;
use Strata\Contracts\Fixer;
use Strata\Contracts\VerifiableFixer;
use Strata\Fixes\LiveVerify;
use Strata\Domain\Finding;
use Strata\Domain\FixResult;
use Strata\Fixes\PlaceSnapshot;

/**
 * Takes a broken link or a missing file out of every place WordPress stores a reference to it (see LinkPlaces and
 * ReferenceRemover): the image, video or file goes, a link keeps its text, and a setting that is the address is
 * emptied. Pages and files themselves are never deleted. Each place is snapshotted before it changes, up to
 * SNAPSHOT_BYTES, and undo puts a place back only while it still holds what the fix wrote.
 */
class RemoveReferenceFixer implements Fixer, VerifiableFixer {
	/** Rules this fix serves. */
	const RULES = array( 'broken-internal-link', 'broken-asset' );

	/** Most bytes of encoded original values one fix keeps for undo. */
	const SNAPSHOT_BYTES = RemoveShortcodeFixer::SNAPSHOT_BYTES;

	/** Seconds apply keeps writing places; the finding stays open for the rest, so a request and its Undo stay short. */
	const WRITE_SECONDS = RemoveShortcodeFixer::WRITE_SECONDS;

	/** What LinkPlaces keeps the places of this fix under, apart from Replace link's. */
	const PURPOSE = 'remove-reference';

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
	 * Places for one address, kept while one fix runs.
	 *
	 * @var array<string,array{places:array<int,array<string,mixed>>,capped:bool}>
	 */
	private $memo = array();

	/** Type. */
	public function type(): string {
		return 'remove-reference';
	}

	/**
	 * The missing address of a finding.
	 *
	 * @param Finding $f Finding.
	 */
	private static function address( Finding $f ): string {
		return (string) ( $f->evidence['url'] ?? $f->evidence['key'] ?? '' );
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
	 * The test LinkPlaces uses: whether removing the address would change a place's value.
	 *
	 * @param string $url Address.
	 * @return callable(string,array<string,mixed>):bool
	 */
	public static function holds( string $url ): callable {
		$removers = array();
		return static function ( string $value, array $place ) use ( $url, &$removers ): bool {
			$base = LinkPlaces::base( $place );
			if ( ! isset( $removers[ $base ] ) ) {
				$removers[ $base ] = new ReferenceRemover( $url, $base, home_url( '/' ) );
			}
			return $removers[ $base ]->touches( $value, self::is_elementor( $place ) );
		};
	}

	/**
	 * Refuses a finding that is not a broken link or missing file, or an address referenced nowhere Strata can edit.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function refusal( Finding $f, array $args ): ?string {
		// The first call of every fix: start from fresh lookups, never ones a refused fix left behind.
		$this->memo = array();
		if ( ! in_array( $f->rule, self::RULES, true ) || '' === self::address( $f ) ) {
			return __( 'Strata removes references only for broken links and missing files.', 'strata-site-audit' );
		}
		if ( ! $this->can_apply( $f, $args ) ) {
			$capped     = $this->capped( $f );
			$this->memo = array();
			if ( $capped ) {
				return __( 'Strata could not search everywhere this address may be used in the time it has, and the part it searched does not use it. Edit the pages under Where, or try again later.', 'strata-site-audit' );
			}
			return __( 'Strata found no reference to this address that it can remove. It may be written in theme or plugin code, which Strata never edits: open one of the pages under Where. If you already removed it, the next scan clears it.', 'strata-site-audit' );
		}
		return null;
	}

	/**
	 * Post ids where the address was found.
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
		return self::address( $f ) . '|' . implode( ',', $this->found_on( $f ) );
	}

	/**
	 * Every place that references the address, memoized for one fix: the places the panel just listed when they
	 * still hold it, else a new search.
	 *
	 * @param Finding $f Finding.
	 * @return array<int,array<string,mixed>>
	 */
	private function places( Finding $f ): array {
		$key = $this->key( $f );
		if ( ! isset( $this->memo[ $key ] ) ) {
			$url  = self::address( $f );
			$kept = null === $f->id ? null : LinkPlaces::recall( (int) $f->id, $url, self::holds( $url ), self::PURPOSE );
			if ( null !== $kept ) {
				$this->memo[ $key ] = $kept;
			} else {
				$capped             = false;
				$places             = LinkPlaces::find( $url, $this->found_on( $f ), $capped, self::holds( $url ) );
				$this->memo[ $key ] = array(
					'places' => $places,
					'capped' => (bool) $capped,
				);
			}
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
	 * Only while some place still references the address.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function can_apply( Finding $f, array $args ): bool {
		return array() !== $this->places( $f );
	}

	/**
	 * The places the fix will change, each with its exact value before, as many as fit in the byte limit.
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
		$this->left_out = $this->capped( $f );
		foreach ( $this->places( $f ) as $place ) {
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
			'url'        => self::address( $f ),
			'places'     => $places,
			'finding_id' => $f->id,
			'capped'     => $this->left_out,
		);
	}

	/**
	 * Removes the references from every place the snapshot kept.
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
					/* translators: %s: where the address is used, such as "Post: About (content)". */
					__( '%s is too large for Strata to keep a copy for Undo, so it was left as it is. Remove the reference there by hand.', 'strata-site-audit' ),
					$this->too_big[0]
				)
			);
		}
		if ( $this->unstored || array() === $this->kept ) {
			return new FixResult( false, __( 'Strata could not keep a copy of the current values for Undo, so nothing was changed.', 'strata-site-audit' ) );
		}
		$url      = self::address( $f );
		$written  = array();
		$el_posts = array();
		$removers = array();
		$deadline = microtime( true ) + ( null === self::$write_budget ? self::WRITE_SECONDS : self::$write_budget );
		$started  = array(); // Posts the fix began on: their other places are written too, so a page is never half fixed.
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
				$base = LinkPlaces::base( $place );
				if ( ! isset( $removers[ $base ] ) ) {
					$removers[ $base ] = new ReferenceRemover( $url, $base, home_url( '/' ) );
				}
				$is_el = self::is_elementor( $place );
				$value = $removers[ $base ]->remove( $current, $is_el );
				if ( $value === $current ) {
					continue;
				}
				PlaceSnapshot::note( $written, $i, $value );
				if ( ! LinkPlaces::write( $place, $value ) ) {
					self::clear_elementor( $el_posts );
					// Places changed so far stay changed; FixService logs a partial, undoable action for them.
					return new FixResult(
						false,
						/* translators: %s: where the address is used, such as "Post: About (content)". */
						sprintf( __( 'WordPress did not save the change to %s.', 'strata-site-audit' ), (string) $place['label'] ),
						array() === $written ? array() : array( 'written' => $written )
					);
				}
				$now = LinkPlaces::read( $place );
				if ( ! PlaceSnapshot::wrote( $written, $i, $value, $now ) ) {
					$stopped = PlaceSnapshot::used_up( $place, $i, $now, $written, array( LinkPlaces::class, 'read' ) );
					if ( $is_el ) {
						$el_posts[ $post ] = true;
					}
					self::clear_elementor( $el_posts );
					return $stopped;
				}
				if ( $post > 0 ) {
					$started[ $post ] = true;
				}
				if ( $is_el ) {
					$el_posts[ $post ] = true;
				}
			} catch ( \Throwable $e ) {
				// Places written so far stay written; the result lists them so Undo can put them back.
				if ( $is_el ) {
					$el_posts[ $post ] = true;
				}
				self::clear_elementor( $el_posts );
				return PlaceSnapshot::stopped( $place, $i, $current, $value, null === $value ? null : LinkPlaces::read( $place ), $written, $e );
			}
		}
		self::clear_elementor( $el_posts );
		if ( null !== $f->id ) {
			LinkPlaces::forget( (int) $f->id, $url, self::PURPOSE );
		}
		$count = count( $written );
		/* translators: %d: number of places. */
		$message = sprintf( _n( 'Removed from %d place.', 'Removed from %d places.', $count, 'strata-site-audit' ), $count );
		if ( $this->left_out ) {
			$message .= ' ' . __( 'Some places are left. Run Remove reference again to carry on.', 'strata-site-audit' );
		}
		if ( array() !== $this->too_big ) {
			$message .= ' ' . sprintf(
				/* translators: %s: where the address is used, such as "Post: About (content)". */
				_n( 'Too large for Strata to keep a copy for Undo, so left as it is: %s. Remove the reference there by hand.', 'Too large for Strata to keep a copy for Undo, so left as they are: %s. Remove the reference there by hand.', count( $this->too_big ), 'strata-site-audit' ),
				PlaceSnapshot::names( $this->too_big )
			);
		}
		$result = new FixResult( true, $message, array( 'written' => $written ) );
		// Places were left, or a place too large to copy still uses the address: the finding stays open, so the
		// fix is offered again at once. Each run is its own Undo.
		$result->keep_open = ( $this->left_out || array() !== $this->too_big ) && array() !== $written;
		return $result;
	}

	/**
	 * Drops the CSS Elementor generated for posts whose data changed, so their pages are built from the new data.
	 *
	 * @param array<int,bool> $posts Post ids.
	 */
	private static function clear_elementor( array $posts ): void {
		if ( array() === $posts ) {
			return;
		}
		foreach ( array_keys( $posts ) as $post ) {
			ElementorData::clear_post_css( (int) $post );
		}
		RemoveGlobalFixer::clear_elementor_cache();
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
		$written  = (array) ( $snapshot['written'] ?? array() );
		$left     = array();
		$failed   = array();
		$restored = 0;
		$el_posts = array();
		foreach ( (array) ( $snapshot['places'] ?? array() ) as $i => $place ) {
			if ( ! isset( $written[ $i ] ) ) {
				continue; // A partial fix never reached this place.
			}
			$place = (array) $place;
			$did   = PlaceSnapshot::put_back( $place, LinkPlaces::read( $place ), (string) $written[ $i ], array( LinkPlaces::class, 'read' ) );
			if ( PlaceSnapshot::RESTORED === $did ) {
				++$restored;
				if ( self::is_elementor( $place ) ) {
					$el_posts[ (int) $place['id'] ] = true;
				}
			} elseif ( PlaceSnapshot::FAILED === $did ) {
				$failed[] = (string) $place['label'];
			} elseif ( PlaceSnapshot::LEFT === $did ) {
				$left[] = (string) $place['label'];
			}
		}
		self::clear_elementor( $el_posts );
		$this->memo = array();
		return PlaceSnapshot::undone( __( 'References restored.', 'strata-site-audit' ), $restored, $left, $failed, ! empty( $snapshot['pending'] ) );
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
		return '' === $page ? null : array(
			'url'    => $page,
			'kind'   => LiveVerify::NO_LINK,
			'needle' => self::address( $f ),
		);
	}
}
