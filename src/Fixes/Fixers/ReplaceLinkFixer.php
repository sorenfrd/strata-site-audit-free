<?php
/**
 * Replace a broken link wherever it is stored.
 *
 * @package Strata
 */

namespace Strata\Fixes\Fixers;

defined( 'ABSPATH' ) || exit;

use Strata\Adapters\Builder\ElementorData;
use Strata\Analysis\LinkPlaces;
use Strata\Analysis\LinkSwapBack;
use Strata\Analysis\UrlNormalizer;
use Strata\Analysis\ValueRewriter;
use Strata\Contracts\Fixer;
use Strata\Contracts\VerifiableFixer;
use Strata\Fixes\LiveVerify;
use Strata\Domain\Finding;
use Strata\Domain\FixResult;
use Strata\Fixes\PlaceSnapshot;
use Strata\Fixes\RedirectTarget;

/**
 * Replaces a broken address in every place WordPress stores it (post content, post, user and term fields,
 * widgets, theme settings and plugin settings; see LinkPlaces). Only whole-string addresses, href/src values and
 * addresses inside JSON or serialized data change; text that merely mentions the address is left alone.
 * Undo puts each place back only while it still holds what the fix wrote.
 */
class ReplaceLinkFixer implements Fixer, VerifiableFixer {
	/**
	 * Seconds one fix may take, search and writes together, before it stops and leaves the rest for the next run:
	 * the budget the place search has. A link stored in hundreds of places is replaced over several short
	 * requests, each with its own Undo, instead of one request the host may stop half way.
	 */
	const WRITE_SECONDS = 20.0;

	/**
	 * Seconds one fix may take, for tests to set; null uses WRITE_SECONDS.
	 *
	 * @internal A test seam: only tests set it, and each puts it back. Production code never writes it.
	 * @var float|null
	 */
	public static $write_budget = null;

	/**
	 * Most bytes of encoded original values one fix keeps for Undo: 4 MiB, the limit the other place fixers have.
	 * The action row that holds them stays near 4.7 MB after JSON and SQL escaping, well under a 16 MB
	 * `max_allowed_packet`; PlaceSnapshot::byte_limit() lowers it for a database that takes less.
	 */
	const SNAPSHOT_BYTES = PlaceRemovalFixer::SNAPSHOT_BYTES;

	/**
	 * Largest packet the database takes, for tests to set; null reads `@@max_allowed_packet`.
	 *
	 * @internal A test seam: only tests set it, and each puts it back. Production code never writes it.
	 * @var int|null
	 */
	public static $packet_limit = null;

	/**
	 * The places the last snapshot kept a copy of: apply writes these and no others.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private $kept = array();

	/**
	 * Whether the last snapshot stopped before the last place because the copy was full.
	 *
	 * @var bool
	 */
	private $left_out = false;

	/**
	 * Labels of places too large to copy on their own in the last snapshot. They are skipped, never written.
	 *
	 * @var string[]
	 */
	private $too_big = array();

	/**
	 * When the running fix began (refusal() is its first call), as microtime; 0.0 when none runs.
	 *
	 * @var float
	 */
	private $began = 0.0;

	/**
	 * Set when the last snapshot could not store a value; apply then changes nothing.
	 *
	 * @var bool
	 */
	private $unstored = false;

	/**
	 * Places for one broken address, kept while one fix runs (refusal, can_apply, snapshot and apply all need
	 * them) and dropped when it has written anything.
	 *
	 * @var array<string,array{places:array<int,array<string,mixed>>,capped:bool}>
	 */
	private $memo = array();

	/** Type. */
	public function type(): string {
		return 'replace-link';
	}

	/**
	 * Refuses a missing or unsafe new URL, or an address stored nowhere Strata can edit.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function refusal( Finding $f, array $args ): ?string {
		// The first call of every fix: start from fresh lookups, never ones a refused fix left behind.
		$this->memo  = array();
		$this->began = microtime( true );
		if ( null === RedirectTarget::clean( (string) ( $args['new_url'] ?? '' ) ) ) {
			return __( 'Enter a new link that starts with / or http.', 'strata-site-audit' );
		}
		if ( ! $this->can_apply( $f, $args ) ) {
			$capped     = $this->capped( $f );
			$this->memo = array();
			if ( $capped ) {
				return __( 'Strata could not search everywhere this link may be stored in the time it has, and the part it searched does not hold it. Edit the pages under Where to find it, or try again later.', 'strata-site-audit' );
			}
			// Not "already resolved": the crawler saw the link, so it comes from theme or plugin code, or someone
			// fixed it since the scan.
			return __( 'Strata could not find this link anywhere WordPress stores content or settings. It may be written in theme or plugin code, which Strata never edits: open one of the pages under Where to find it. If you already fixed it, the next scan clears it.', 'strata-site-audit' );
		}
		return null;
	}

	/**
	 * The broken address of a finding.
	 *
	 * @param Finding $f Finding.
	 */
	private function broken( Finding $f ): string {
		return (string) ( $f->evidence['url'] ?? $f->evidence['key'] );
	}

