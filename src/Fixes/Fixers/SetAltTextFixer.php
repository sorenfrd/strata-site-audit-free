<?php
/**
 * Saves alt text on an image attachment.
 *
 * @package Strata
 */

namespace Strata\Fixes\Fixers;

defined( 'ABSPATH' ) || exit;

use Strata\Analysis\LinkPlaces;
use Strata\Contracts\Fixer;
use Strata\Contracts\VerifiableFixer;
use Strata\Fixes\LiveVerify;
use Strata\Domain\Finding;
use Strata\Domain\FixResult;
use Strata\Fixes\PlaceSnapshot;

/**
 * Sets _wp_attachment_image_alt and fills the empty alt of the saved img tags that show the image. Each page it
 * changes is copied before it is written and named in the Undo record first (see PlaceSnapshot); Undo puts the
 * alt text back, and a page back only while it still holds what the fix wrote.
 *
 * Pages are written for the same few seconds as the other place fixers. A run that stops there is a partial fix:
 * the finding stays open and the image is marked with the number of pages left (LEFT). While the mark is there
 * the next run asks for no text: it carries on with the saved alt text, whatever is typed, under an Undo record
 * of its own (`continued`). The record of the run that set the alt text is the one that puts it back.
 *
 * The saved alt text a run carries on with is read from the attachment, where another plugin or an editor may
 * have written it: it is handled exactly like typed text (clean(), then fill()), never written as it is.
 */
class SetAltTextFixer implements Fixer, VerifiableFixer {
	const META = '_wp_attachment_image_alt';
	const MAX  = 250;

	/**
	 * Post meta on the attachment: how many pages a run that stopped still has to do. Written when a run ends
	 * with pages left, removed when a run ends with none and when the fix is undone back to no alt text; a scan
	 * only reads it. WordPress deletes it with the attachment, and uninstall removes every one.
	 */
	const LEFT = '_strata_alt_left';

	/**
	 * What the last snapshot planned, with the image and text it planned for (see plan_for()): the pages apply
	 * writes (`kept`), the pages that wait for the next run because the Undo record was full (`waiting`), the
	 * pages whose own copy is too large for any Undo record (`too_big`), and whether the run carries on from an
	 * earlier one (`continued`). The container hands every caller the same fixer, so apply uses this only for the
	 * same image and text and plans for itself otherwise. Null once apply has used it.
	 *
	 * @var array<string,mixed>|null
	 */
	private $plan = null;

	/**
	 * The pages can_apply() found left for a run that carries on, with the image and text it asked about, for the
	 * snapshot that follows it in the same fix: the pages are searched for once. Null when it did not look.
	 *
	 * @var array{key:string,kept:array<int,array<string,mixed>>,waiting:int,too_big:int}|null
	 */
	private $found = null;

	public function type(): string {
		return 'set-alt-text';
	}

	/**
	 * Why the input cannot be used, or null.
	 *
	 * @param Finding              $f    Finding.
	 * @param array<string, mixed> $args alt.
	 */
	public function refusal( Finding $f, array $args ): ?string {
		$id = self::attachment( $f );
		if ( self::left( $id ) > 0 ) {
			// The run carries on with the saved text: none is asked for. Another plugin or an editor may have
			// saved a longer text than Strata takes when it is typed; that one is not carried to the pages.
			return mb_strlen( self::saved( $id ) ) > self::MAX
				? __( 'The saved alt text is longer than 250 characters. Shorten it in the Media Library, then finish.', 'strata-site-audit' )
				: null;
		}
		$alt = self::clean( $args );
		if ( '' === $alt || mb_strlen( $alt ) > self::MAX ) {
			return __( 'Enter alt text of up to 250 characters.', 'strata-site-audit' );
		}
		return null;
	}

	/**
	 * How many pages a run that stopped left for the next one: the mark on the image, while the image still has
	 * the alt text that run saved. 0 for an image that is not half done. One cached meta read, no search.
	 *
	 * @param int $id Attachment id.
	 */
	public static function left( int $id ): int {
		if ( $id <= 0 ) {
			return 0;
		}
		$left = get_post_meta( $id, self::LEFT, true );
		return is_numeric( $left ) && (int) $left > 0 && '' !== self::saved( $id ) ? (int) $left : 0;
	}