	/**
	 * Post ids where the link was found.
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
	 * Every place the address is stored, memoized for one fix.
	 *
	 * @param Finding $f Finding.
	 * @return array<int,array<string,mixed>>
	 */
	private function places( Finding $f ): array {
		$broken = $this->broken( $f );
		$posts  = $this->found_on( $f );
		$key    = $broken . '|' . implode( ',', $posts );
		if ( ! isset( $this->memo[ $key ] ) ) {
			// The places the panel just listed, when they still hold the address: no second search.
			$kept = null === $f->id ? null : LinkPlaces::recall( (int) $f->id, $broken );
			if ( null !== $kept ) {
				$this->memo[ $key ] = $kept;
			} else {
				$capped             = false;
				$places             = LinkPlaces::find( $broken, $posts, $capped );
				$this->memo[ $key ] = array(
					'places' => $places,
					'capped' => $capped,
				);
			}
		}
		return $this->memo[ $key ]['places'];
	}

	/**
	 * Whether the search for this finding's address stopped before it saw every table row.
	 *
	 * @param Finding $f Finding.
	 */
	private function capped( Finding $f ): bool {
		$this->places( $f );
		$key = $this->broken( $f ) . '|' . implode( ',', $this->found_on( $f ) );
		return (bool) $this->memo[ $key ]['capped'];
	}

	/**
	 * Only while some place still holds the link.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function can_apply( Finding $f, array $args ): bool {
		return array() !== $this->places( $f );
	}

	/**
	 * The places this run will change, each with its exact value before the fix, as many as fit the Undo copy.
	 * It stops at the first place that would not fit beside the ones before it: that place and the rest wait for
	 * the next run, which has its own copy. A place too large to copy on its own is skipped and named, so it never
	 * holds up the places after it.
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
		$this->left_out = false;
		$this->too_big  = array();
		foreach ( $this->places( $f ) as $place ) {
			$before = PlaceSnapshot::encode( LinkPlaces::read( $place ) );
			if ( null === $before ) {
				$this->unstored = true;
				continue;
			}
			if ( strlen( $before ) > $limit ) {
				$this->too_big[] = (string) $place['label'];
				continue;
			}
			if ( $bytes + strlen( $before ) > $limit ) {
				$this->left_out = true;
				break;
			}
			$bytes            += strlen( $before );
			$place['before']   = $before;
			$place['encoding'] = PlaceSnapshot::ENCODING;
			$places[]          = $place;
		}
		$this->kept = $places;
		return array(
			'old_url'    => $this->broken( $f ),
			'places'     => $places,
			'finding_id' => $f->id,
		);
	}

	/**
	 * The new address as it is written: an http(s) URL or a site path, cleaned (refusal() turned away the rest).
	 *
	 * @param array<string,mixed> $args Args.
	 */
	private static function new_url( array $args ): string {
		return (string) RedirectTarget::clean( (string) $args['new_url'] );
	}

	/**
	 * Replaces the address in every place.
	 *
	 * @param Finding             $f    Finding.
	 * @param array<string,mixed> $args Args.
	 */
	public function apply( Finding $f, array $args ): FixResult {
		$broken    = $this->broken( $f );
		$new       = self::new_url( $args );
		$capped    = $this->capped( $f );
		$written   = array();
		$elementor = false;
		if ( array() === $this->kept && array() !== $this->too_big ) {
			$this->memo = array();
			return new FixResult(
				false,
				sprintf(
					/* translators: %s: where the link is stored, such as "Post: About (content)". */
					__( '%s is too large for Strata to keep a copy for Undo, so it was left as it is. Change the link there by hand.', 'strata-site-audit' ),
					$this->too_big[0]
				)
			);
		}
		if ( $this->unstored || array() === $this->kept ) {
			$this->memo = array();
			return new FixResult( false, __( 'Strata could not keep a copy of the current values for Undo, so nothing was changed.', 'strata-site-audit' ) );
		}
		$left_out = $this->left_out;
		// The budget runs from the start of the fix, so the search and the writes together stay inside it.
		$deadline    = ( $this->began > 0.0 ? $this->began : microtime( true ) ) + ( null === self::$write_budget ? self::WRITE_SECONDS : self::$write_budget );
		$this->began = 0.0;
		foreach ( $this->kept as $i => $place ) {
			if ( array() !== $written && microtime( true ) >= $deadline ) {
				$left_out = true; // Places not written are not in `written`, so Undo skips them.
				break;
			}
			$value   = null;
			$current = null;
			try {
				$current = LinkPlaces::read( $place );
				if ( null === $current ) {
					continue;
				}
				$value = ( new ValueRewriter( $broken, $new, LinkPlaces::base( $place ) ) )->rewrite( $current );
				if ( $value === $current ) {
					continue;
				}
				PlaceSnapshot::note( $written, $i, $value );
				if ( ! LinkPlaces::write( $place, $value ) ) {
					$this->memo = array();
					if ( $elementor ) {
						RemoveGlobalFixer::clear_elementor_cache();
					}
					// Places changed so far stay changed; the snapshot (empty when nothing changed yet) lets
					// FixService log a partial, undoable action that covers exactly those places.
					return new FixResult(
						false,
						/* translators: %s: where the link is stored, such as "Post: About (content)". */
						sprintf( __( 'WordPress did not save the change to %s.', 'strata-site-audit' ), (string) $place['label'] ),
						array() === $written ? array() : array(
							'new_url' => $new,
							'written' => $written,
						)
					);
				}
				$now       = LinkPlaces::read( $place );
				$elementor = $elementor || ( 'postmeta' === $place['kind'] && '_elementor_data' === $place['key'] );
				if ( ! PlaceSnapshot::wrote( $written, $i, $value, $now ) ) {
					$this->memo = array();
					$stopped    = PlaceSnapshot::used_up( $place, $i, $now, $written, array( LinkPlaces::class, 'read' ), array( 'new_url' => $new ) );
					if ( $elementor ) {
						RemoveGlobalFixer::clear_elementor_cache();
					}
					return $stopped;
				}
			} catch ( \Throwable $e ) {
				// Places written so far stay written; the result lists them so Undo can put them back.
				$this->memo = array();
				if ( $elementor || ( 'postmeta' === $place['kind'] && '_elementor_data' === $place['key'] ) ) {
					RemoveGlobalFixer::clear_elementor_cache();
				}
				return PlaceSnapshot::stopped( $place, $i, $current, $value, null === $value ? null : LinkPlaces::read( $place ), $written, $e, array( 'new_url' => $new ) );
			}
		}
		if ( $elementor ) {
			RemoveGlobalFixer::clear_elementor_cache();
		}
		$this->memo = array();
		$count      = count( $written );
		if ( null !== $f->id ) {
			LinkPlaces::forget( (int) $f->id, $broken );
		}
		/* translators: %d: number of places. */
		$message = sprintf( _n( 'Link replaced in %d place.', 'Link replaced in %d places.', $count, 'strata-site-audit' ), $count );
		if ( $left_out ) {
			$message .= ' ' . __( 'Some places are left. Run Replace link again to carry on.', 'strata-site-audit' );
		} elseif ( $capped ) {
			$message .= ' ' . __( 'There may be more: the next scan finds any that are left.', 'strata-site-audit' );
		}
		if ( array() !== $this->too_big ) {
			$message .= ' ' . sprintf(
				/* translators: %s: where the link is stored, such as "Post: About (content)". */
				_n( 'Too large for Strata to keep a copy for Undo, so left as it is: %s. Change the link there by hand.', 'Too large for Strata to keep a copy for Undo, so left as they are: %s. Change the link there by hand.', count( $this->too_big ), 'strata-site-audit' ),
				PlaceSnapshot::names( $this->too_big )
			);
		}
		// The link is still in a place this run did not write: the finding stays open.
		$left_out = $left_out || array() !== $this->too_big;
		$result   = new FixResult(
			true,
			$message,
			array(
				'new_url' => $new,
				'written' => $written,
			)
		);
		// Places were left: the finding stays open, so the fix is offered again at once. Each run is its own Undo.
		$result->keep_open = $left_out && array() !== $written;
		return $result;
	}