	/**
	 * The attachment's saved alt text, cleaned like typed text.
	 *
	 * @param int $id Attachment id.
	 */
	private static function saved( int $id ): string {
		return self::clean( array( 'alt' => get_post_meta( $id, self::META, true ) ) );
	}

	/**
	 * The text a run uses: the saved alt text while the image is marked half done (what is typed is ignored
	 * then), the typed text otherwise.
	 *
	 * @param int                  $id   Attachment id.
	 * @param array<string, mixed> $args alt.
	 */
	private static function text( int $id, array $args ): string {
		return self::left( $id ) > 0 ? self::saved( $id ) : self::clean( $args );
	}

	/**
	 * While the image has no alt text, and while it is marked half done (a run that stopped saved the text and
	 * left pages): then with any text or none, and without a search, so a list or a preview never pays for one.
	 * An image with alt text and no mark is already resolved, unless exactly that text is asked for and a page
	 * still shows the image without it (alt text set in the library, then carried to the pages): the pages are
	 * searched for only in that case.
	 *
	 * @param Finding              $f    Finding.
	 * @param array<string, mixed> $args alt.
	 */
	public function can_apply( Finding $f, array $args ): bool {
		$id          = self::attachment( $f );
		$this->found = null;
		if ( $id <= 0 || 'attachment' !== get_post_type( $id ) ) {
			return false;
		}
		$now = trim( (string) get_post_meta( $id, self::META, true ) );
		if ( '' === $now || self::left( $id ) > 0 ) {
			return true;
		}
		$alt = self::clean( $args );
		if ( '' === $alt || $now !== $alt ) {
			return false;
		}
		$this->found = array( 'key' => $id . '|' . $alt ) + $this->pages( $id, $alt );
		return array() !== $this->found['kept'];
	}