	/**
	 * Puts back every place that still holds what the fix wrote. Post content and Elementor data edited since get
	 * the link swapped back inside them so the edits survive; any other place edited since is left as it is and
	 * named in the message.
	 *
	 * A place edited since that already holds its old link counts as back and is not named (holds_old()). That
	 * rule is by link count only: at least as many links to the old address as before the fix, and no more to the
	 * new address than before it. It cannot tell an earlier Undo's swap from the owner putting the old link back
	 * by hand (both are "back"), and it does not look at where in the value the links are, so a value in which a
	 * fixed link was removed and another link to the old address added elsewhere also counts as back. Nothing is
	 * written to such a place either way.
	 *
	 * @param array<string,mixed> $snapshot Snapshot.
	 */
	public function undo( array $snapshot ): FixResult {
		if ( ! isset( $snapshot['places'] ) ) {
			return $this->legacy_undo( $snapshot ); // Logged before places existed.
		}
		$unlisted = PlaceSnapshot::unlisted( $snapshot );
		if ( null !== $unlisted ) {
			return $unlisted;
		}
		$written   = (array) ( $snapshot['written'] ?? array() );
		$new_url   = (string) ( $snapshot['new_url'] ?? '' );
		$old_url   = (string) ( $snapshot['old_url'] ?? '' );
		$merged    = array();
		$left      = array();
		$failed    = array();
		$partial   = array();
		$elementor = false;
		$restored  = 0;
		foreach ( (array) $snapshot['places'] as $i => $place ) {
			if ( ! isset( $written[ $i ] ) ) {
				continue; // A partial fix never reached this place.
			}
			$place   = (array) $place;
			$current = LinkPlaces::read( $place );
			$is_el   = 'postmeta' === $place['kind'] && '_elementor_data' === $place['key'];
			$before  = PlaceSnapshot::decode( $place );
			$did     = PlaceSnapshot::put_back( $place, $current, (string) $written[ $i ], array( LinkPlaces::class, 'read' ) );
			if ( PlaceSnapshot::RESTORED === $did ) {
				$elementor = $elementor || $is_el;
				++$restored;
				continue;
			}
			if ( PlaceSnapshot::BACK === $did ) {
				continue;
			}
			if ( PlaceSnapshot::FAILED === $did ) {
				$failed[] = (string) $place['label'];
				continue;
			}
			if ( null !== $current && null !== $before && '' !== $new_url && '' !== $old_url && self::holds_old( $before, $current, $old_url, $new_url, LinkPlaces::base( $place ) ) ) {
				// Edited since, and the link is back at its old address already: an earlier Undo of this record
				// swapped it back (and stopped at another place), or the owner did. Nothing of the fix is left
				// here, so the place counts as back, the rule PlaceSnapshot::put_back() has for an exact copy.
				continue;
			}
			if ( null !== $current && null !== $before && '' !== $new_url && '' !== $old_url && ( 'post_content' === $place['kind'] || $is_el ) ) {
				// Edited since: swap back only the links the fix wrote, inside the current value, so the later
				// edits and links that already pointed at the new address survive. When the links themselves
				// changed since, Strata cannot tell which ones it wrote and leaves the place alone.
				// A written link whose surrounding text changed since may have been replaced by one the owner added
				// on purpose: it stays, and the place is named.
				$skipped = 0;
				$value   = LinkSwapBack::swap( $before, $current, $old_url, $new_url, LinkPlaces::base( $place ), (string) $written[ $i ], $skipped );
				if ( null !== $value ) {
					try {
						$saved = LinkPlaces::write( $place, $value );
					} catch ( \Throwable $e ) {
						$saved = LinkPlaces::took( $current, $value, LinkPlaces::read( $place ) );
					}
					if ( ! $saved ) {
						$failed[] = (string) $place['label'];
						continue;
					}
					$merged[]  = (int) $place['id'];
					$elementor = $elementor || $is_el;
					if ( $skipped > 0 ) {
						$partial[] = (string) $place['label'];
					}
					continue;
				}
			}
			$left[] = (string) $place['label'];
		}
		if ( $elementor ) {
			RemoveGlobalFixer::clear_elementor_cache();
		}
		$this->memo = array();
		$back       = $restored + count( $merged ); // Places that went back, exactly or with the link swapped back.
		$merged     = array_values( array_unique( $merged ) );
		$not_back   = PlaceSnapshot::not_back( $failed, $back );
		$pending    = ! empty( $snapshot['pending'] );
		if ( 0 === $back && ( array() !== $left || array() !== $failed ) ) {
			// Nothing went back: say so, and keep the action open so Undo can be tried again.
			$message = array() === $left
				? __( 'Nothing was restored.', 'strata-site-audit' )
				: sprintf(
					/* translators: %s: the places, such as "Post: About (content)". */
					__( 'Nothing was put back. These places changed after the fix and Strata cannot tell for certain which links it wrote, so it left them as they are: %s. Edit them by hand, or undo your later edits first.', 'strata-site-audit' ),
					PlaceSnapshot::names( $left )
				);
			$none          = new FixResult( false, $message . $not_back );
			$none->details = array(
				'merged'   => array(),
				'left'     => $left,
				'failed'   => $failed,
				'restored' => 0,
			);
			return $none;
		}
		if ( $pending && array() === $failed ) {
			// A fix that never finished: say how many places went back, and never "restored" for none.
			$message = PlaceSnapshot::interrupted( $back );
		} elseif ( array() === $failed ) {
			$message = __( 'Original link restored.', 'strata-site-audit' );
		} else {
			/* translators: %d: number of places. */
			$message = sprintf( _n( '%d place was put back.', '%d places were put back.', $back, 'strata-site-audit' ), $back ) . $not_back;
		}
		if ( array() !== $merged ) {
			$message .= ' ' . sprintf(
				/* translators: %d: number of posts. */
				_n( '%d post was edited after the fix; the link was swapped back inside it and the edits were kept.', '%d posts were edited after the fix; the link was swapped back inside them and the edits were kept.', count( $merged ), 'strata-site-audit' ),
				count( $merged )
			);
		}
		if ( array() !== $partial ) {
			$message .= ' ' . sprintf(
				/* translators: %s: the places, such as "Post: About (content)". */
				__( 'Some links were left pointing at the new address because the text around them changed after the fix: %s.', 'strata-site-audit' ),
				PlaceSnapshot::names( $partial )
			);
		}
		if ( array() !== $left ) {
			$message .= ' ' . sprintf(
				/* translators: 1: number of places, 2: where they are, such as "Setting: promo_bar". */
				_n( '%1$d place was edited after the fix and was left as it is: %2$s.', '%1$d places were edited after the fix and were left as they are: %2$s.', count( $left ), 'strata-site-audit' ),
				count( $left ),
				PlaceSnapshot::names( $left )
			);
		}
		if ( ! empty( $snapshot['finding_id'] ) && '' !== $old_url ) {
			LinkPlaces::forget( (int) $snapshot['finding_id'], $old_url );
		}
		// A place whose write failed keeps the action open, so Undo can be run again for it.
		$result          = new FixResult( array() === $failed, $message );
		$result->details = array(
			'merged'   => $merged,
			'left'     => $left,
			'failed'   => $failed,
			'partial'  => $partial,
			'restored' => $back,
		);
		return $result;
	}

	/**
	 * Whether a value edited after the fix already holds the old address everywhere the fix replaced it: it has
	 * at least as many links to the old address as before the fix, and no more links to the new address than it
	 * had then. A value the old address was taken out of, or one that still holds a link the fix wrote, does not.
	 *
	 * @param string $before  The value before the fix.
	 * @param string $current The value now.
	 * @param string $old     The address the fix replaced.
	 * @param string $wrote   The address the fix wrote.
	 * @param string $base    Address relative links resolve against.
	 */
	private static function holds_old( string $before, string $current, string $old, string $wrote, string $base ): bool {
		$is_old = new ValueRewriter( $old, $wrote, $base );
		$is_new = new ValueRewriter( $wrote, $old, $base );
		$count  = static function ( string $value ) use ( $is_old, $is_new, $base ): array {
			$n = array(
				'old' => 0,
				'new' => 0,
			);
			ValueRewriter::matching(
				static function ( string $raw ) use ( $is_old, $is_new, &$n ) {
					if ( $is_old->is_target( $raw ) ) {
						++$n['old'];
					} elseif ( $is_new->is_target( $raw ) ) {
						++$n['new'];
					}
					return null;
				},
				$base
			)->rewrite( $value );
			return $n;
		};
		$then   = $count( $before );
		$now    = $count( $current );
		return $then['old'] > 0 && $now['old'] >= $then['old'] && $now['new'] <= $then['new'];
	}