	/**
	 * The pages that show the image without alt text now, each with its exact content (as many as fit the Undo
	 * record), and how many were left out because their copy would not fit: `waiting` for the pages that would
	 * fit a record of their own (only the pages before them filled this one, so the next run takes them), and
	 * `too_big` for the pages whose copy alone is over the limit (no run can take those). A page that already
	 * has the text on every tag of the image is not among them, so a run that carries on never writes a page twice.
	 *
	 * @param int    $id  Attachment id.
	 * @param string $alt Alt text.
	 * @return array{kept:array<int,array<string,mixed>>,waiting:int,too_big:int}
	 */
	private function pages( int $id, string $alt ): array {
		$kept    = array();
		$waiting = 0;
		$too_big = 0;
		$bytes   = 0;
		$limit   = PlaceSnapshot::byte_limit( PlaceRemovalFixer::SNAPSHOT_BYTES, PlaceRemovalFixer::$packet_limit ); // The seam of the other place fixers pins the packet size in tests.
		foreach ( \Strata\Analysis\LiveMediaUse::posts( array( $id ) ) as $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post instanceof \WP_Post || 'revision' === $post->post_type ) {
				continue;
			}
			$place   = array(
				'kind'  => 'post_content',
				'id'    => (int) $post_id,
				'key'   => '',
				/* translators: %s: the title of a page or post. */
				'label' => sprintf( __( 'Post: %s (content)', 'strata-site-audit' ), '' === trim( $post->post_title ) ? (string) $post_id : $post->post_title ),
			);
			$content = LinkPlaces::read( $place );
			if ( null === $content || self::fill( $content, $id, $alt ) === $content ) {
				continue;
			}
			$before = PlaceSnapshot::encode( $content );
			if ( null === $before || strlen( $before ) > $limit ) {
				++$too_big; // Left as it is: no copy of it fits an Undo record.
				continue;
			}
			if ( $bytes + strlen( $before ) > $limit ) {
				++$waiting; // It fits a record, just not this one: the next run copies and writes it.
				continue;
			}
			$bytes            += strlen( $before );
			$place['before']   = $before;
			$place['encoding'] = PlaceSnapshot::ENCODING;
			$kept[]            = $place;
		}
		return array(
			'kept'    => $kept,
			'waiting' => $waiting,
			'too_big' => $too_big,
		);
	}

	/**
	 * What Undo needs: the attachment's alt text before, the alt text the fix sets, and every page it will change
	 * with its exact content before (as many as fit the Undo record). A run that carries on from an earlier one
	 * (the image already has this alt text) says so with `continued`: it never sets the alt text, so its Undo
	 * puts back its pages and leaves the alt text to the record of the run that set it. Such a record also keeps
	 * the mark the image had before the run (`left_before`), which its Undo writes back.
	 *
	 * @param Finding              $f    Finding.
	 * @param array<string, mixed> $args alt.
	 * @return array<string,mixed>
	 */
	public function snapshot( Finding $f, array $args ): array {
		$id          = self::attachment( $f );
		$alt         = self::text( $id, $args );
		$found       = null !== $this->found && $this->found['key'] === $id . '|' . $alt ? $this->found : null;
		$this->found = null;
		$this->plan  = $this->plan_for( $id, $alt, $found );
		return self::record( $id, $alt, $this->plan );
	}

	/**
	 * What a run will do, decided before anything is written.
	 *
	 * @param int                      $id    Attachment id.
	 * @param string                   $alt   The text the run uses.
	 * @param array<string,mixed>|null $found Pages already searched for (see $found), or null to search now.
	 * @return array{key:string,kept:array<int,array<string,mixed>>,waiting:int,too_big:int,continued:bool,finishing:bool,old:string,existed:bool,left_before:int}
	 */
	private function plan_for( int $id, string $alt, ?array $found ): array {
		$found     = null !== $found ? $found : $this->pages( $id, $alt );
		$old       = get_post_meta( $id, self::META, true );
		$old       = is_scalar( $old ) ? (string) $old : '';
		$finishing = self::left( $id ) > 0;
		$before    = get_post_meta( $id, self::LEFT, true );
		return array(
			'key'         => $id . '|' . $alt,
			'kept'        => $found['kept'],
			'waiting'     => (int) $found['waiting'],
			'too_big'     => (int) $found['too_big'],
			'continued'   => '' !== $alt && ( $finishing || trim( $old ) === $alt ),
			'finishing'   => $finishing,
			'old'         => $old,
			'existed'     => metadata_exists( 'post', $id, self::META ),
			'left_before' => is_numeric( $before ) ? max( 0, (int) $before ) : 0,
		);
	}

	/**
	 * The Undo record of a plan.
	 *
	 * @param int                 $id   Attachment id.
	 * @param string              $alt  Alt text the run uses.
	 * @param array<string,mixed> $plan The plan (see plan_for()).
	 * @return array<string,mixed>
	 */
	private static function record( int $id, string $alt, array $plan ): array {
		$out = array(
			'attachment_id' => $id,
			'existed'       => $plan['existed'],
			'old'           => $plan['old'],
			'alt_set'       => $alt,
			'places'        => $plan['kept'],
		);
		if ( $plan['continued'] ) {
			$out['continued']   = true;
			$out['left_before'] = $plan['left_before'];
		}
		return $out;
	}

	public function apply( Finding $f, array $args ): FixResult {
		$id  = self::attachment( $f );
		$alt = self::text( $id, $args );
		// The plan of the snapshot just before, when it was made for this image and text. Any other call (apply
		// with no snapshot, or after a snapshot of another image) plans here, and its result carries the record,
		// so the pages it writes are the pages Undo knows.
		$plan       = $this->plan;
		$this->plan = null;
		$own        = array();
		if ( null === $plan || $plan['key'] !== $id . '|' . $alt ) {
			$plan = $this->plan_for( $id, $alt, null );
			$own  = self::record( $id, $alt, $plan );
		}
		if ( $plan['finishing'] && array() === $plan['kept'] && 0 === $plan['too_big'] ) {
			// The mark said pages were left and none is (they were edited, or deleted, since): nothing to do.
			// With only pages too large to copy left, the run goes on and says so, as a first run does.
			delete_post_meta( $id, self::LEFT );
			return FixResult::already_resolved();
		}
		// A finish uses the saved text whatever is sent; when another text was sent the result says so.
		$typed   = self::clean( $args );
		$ignored = $plan['finishing'] && '' !== $typed && $typed !== $alt;
		if ( ! $plan['continued'] ) {
			update_post_meta( $id, self::META, wp_slash( $alt ) );
		}
		// Saved img tags keep their own alt: fill the ones left empty, or the page still shows none. A page that
		// cannot be written is left as it is; the alt text itself is saved either way.
		$written  = array();
		$failed   = 0;
		$todo     = $plan['waiting']; // Pages for the next run: no room in this Undo record, or no time left.
		$deadline = microtime( true ) + ( null === PlaceRemovalFixer::$write_budget ? PlaceRemovalFixer::WRITE_SECONDS : PlaceRemovalFixer::$write_budget );
		foreach ( $plan['kept'] as $i => $place ) {
			// The same time for writing as the other place fixers: an image on hundreds of pages must not run
			// the request past the host's limit. Pages not reached are counted, never named in `written`: the
			// finding stays open for them and the next run writes them.
			if ( array() !== $written && microtime( true ) >= $deadline ) {
				++$todo;
				continue;
			}
			$current = null;
			$value   = null;
			try {
				$current = LinkPlaces::read( $place );
				if ( null === $current ) {
					continue;
				}
				$value = self::fill( $current, $id, $alt );
				if ( $value === $current ) {
					continue;
				}
				PlaceSnapshot::note( $written, $i, $value );
				if ( ! LinkPlaces::write( $place, $value ) ) {
					++$failed;
					continue;
				}
				$now = LinkPlaces::read( $place );
				if ( ! PlaceSnapshot::wrote( $written, $i, $value, $now ) ) {
					// The record did not take the page (an Undo of it ran meanwhile, or it could not be updated):
					// the page goes back and the run stops here. It writes nothing more: not the alt text and not
					// the mark for pages left, which are as that Undo left them.
					return PlaceSnapshot::used_up( $place, $i, $now, $written, array( LinkPlaces::class, 'read' ), $own );
				}
			} catch ( \Throwable $e ) {
				// A save hook can throw after WordPress stored the page: judged by the stored row.
				$now = LinkPlaces::read( $place );
				if ( null !== $value && LinkPlaces::took( $current, $value, $now ) ) {
					$written[ $i ] = PlaceSnapshot::fingerprint( $now );
				} else {
					++$failed;
				}
			}
		}
		$out = new FixResult( true, __( 'Alt text saved.', 'strata-site-audit' ), $own + array( 'written' => $written ) );
		if ( array() !== $written ) {
			$out->message .= ' ' . sprintf(
				/* translators: %d: number of pages. */
				_n( 'It was also added where the image shows without alt text, on %d page.', 'It was also added where the image shows without alt text, on %d pages.', count( $written ), 'strata-site-audit' ),
				count( $written )
			);
		}
		if ( $todo > 0 ) {
			$out->message .= ' ' . sprintf(
				/* translators: %d: number of pages. */
				_n( '%d page is left. Use Finish adding alt text to do the rest.', '%d pages are left. Use Finish adding alt text to do the rest.', $todo, 'strata-site-audit' ),
				$todo
			);
			// A partial fix: the finding stays open, so the fix is offered again at once. Each run is its own Undo.
			// The mark on the image says so past this request: the next run needs no text, and a scan in between
			// keeps the finding.
			$out->keep_open = true;
			update_post_meta( $id, self::LEFT, $todo );
		} else {
			delete_post_meta( $id, self::LEFT );
		}
		if ( $ignored ) {
			$out->message .= ' ' . __( 'The alt text already saved was used, not the new text.', 'strata-site-audit' );
		}
		// Only what no run can do is for the person: a page that would not save, or one too large to copy at all.
		$left = $failed + $plan['too_big'];
		if ( $left > 0 ) {
			$out->message .= ' ' . sprintf(
				/* translators: %d: number of pages. */
				_n( '%d page was left as it is: edit it by hand.', '%d pages were left as they are: edit them by hand.', $left, 'strata-site-audit' ),
				$left
			);
		}
		return $out;
	}

	/**
	 * The content with this alt text in every img tag that shows the attachment and has no alt text. Only real
	 * tags are visited (WP_HTML_Tag_Processor skips comments, script, style, textarea and attribute values), and the
	 * processor rewrites just the alt attribute, so nothing else in the tag or the content changes and the text never
	 * goes through a pattern replacement string.
	 *
	 * @param string $content Raw post content.
	 * @param int    $id      Attachment id.
	 * @param string $alt     Alt text.
	 */
	public static function fill( string $content, int $id, string $alt ): string {
		// The processor writes a plain token, and the escaped text replaces it as a string: how a processor escapes
		// a value differs between WordPress versions, and the text must be esc_attr() of the typed text on all.
		$token = 'strata-alt-' . md5( uniqid( '', true ) );
		$tags  = new \WP_HTML_Tag_Processor( $content );
		$set   = false;
		while ( $tags->next_tag( array( 'tag_name' => 'img' ) ) ) {
			$has = $tags->get_attribute( 'alt' );
			if ( ( null !== $has && true !== $has && '' !== trim( $has ) ) || ! self::shows( $tags, $id ) ) {
				continue;
			}
			$set = $tags->set_attribute( 'alt', $token ) || $set;
		}
		if ( ! $set || false !== strpos( $content, $token ) ) {
			return $content;
		}
		return self::comments( str_replace( $token, esc_attr( $alt ), $tags->get_updated_html() ), $id, $alt );
	}

	/**
	 * The content with the alt text also in the comment of each block that keeps it there. Some blocks of other
	 * plugins write the alt text of their image twice, in the tag and in the attributes of their block comment
	 * (Spectra's Image keeps `alt` beside `id`; Spectra's Info Box and Kadence's Info Box keep an object with
	 * `id`, `url` and `alt`). A tag that was given a text under a comment that still says none is a block the
	 * editor calls invalid, and its "recovery" puts the empty text back.
	 *
	 * For a block that is not WordPress's own and whose own markup shows the image with the text just written:
	 * every object in its attributes that names the attachment by `id` and holds an empty `alt` gets the text,
	 * and the attributes themselves get an `alt` when they name the attachment and hold none. A block that
	 * reads its alt text from the tag ignores the extra attribute. WordPress's own blocks read it from the tag
	 * alone and their comments are never changed, but for Cover, which keeps `alt` in its comment too
	 * (CORE_WITH_ALT; tried in the block editor of WordPress 7.1).
	 *
	 * @param string $content Content with the tags already filled.
	 * @param int    $id      Attachment id.
	 * @param string $alt     Alt text.
	 */
	/** Blocks of WordPress that keep the alt text of their image in the block comment: Cover, for its image tag. */
	const CORE_WITH_ALT = array( 'cover', 'core/cover' );

	private static function comments( string $content, int $id, string $alt ): string {
		if ( false === strpos( $content, '<!-- wp:' ) ) {
			return $content;
		}
		// The block comment grammar core's parser uses (WP_Block_Parser::next_token()).
		$re = '/<!--\s+(?P<closer>\/)?wp:(?P<namespace>[a-z][a-z0-9_-]*\/)?(?P<name>[a-z][a-z0-9_-]*)\s+(?P<attrs>{(?:(?:[^}]+|}+(?=})|(?!}\s+\/?-->).)*+)?}\s+)?(?P<void>\/)?-->/s';
		if ( ! preg_match_all( $re, $content, $tokens, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return $content;
		}
		$stack = array();
		$spans = array();
		foreach ( $tokens as $t ) {
			$name  = (string) $t['namespace'][0] . $t['name'][0];
			$start = (int) $t[0][1];
			$end   = $start + strlen( $t[0][0] );
			if ( '' !== (string) $t['closer'][0] ) {
				while ( array() !== $stack ) {
					$open = array_pop( $stack );
					if ( $open['name'] === $name ) {
						$open['inner_end'] = $start;
						$spans[]           = $open;
						break;
					}
				}
				continue;
			}
			if ( '' !== (string) ( $t['void'][0] ?? '' ) ) {
				continue; // No markup of its own to hold a tag.
			}
			$stack[] = array(
				'name'  => $name,
				'inner' => $end,
				'attrs' => isset( $t['attrs'][0] ) && '' !== trim( (string) $t['attrs'][0] ) ? array( (int) $t['attrs'][1], (string) $t['attrs'][0] ) : null,
			);
		}
		$changes = array();
		foreach ( $spans as $span ) {
			$core = false === strpos( $span['name'], '/' ) || 0 === strpos( $span['name'], 'core/' );
			if ( null === $span['attrs'] || ( $core && ! in_array( $span['name'], self::CORE_WITH_ALT, true ) ) ) {
				continue;
			}
			// The block's own markup: what is between its comments, without the blocks inside it.
			$own = substr( $content, $span['inner'], $span['inner_end'] - $span['inner'] );
			foreach ( $spans as $child ) {
				if ( $child !== $span && $child['inner'] > $span['inner'] && $child['inner_end'] < $span['inner_end'] ) {
					$own = str_replace( substr( $content, $child['inner'], $child['inner_end'] - $child['inner'] ), '', $own );
				}
			}
			$filled = false;
			$tags   = new \WP_HTML_Tag_Processor( $own );
			while ( ! $filled && $tags->next_tag( array( 'tag_name' => 'img' ) ) ) {
				$filled = $alt === $tags->get_attribute( 'alt' ) && self::shows( $tags, $id );
			}
			$attrs = $filled ? json_decode( trim( $span['attrs'][1] ) ) : null;
			if ( ! $attrs instanceof \stdClass || ! self::name_it( $attrs, $id, $alt, true ) ) {
				continue;
			}
			$changes[] = array( $span['attrs'][0], strlen( $span['attrs'][1] ), \Strata\Analysis\ReferenceRemover::block_attrs( $attrs ) . ' ' );
		}
		usort(
			$changes,
			static function ( $a, $b ) {
				return $b[0] <=> $a[0];
			}
		);
		foreach ( $changes as $c ) {
			$content = substr( $content, 0, $c[0] ) . $c[2] . substr( $content, $c[0] + $c[1] );
		}
		return $content;
	}

	/**
	 * Writes the alt text into block attributes wherever they name the attachment with no text: an object with
	 * this `id` and an empty `alt`, at any depth, and the attributes themselves when they have this `id` and
	 * no `alt` at all. Returns whether anything was written.
	 *
	 * @param mixed  $value Attributes, or a part of them.
	 * @param int    $id    Attachment id.
	 * @param string $alt   Alt text.
	 * @param bool   $top   Whether this is the attributes themselves.
	 */
	private static function name_it( $value, int $id, string $alt, bool $top = false ): bool {
		$changed = false;
		if ( $value instanceof \stdClass ) {
			if ( isset( $value->id ) && is_scalar( $value->id ) && (int) $value->id === $id ) {
				if ( property_exists( $value, 'alt' ) ) {
					if ( is_string( $value->alt ) && '' === trim( $value->alt ) ) {
						$value->alt = $alt;
						$changed    = true;
					}
				} elseif ( $top ) {
					$value->alt = $alt;
					$changed    = true;
				}
			}
			foreach ( get_object_vars( $value ) as $inner ) {
				$changed = self::name_it( $inner, $id, $alt ) || $changed;
			}
		} elseif ( is_array( $value ) ) {
			foreach ( $value as $inner ) {
				$changed = self::name_it( $inner, $id, $alt ) || $changed;
			}
		}
		return $changed;
	}

	/**
	 * Whether the img tag the processor is at shows this attachment, by the rule the media scan reads tags with
	 * (MediaReferences::shown_attachment()): its one image class, or its address when it has no image class. A
	 * tag can carry the image classes of several attachments (copied from another image, then pointed at this
	 * one): the file it loads then says which of them it shows, and a tag whose file is of none of them is left
	 * alone.
	 *
	 * @param \WP_HTML_Tag_Processor $tag Processor at an img tag.
	 * @param int                    $id  Attachment id.
	 */
	private static function shows( \WP_HTML_Tag_Processor $tag, int $id ): bool {
		$class = $tag->get_attribute( 'class' );
		$ids   = is_string( $class ) && preg_match_all( '/(?<![\w-])wp-image-(\d+)(?![\w-])/', $class, $c ) ? array_map( 'intval', $c[1] ) : array();
		// With one image class the address is never looked up: the class alone decides, and it must be this image.
		if ( array() !== $ids && ! in_array( $id, $ids, true ) ) {
			return false;
		}
		$src = $tag->get_attribute( 'src' );
		return \Strata\Analysis\MediaReferences::shown_attachment( $ids, is_string( $src ) ? $src : '' ) === $id;
	}

	/**
	 * Puts back what the fix changed, but only where it still holds what the fix wrote: a page or the alt text
	 * changed since is left as it is and named. A record the fix never finished puts back only the pages it
	 * named, and the alt text if the fix got as far as setting it. A record of a run that carried on from an
	 * earlier one (`continued`) puts back its pages only: it never set the alt text, so in whichever order the
	 * two are undone the pages each wrote go back and the alt text goes back with the run that set it.
	 *
	 * The mark of a half done image (LEFT) follows: Undo of a `continued` record writes back the count the image
	 * had before that run, while the image still has alt text to carry on with; Undo that takes the alt text
	 * away removes the mark, as there is no text left to finish with.
	 *
	 * @param array<string,mixed> $snapshot Snapshot.
	 */
	public function undo( array $snapshot ): FixResult {
		// Only a record that lists pages can be unlisted; the oldest ones kept just the alt text. A record with
		// `tags` and no `places` whose request died (no `written`, no `pending`, not `partial`) is on purpose not
		// asked here: undo_tags() below puts its tags back as it always did.
		$unlisted = isset( $snapshot['places'] ) || ! empty( $snapshot['partial'] ) ? PlaceSnapshot::unlisted( $snapshot ) : null;
		if ( null !== $unlisted ) {
			return $unlisted;
		}
		$written  = is_array( $snapshot['written'] ?? null ) ? $snapshot['written'] : array();
		$left     = array();
		$failed   = array();
		$restored = 0;
		$gone     = 0;
		foreach ( (array) ( $snapshot['places'] ?? array() ) as $i => $place ) {
			if ( ! isset( $written[ $i ] ) ) {
				continue; // The fix never reached this page.
			}
			$place = (array) $place;
			$did   = PlaceSnapshot::put_back( $place, LinkPlaces::read( $place ), (string) $written[ $i ], array( LinkPlaces::class, 'read' ) );
			if ( PlaceSnapshot::RESTORED === $did ) {
				++$restored;
			} elseif ( PlaceSnapshot::FAILED === $did ) {
				$failed[] = (string) $place['label'];
			} elseif ( PlaceSnapshot::LEFT === $did ) {
				$left[] = (string) $place['label'];
			}
		}
		if ( isset( $snapshot['tags'] ) ) {
			$this->undo_tags( (array) $snapshot['tags'], $restored, $left, $failed, $gone );
		}
		$id = (int) ( $snapshot['attachment_id'] ?? 0 );
		if ( ! empty( $snapshot['continued'] ) ) {
			if ( array_key_exists( 'left_before', $snapshot ) ) {
				$before = (int) $snapshot['left_before'];
				if ( $before > 0 && '' !== self::saved( $id ) ) {
					update_post_meta( $id, self::LEFT, $before );
				} else {
					delete_post_meta( $id, self::LEFT );
				}
			}
			return self::with_gone( PlaceSnapshot::undone( __( 'Image tags restored.', 'strata-site-audit' ), $restored, $left, $failed, ! empty( $snapshot['pending'] ) ), $gone );
		}
		$current = (string) get_post_meta( $id, self::META, true );
		// Records logged before `alt_set` kept the text in `written`; older ones kept nothing and are put back as before.
		$set     = $snapshot['alt_set'] ?? ( is_string( $snapshot['written'] ?? null ) ? $snapshot['written'] : null );
		$existed = ! empty( $snapshot['existed'] );
		$exists  = metadata_exists( 'post', $id, self::META );
		$old     = (string) ( $snapshot['old'] ?? '' );
		$changed = false;
		$alt_in  = false;
		if ( null === $set || $current === (string) $set ) {
			$alt_in = true;
			if ( $existed ) {
				update_post_meta( $id, self::META, wp_slash( (string) ( $snapshot['old'] ?? '' ) ) );
			} else {
				delete_post_meta( $id, self::META );
			}
			delete_post_meta( $id, self::LEFT );
			++$restored;
		} elseif ( $existed !== $exists || $old !== $current ) {
			$changed = true; // Neither the fix's text nor the one from before: someone wrote it since.
		}
		$result = PlaceSnapshot::undone(
			$alt_in ? __( 'Previous alt text restored.', 'strata-site-audit' ) : __( 'Image tags restored.', 'strata-site-audit' ),
			$restored,
			$left,
			$failed,
			! empty( $snapshot['pending'] )
		);
		if ( 0 === $restored && ! $changed && empty( $snapshot['pending'] ) && array() === $left && array() === $failed ) {
			$result->message = __( 'Nothing needed putting back: the alt text is already as it was before the fix.', 'strata-site-audit' );
		}
		if ( $changed ) {
			if ( 0 === $restored && array() === $left && array() === $failed ) {
				$result          = new FixResult( false, __( 'Nothing was restored.', 'strata-site-audit' ) );
				$result->details = array(
					'left'     => array(),
					'failed'   => array(),
					'restored' => 0,
				);
			}
			$result->message .= ' ' . sprintf(
				/* translators: %s: the alt text the image has now. */
				__( 'The alt text was changed after the fix (it is now "%s"), so it was left as it is.', 'strata-site-audit' ),
				$current
			);
		}
		return self::with_gone( $result, $gone );
	}

	/**
	 * An Undo result that also says how many pages of the record no longer exist, when any are gone.
	 *
	 * @param FixResult $result Result.
	 * @param int       $gone   Pages the record names that were deleted since.
	 */
	private static function with_gone( FixResult $result, int $gone ): FixResult {
		if ( $gone > 0 ) {
			$result->message .= ' ' . sprintf(
				/* translators: %d: number of pages. */
				_n( '%d page no longer exists.', '%d pages no longer exist.', $gone, 'strata-site-audit' ),
				$gone
			);
		}
		return $result;
	}

	/**
	 * Undo of a record logged before pages were copied whole: the tags it changed, replaced back where they still
	 * stand.
	 *
	 * @param array<int|string,mixed> $tags     Post id => list of (old tag, new tag).
	 * @param int                     $restored Pages put back, added to.
	 * @param string[]                $left     Titles of pages left as they are, added to.
	 * @param string[]                $failed   Titles of pages whose write did not go through, added to.
	 * @param int                     $gone     Pages that no longer exist, added to.
	 */
	private function undo_tags( array $tags, int &$restored, array &$left, array &$failed, int &$gone ): void {
		foreach ( $tags as $post_id => $pairs ) {
			$post = get_post( (int) $post_id );
			if ( ! $post instanceof \WP_Post ) {
				++$gone; // Deleted since the fix: nothing to put back, and the message says so.
				continue;
			}
			$content = $post->post_content;
			foreach ( (array) $pairs as $pair ) {
				$content = str_replace( (string) $pair[1], (string) $pair[0], $content );
			}
			if ( $content === $post->post_content ) {
				$left[] = get_the_title( $post );
				continue;
			}
			$place = array(
				'kind' => 'post_content',
				'id'   => (int) $post_id,
			);
			try {
				$ok = LinkPlaces::write( $place, $content );
			} catch ( \Throwable $e ) {
				$ok = LinkPlaces::took( $post->post_content, $content, LinkPlaces::read( $place ) );
			}
			if ( $ok ) {
				++$restored;
			} else {
				$failed[] = get_the_title( $post );
			}
		}
	}

	/**
	 * Attachment the finding is about.
	 *
	 * @param Finding $f Finding.
	 */
	private static function attachment( Finding $f ): int {
		return (int) ( $f->evidence['attachment_id'] ?? 0 );
	}

	/**
	 * Plain, trimmed alt text from the request.
	 *
	 * @param array<string, mixed> $args alt.
	 */
	private static function clean( array $args ): string {
		// Anything but text (an array or object in the request) is no alt text, never the word "Array".
		$alt = $args['alt'] ?? '';
		return is_scalar( $alt ) ? trim( sanitize_text_field( (string) $alt ) ) : '';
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
		$id = (int) ( $result->snapshot['attachment_id'] ?? 0 );
		if ( $id <= 0 ) {
			return null;
		}
		// The first page this run wrote that a visitor can open: no img of the image there may have an empty alt.
		foreach ( (array) ( $result->snapshot['places'] ?? array() ) as $place ) {
			$post = is_array( $place ) && 'post_content' === ( $place['kind'] ?? '' ) ? get_post( (int) ( $place['id'] ?? 0 ) ) : null;
			if ( $post && 'publish' === $post->post_status && '' === $post->post_password && is_post_type_viewable( $post->post_type ) ) {
				return array(
					'url'    => (string) get_permalink( $post ),
					'kind'   => LiveVerify::NO_EMPTY_ALT,
					'needle' => (string) $id,
				);
			}
		}
		return null;
	}
}