	/*
	 * Undo for actions logged before places existed (snapshot keys posts, menu and users). Kept so those
	 * actions can still be undone; new fixes never take this path.
	 */

	/**
	 * Sets a user's website field without esc_url_raw(), which would turn a /relative link into http:///relative.
	 *
	 * @param int    $id  User id.
	 * @param string $url New value.
	 */
	private static function set_user_url( int $id, string $url ): void {
		global $wpdb;
		$wpdb->update( $wpdb->users, array( 'user_url' => $url ), array( 'ID' => $id ) );
		clean_user_cache( $id );
	}

	/**
	 * The address relative links in a post resolve against: its permalink, or the home page for templates
	 * and blocks that show on many pages.
	 *
	 * @param int $id Post id.
	 */
	private function base( int $id ): string {
		return in_array( get_post_type( $id ), LinkPlaces::SHARED_TYPES, true ) ? home_url( '/' ) : (string) get_permalink( $id );
	}

	/**
	 * Whether a raw URL points at the broken URL.
	 *
	 * @param string $raw    Raw value.
	 * @param string $broken Broken absolute URL.
	 * @param string $base   Base URL.
	 */
	private function same( string $raw, string $broken, string $base ): bool {
		$n = new UrlNormalizer( home_url( '/' ) );
		return null !== $n->normalize( $raw, $base ) && $n->normalize( $raw, $base ) === $n->normalize( $broken, $base );
	}

	/**
	 * Content with matching href/src values replaced.
	 *
	 * @param string $content Content.
	 * @param string $broken  Broken URL.
	 * @param string $new     New URL.
	 * @param string $base    Base URL.
	 */
	private function replace_html( string $content, string $broken, string $new, string $base ): string {
		return (string) preg_replace_callback(
			'/\b(href|src)=(["\'])(.*?)\2/i',
			function ( $m ) use ( $broken, $new, $base ) {
				return $this->same( html_entity_decode( $m[3], ENT_QUOTES | ENT_HTML5 ), $broken, $base ) ? $m[1] . '=' . $m[2] . esc_attr( $new ) . $m[2] : $m[0];
			},
			$content
		);
	}

	/**
	 * Elementor data with matching url fields replaced.
	 *
	 * @param mixed  $node   Decoded data.
	 * @param string $broken Broken URL.
	 * @param string $new    New URL.
	 * @param string $base   Base URL.
	 * @return mixed
	 */
	private function replace_elementor( $node, string $broken, string $new, string $base ) {
		if ( ! is_array( $node ) ) {
			return $node;
		}
		foreach ( $node as $k => $v ) {
			if ( 'url' === $k && is_string( $v ) && $this->same( $v, $broken, $base ) ) {
				$node[ $k ] = $new;
			} elseif ( is_array( $v ) ) {
				$node[ $k ] = $this->replace_elementor( $v, $broken, $new, $base );
			}
		}
		return $node;
	}

	/**
	 * Decoded Elementor data or null.
	 *
	 * @param int $post_id Post.
	 * @return array<mixed>|null
	 */
	private function elementor_data( int $post_id ): ?array {
		$raw = get_post_meta( $post_id, '_elementor_data', true );
		if ( is_array( $raw ) ) {
			return $raw;
		}
		if ( ! is_string( $raw ) || '' === $raw ) {
			return null;
		}
		$d = json_decode( $raw, true );
		return is_array( $d ) ? $d : null;
	}

	/**
	 * Fingerprint of a post's content and Elementor data, used to tell whether it changed after a fix.
	 *
	 * @param int $id Post id.
	 */
	private function state_hash( int $id ): string {
		$raw = get_post_meta( $id, '_elementor_data', true );
		return md5( (string) get_post_field( 'post_content', $id, 'raw' ) . '|' . ( is_string( $raw ) ? $raw : (string) wp_json_encode( $raw ) ) );
	}

	/**
	 * Restores content and Elementor data exactly (legacy snapshot).
	 *
	 * @param array<string,mixed> $snapshot Snapshot.
	 */
	private function legacy_undo( array $snapshot ): FixResult {
		$legacy  = ! array_key_exists( 'after', $snapshot ); // Logged before fingerprints existed.
		$after   = (array) ( $snapshot['after'] ?? array() );
		$new_url = (string) ( $snapshot['new_url'] ?? '' );
		$old_url = (string) ( $snapshot['old_url'] ?? '' );
		$merged  = array();
		foreach ( (array) $snapshot['posts'] as $p ) {
			$id = (int) $p['post_id'];
			if ( ! get_post( $id ) ) {
				continue;
			}
			if ( ! $legacy && ! isset( $after[ $id ] ) ) {
				// A partial fix never reached this post: there is nothing to undo in it.
				continue;
			}
			$unchanged = $legacy || $after[ $id ] === $this->state_hash( $id );
			if ( $unchanged ) {
				// Nothing happened since the fix: put the exact original back.
				if ( get_post( $id )->post_content !== $p['post_content'] ) {
					wp_update_post(
						array(
							'ID'           => $id,
							'post_content' => wp_slash( (string) $p['post_content'] ),
						)
					);
				}
				if ( null !== $p['elementor_data'] ) {
					update_post_meta( $id, '_elementor_data', wp_slash( (string) $p['elementor_data'] ) );
					ElementorData::clear_post_css( $id );
				}
				continue;
			}
			// Edited since (or an action logged before fingerprints existed): swap the link back
			// inside the current content so the later edits survive.
			$merged[] = $id;
			if ( '' === $new_url || '' === $old_url ) {
				continue;
			}
			$base    = $this->base( $id );
			$current = (string) get_post_field( 'post_content', $id, 'raw' );
			$content = $this->replace_html( $current, $new_url, $old_url, $base );
			if ( $content !== $current ) {
				wp_update_post(
					array(
						'ID'           => $id,
						'post_content' => wp_slash( $content ),
					)
				);
			}
			$data = $this->elementor_data( $id );
			if ( null !== $data ) {
				$updated = $this->replace_elementor( $data, $new_url, $old_url, $base );
				if ( $updated !== $data ) {
					update_post_meta( $id, '_elementor_data', wp_slash( (string) wp_json_encode( $updated ) ) );
					ElementorData::clear_post_css( $id );
				}
			}
		}
		// Menu items and profiles go back only while they still hold what the fix wrote; a later edit wins.
		foreach ( (array) ( $snapshot['menu'] ?? array() ) as $item => $old ) {
			$written = (string) ( $snapshot['menu_after'][ $item ] ?? $new_url );
			if ( get_post( (int) $item ) && get_post_meta( (int) $item, '_menu_item_url', true ) === $written ) {
				update_post_meta( (int) $item, '_menu_item_url', (string) $old );
			}
		}
		foreach ( (array) ( $snapshot['users'] ?? array() ) as $user_id => $old ) {
			$user    = get_userdata( (int) $user_id );
			$written = (array) ( $snapshot['users_after'][ $user_id ] ?? array() );
			if ( ! $user ) {
				continue;
			}
			if ( null !== ( $old['url'] ?? null ) && ( $written['url'] ?? null ) === $user->user_url ) {
				self::set_user_url( (int) $user_id, (string) $old['url'] );
			}
			if ( null !== ( $old['description'] ?? null ) && ( $written['description'] ?? null ) === get_user_meta( (int) $user_id, 'description', true ) ) {
				update_user_meta( (int) $user_id, 'description', (string) $old['description'] );
			}
		}
		RemoveGlobalFixer::clear_elementor_cache();
		$this->memo = array();
		$message    = __( 'Original link restored.', 'strata-site-audit' );
		if ( array() !== $merged ) {
			$message .= ' ' . sprintf(
				/* translators: %d: number of posts. */
				_n( '%d post was edited after the fix; the link was swapped back inside it and the edits were kept.', '%d posts were edited after the fix; the link was swapped back inside them and the edits were kept.', count( $merged ), 'strata-site-audit' ),
				count( $merged )
			);
		}
		$result          = new FixResult( true, $message );
		$result->details = array( 'merged' => $merged );
		return $result;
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
		// One page the old address was found on: it must be in no link of that page any more.
		return '' === $page ? null : array(
			'url'    => $page,
			'kind'   => LiveVerify::NO_LINK,
			'needle' => $this->broken( $f ),
		);
	}
}
