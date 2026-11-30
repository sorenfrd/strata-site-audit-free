/**
 * Shared UI primitives.
 */
( function () {
	'use strict';

	const S = window.Strata;
	const { html, el, __, _n, sprintf } = S;
	const { useState, useEffect, useRef, useCallback } = el;

	const SEVERITY_LABELS = {
		critical: __( 'Critical', 'strata-site-audit' ),
		warning: __( 'Warning', 'strata-site-audit' ),
		notice: __( 'Notice', 'strata-site-audit' ),
		info: __( 'Info', 'strata-site-audit' ),
	};

	function cx( ...parts ) {
		return parts.filter( Boolean ).join( ' ' );
	}

	// `busy` is for a button whose request is in flight: it looks disabled and ignores clicks, but stays a focusable
	// button with its name, so a keyboard user is not dropped back to the top of the page.
	// `blockedBy` is for an action that is not available here, with the reason on the page: pass the id of the
	// element that says why. The button looks and behaves as with `busy`, and the reason is its description, so it
	// is read out with the button's name. A description the caller gave is kept, after the reason.
	// The icons of Strata: paths on a 16px grid, drawn with one 1.5px round stroke in the color of the text around
	// them (.strata-icon in app.css). An icon is decoration: the control it sits in carries the name.
	const ICONS = {
		'chevron-right': 'M6 3.5 10.5 8 6 12.5',
		'chevron-down': 'M3.5 6 8 10.5 12.5 6',
		close: 'M4 4l8 8M12 4l-8 8',
		check: 'M3 8.5l3.25 3.25L13 4.5',
		'check-circle': 'M8 1.75a6.25 6.25 0 1 0 0 12.5a6.25 6.25 0 0 0 0-12.5ZM5.25 8.25l1.9 1.9 3.6-4',
		warning: 'M8 2.25 14.25 13H1.75L8 2.25ZM8 6.5v3M8 11.25v.01',
		alert: 'M8 1.75a6.25 6.25 0 1 0 0 12.5a6.25 6.25 0 0 0 0-12.5ZM8 5v3.5M8 10.75v.01',
		copy: 'M7 5.5h5A1.5 1.5 0 0 1 13.5 7v5a1.5 1.5 0 0 1-1.5 1.5H7A1.5 1.5 0 0 1 5.5 12V7A1.5 1.5 0 0 1 7 5.5ZM10.5 5.5V4A1.5 1.5 0 0 0 9 2.5H4A1.5 1.5 0 0 0 2.5 4v5A1.5 1.5 0 0 0 4 10.5h1.5',
		undo: 'M5.5 3 2.5 6l3 3M2.5 6h7a4 4 0 0 1 0 8H7.5',
		upload: 'M8 10.5v-8M4.5 6 8 2.5 11.5 6M2.5 10.5v2a1 1 0 0 0 1 1h9a1 1 0 0 0 1-1v-2',
		download: 'M8 2.5v8M4.5 7 8 10.5 11.5 7M2.5 10.5v2a1 1 0 0 0 1 1h9a1 1 0 0 0 1-1v-2',
	};
	// `size`: 'small' (14px) or 'large' (20px); 16px without it.
	function Icon( { name, size, className } ) {
		return html`<svg className=${ cx( 'strata-icon', size && 'is-' + size, className ) } viewBox="0 0 16 16" aria-hidden="true" focusable="false">
			${ name === 'more'
				? [ 3, 8, 13 ].map( ( x ) => html`<circle key=${ x } cx=${ x } cy="8" r="1.25" fill="currentColor" stroke="none" />` )
				: html`<path d=${ ICONS[ name ] } />` }
		</svg>`;
	}

	const Button = el.forwardRef( function Button( { variant, size, icon, children, className, busy, blockedBy, onClick, ...rest }, ref ) {
		const off = busy || !! blockedBy;
		const describedBy = cx( blockedBy, rest[ 'aria-describedby' ] ) || undefined;
		return html`<button type="button" ref=${ ref } className=${ cx( 'strata-btn', variant && 'is-' + variant, size && 'is-' + size, className ) } ...${ rest } aria-describedby=${ describedBy } aria-disabled=${ off ? 'true' : undefined } onClick=${ off ? undefined : onClick }>
			${ icon ? html`<${ Icon } name=${ icon } />` : null }
			${ children }
		</button>`;
	} );

	function SeverityTag( { severity } ) {
		return html`<span className=${ 'strata-sev strata-sev--' + severity }>${ SEVERITY_LABELS[ severity ] || severity }</span>`;
	}

	function Tag( { tone, children } ) {
		return html`<span className=${ cx( 'strata-tag', tone && 'is-' + tone ) }>${ children }</span>`;
	}

	// The one way a free screen mentions Pro: a sentence and a link to the plans. No bare badge.
	function ProNote( { children } ) {
		const url = S.boot.upgradeUrl;
		return html`<p className="strata-pro-note">${ children }${ ' ' }${ url
			? html`<a className="strata-pro-link" href=${ url }>${ __( 'See Strata Pro plans', 'strata-site-audit' ) }</a>`
			: html`<${ Tag } tone="accent">Pro<//>` }</p>`;
	}

	// Open-issue count on a tab: { critical, warning, notice }. The number takes the color of the worst
	// severity; its accessible name says every severity in words, so the color is never the only cue.
	function Count( { counts } ) {
		const c = counts || {};
		const order = [ 'critical', 'warning', 'notice' ];
		const n = order.reduce( ( sum, k ) => sum + ( c[ k ] || 0 ), 0 );
		if ( ! n ) return null;
		const worst = order.find( ( k ) => c[ k ] );
		const words = order.filter( ( k ) => c[ k ] ).map( ( k ) => S.severityCount( k, c[ k ] ) ).join( ', ' );
		/* translators: 1: number of open findings, 2: the same findings by severity, such as "2 critical, 1 warning". */
		const label = sprintf( _n( '%1$s open finding: %2$s', '%1$s open findings: %2$s', n, 'strata-site-audit' ), S.format.number( n ), words );
		// The number is for the eye; screen readers get the words (aria-label on a plain span is not read reliably).
		return html`<span className=${ 'strata-count is-' + worst } title=${ words }><span aria-hidden="true">${ S.format.number( n ) }</span><span className="screen-reader-text">${ label }</span></span>`;
	}

	// `level` keeps the outline whole: 2 where the state sits straight under the screen's h1.
	function EmptyState( { title, children, action, level = 3 } ) {
		const H = 'h' + level;
		return html`<div className="strata-empty">
			<${ H } className="strata-empty-title">${ title }<//>
			${ children ? html`<p>${ children }</p>` : null }
			${ action || null }
		</div>`;
	}

	// Placeholder rows shaped like finding rows: a tag, then a title and a shorter line.
	function Skeleton( { rows = 5 } ) {
		return html`<div className="strata-skeleton" aria-hidden="true">${ Array.from(
			{ length: rows },
			( _, i ) => html`<div key=${ i } className="strata-skel-row"><i></i><span><i></i><i></i></span></div>`
		) }</div>`;
	}

	function ErrorBox( { error, onRetry } ) {
		const msg = ( error && error.message ) || __( 'Something went wrong.', 'strata-site-audit' );
		return html`<div className="strata-error" role="alert">
			<${ Icon } name="alert" size="large" />
			<span className="strata-error-text">${ msg }</span>
			${ onRetry ? html`<${ Button } size="small" onClick=${ onRetry }>${ __( 'Try again', 'strata-site-audit' ) }<//>` : null }
		</div>`;
	}

	/* Modal behaviour shared by the drawers: focus moves in, is trapped, and returns to the opener;
	   the page behind is inert and does not scroll; Escape closes unless the user is typing. */
	function useDialog( ref, onClose, { initialFocus } = {} ) {
		useEffect( () => {
			const prev = document.activeElement;
			const overflow = document.body.style.overflow;
			document.body.style.overflow = 'hidden';
			// Everything outside the dialog's own subtree becomes inert: siblings of each ancestor up to body.
			const muted = [];
			// Toasts stay live: an error raised from inside the dialog must still be announced and its Undo reachable.
			// A dialog drawn at the top of the app (the confirm dialog) has the toasts inside a sibling, not as one:
			// that sibling stays live and everything in it but the toasts goes inert.
			const mute = ( sib ) => {
				if ( sib.hasAttribute( 'inert' ) || sib.tagName === 'SCRIPT' || sib.classList.contains( 'strata-toasts' ) ) return;
				if ( sib.querySelector( '.strata-toasts' ) ) {
					Array.from( sib.children ).forEach( mute );
					return;
				}
				sib.setAttribute( 'inert', '' );
				muted.push( sib );
			};
			let node = ref.current && ref.current.parentElement;
			while ( node && node !== document.body ) {
				Array.from( node.parentElement ? node.parentElement.children : [] ).forEach( ( sib ) => {
					if ( sib !== node ) mute( sib );
				} );
				node = node.parentElement;
			}
			const target = ref.current && ( ( initialFocus && ref.current.querySelector( initialFocus ) ) || ref.current.querySelector( 'h2' ) || ref.current );
			if ( target ) target.focus();
			const onKey = ( ev ) => {
				if ( ev.key === 'Escape' ) {
					// A menu or popover inside the dialog took this Escape to close itself: the dialog stays.
					if ( ev.defaultPrevented ) return;
					const tag = ( document.activeElement && document.activeElement.tagName ) || '';
					if ( tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' ) return;
					ev.preventDefault();
					onClose();
				}
				if ( ev.key === 'Tab' && ref.current ) {
					const f = Array.from( ref.current.querySelectorAll( 'a[href], button:not([disabled]), input:not([disabled]), textarea:not([disabled]), select:not([disabled]), [tabindex="0"]' ) );
					if ( ! f.length ) return;
					const first = f[ 0 ];
					const last = f[ f.length - 1 ];
					if ( ev.shiftKey && ( document.activeElement === first || ! ref.current.contains( document.activeElement ) ) ) {
						ev.preventDefault();
						last.focus();
					} else if ( ! ev.shiftKey && document.activeElement === last ) {
						ev.preventDefault();
						first.focus();
					}
				}
			};
			document.addEventListener( 'keydown', onKey );
			return () => {
				document.removeEventListener( 'keydown', onKey );
				muted.forEach( ( sib ) => sib.removeAttribute( 'inert' ) );
				document.body.style.overflow = overflow;
				if ( prev && prev.focus && document.contains( prev ) ) prev.focus();
			};
		}, [] );
	}

	function useOutside( ref, onOutside, active ) {
		useEffect( () => {
			if ( ! active ) return undefined;
			const onDown = ( e ) => {
				if ( ref.current && ! ref.current.contains( e.target ) ) onOutside();
			};
			// Escape closes this layer and no other: it is taken before a dialog behind it hears the key, and marked
			// as handled, so a menu opened inside a drawer closes without closing the drawer. `onOutside( true )`
			// says the keyboard closed it, so the caller can put focus back where it was.
			const onKey = ( e ) => {
				if ( e.key !== 'Escape' ) return;
				e.preventDefault();
				onOutside( true );
			};
			document.addEventListener( 'mousedown', onDown );
			document.addEventListener( 'keydown', onKey, true );
			return () => {
				document.removeEventListener( 'mousedown', onDown );
				document.removeEventListener( 'keydown', onKey, true );
			};
		}, [ active ] );
	}

	// A row of links that scrolls sideways when it does not fit (the nav and the sub-navs at phone width) says so:
	// `data-more-start` and `data-more-end` are set while there is more to either side, and the stylesheet fades
	// that edge. The current link, or the selected tab, is brought into view when `current` changes.
	function useScrollHint( ref, current ) {
		const update = () => {
			const node = ref.current;
			if ( ! node ) return;
			const max = node.scrollWidth - node.clientWidth;
			node.toggleAttribute( 'data-more-start', node.scrollLeft > 1 );
			node.toggleAttribute( 'data-more-end', max - node.scrollLeft > 1 );
		};
		useEffect( () => {
			const node = ref.current;
			if ( ! node ) return undefined;
			node.addEventListener( 'scroll', update, { passive: true } );
			window.addEventListener( 'resize', update );
			return () => {
				node.removeEventListener( 'scroll', update );
				window.removeEventListener( 'resize', update );
			};
		}, [] );
		useEffect( () => {
			const node = ref.current;
			const link = node && node.scrollWidth > node.clientWidth ? node.querySelector( '[aria-current="page"], [aria-selected="true"]' ) : null;
			// Sideways only: the page itself does not move.
			if ( link ) node.scrollLeft = Math.max( 0, link.offsetLeft - ( node.clientWidth - link.offsetWidth ) / 2 );
		}, [ current ] );
		// Counts arrive after the links and make the row wider: look again after every draw.
		useEffect( update );
	}

	// A menu button. Without `text` the trigger is the quiet "..." icon used on rows; with `text` it is a
	// secondary button with that label. Items come from `items` and from `children` (for slots); any
	// element with role="menuitem" takes part in arrow-key movement, and choosing one closes the menu. A
	// role="menuitemcheckbox" item moves with the arrows too but leaves the menu open when toggled. An item
	// with `busy` (its request is in flight) takes the busy look of Button: it keeps its name and its place in
	// the arrow-key order, is marked aria-disabled, and choosing it does nothing and leaves the menu open.
	function Menu( { label, items = [], text, disabled, children } ) {
		const [ open, setOpen ] = useState( false );
		const ref = useRef( null );
		const trigger = useRef( null );
		useOutside( ref, ( byKey ) => {
			setOpen( false );
			if ( byKey === true && trigger.current ) trigger.current.focus();
		}, open );
		// Focus moves into the menu when it opens and back to the trigger when it closes.
		useEffect( () => {
			if ( open && ref.current ) {
				const first = ref.current.querySelector( '[role^="menuitem"]' );
				if ( first ) first.focus();
			}
		}, [ open ] );
		const close = ( refocus ) => {
			setOpen( false );
			if ( refocus && trigger.current ) trigger.current.focus();
		};
		const onKey = ( e ) => {
			const all = Array.from( ref.current.querySelectorAll( '[role^="menuitem"]' ) );
			const i = all.indexOf( document.activeElement );
			if ( e.key === 'Escape' ) {
				e.preventDefault();
				close( true );
			} else if ( e.key === 'ArrowDown' || e.key === 'ArrowUp' ) {
				e.preventDefault();
				const next = e.key === 'ArrowDown' ? ( i + 1 ) % all.length : ( i - 1 + all.length ) % all.length;
				all[ next ].focus();
			} else if ( e.key === 'Home' || e.key === 'End' ) {
				e.preventDefault();
				all[ e.key === 'Home' ? 0 : all.length - 1 ].focus();
			} else if ( e.key === 'Tab' ) {
				close( false );
			}
		};
		const onPick = ( e ) => {
			const item = e.target.closest( '[role="menuitem"]' );
			if ( item && item.getAttribute( 'aria-disabled' ) !== 'true' ) close( true );
		};
		const button = text
			? html`<${ Button } ref=${ trigger } disabled=${ disabled } aria-haspopup="menu" aria-expanded=${ open } onClick=${ () => setOpen( ! open ) }>
					${ text }<${ Icon } name="chevron-down" size="small" className="strata-chevron" />
				<//>`
			: html`<${ Button } ref=${ trigger } variant="quiet" className="strata-icon-btn" icon="more" aria-label=${ label } aria-haspopup="menu" aria-expanded=${ open } onClick=${ () => setOpen( ! open ) } />`;
		return html`<div className="strata-menu-wrap" ref=${ ref } onClick=${ ( e ) => e.stopPropagation() }>
			${ button }
			${ open
				? html`<div className="strata-menu" role="menu" aria-label=${ label } onKeyDown=${ onKey } onClick=${ onPick }>
						${ items.map( ( it ) => html`<button key=${ it.label } role="menuitem" type="button" tabIndex="-1" aria-disabled=${ it.busy ? 'true' : undefined } onClick=${ it.busy ? undefined : it.onClick }>${ it.label }</button>` ) }
						${ children || null }
					</div>`
				: null }
		</div>`;
	}

	let tabsSeq = 0;
	// WAI-ARIA tabs: one tab stop (the selected tab), arrow keys move and select, the panel is labelled by its tab.
	// Render the panel through the `panel` render prop or give the matching element id=\`\${ panelId }\` yourself.
	// `lead`: the tabs are the second level of a screen and sit over its title, as the sub-nav of Assets and Code does.
	function Tabs( { tabs, value, onChange, lead, children } ) {
		const [ uid ] = useState( () => ++tabsSeq );
		const ref = useRef( null );
		const ids = ( v ) => ( { tab: 'strata-tab-' + uid + '-' + v, panel: 'strata-tabpanel-' + uid + '-' + v } );
		const onKey = ( e ) => {
			const i = tabs.findIndex( ( t ) => t.value === value );
			let next = null;
			if ( e.key === 'ArrowRight' ) next = ( i + 1 ) % tabs.length;
			if ( e.key === 'ArrowLeft' ) next = ( i - 1 + tabs.length ) % tabs.length;
			if ( e.key === 'Home' ) next = 0;
			if ( e.key === 'End' ) next = tabs.length - 1;
			if ( next === null ) return;
			e.preventDefault();
			onChange( tabs[ next ].value );
			const el = ref.current && ref.current.querySelector( '#' + ids( tabs[ next ].value ).tab );
			if ( el ) el.focus();
		};
		const current = ids( value );
		useScrollHint( ref, value );
		return html`<div className=${ cx( 'strata-tabs', lead && 'is-lead' ) } role="tablist" ref=${ ref } onKeyDown=${ onKey }>
				${ tabs.map(
					( t ) => html`<button key=${ t.value } id=${ ids( t.value ).tab } role="tab" type="button" aria-selected=${ t.value === value } aria-controls=${ ids( t.value ).panel } tabIndex=${ t.value === value ? 0 : -1 } onClick=${ () => onChange( t.value ) }>
						${ t.label }${ t.count !== undefined && t.count !== null ? html`<span>${ S.format.number( t.count ) }</span>` : null }
					</button>`
				) }
			</div>
			<div role="tabpanel" id=${ current.panel } aria-labelledby=${ current.tab } tabIndex="-1" className="strata-tabpanel">${ children }</div>`;
	}

	function Segmented( { options, value, onChange, label } ) {
		return html`<div className="strata-seg" role="group" aria-label=${ label }>
			${ options.map(
				( o ) => html`<button key=${ o.value } type="button" aria-pressed=${ o.value === value } onClick=${ () => onChange( o.value ) }>
					${ o.label }${ o.count !== undefined ? html`<b>${ o.count }</b>` : null }
				</button>`
			) }
		</div>`;
	}

	function Pagination( { page, pages, total, onChange } ) {
		if ( pages <= 1 ) return null;
		return html`<div className="strata-pager">
			<span>${ S.format.count( total, /* translators: %d: number of items. */ _n( '%d item', '%d items', total, 'strata-site-audit' ) ) }</span>
			<${ Button } size="small" disabled=${ page <= 1 } onClick=${ () => onChange( page - 1 ) }>${ __( 'Previous', 'strata-site-audit' ) }<//>
			<span>${ sprintf( /* translators: 1: current page, 2: number of pages. */ __( 'Page %1$s of %2$s', 'strata-site-audit' ), S.format.number( page ), S.format.number( pages ) ) }</span>
			<${ Button } size="small" disabled=${ page >= pages } onClick=${ () => onChange( page + 1 ) }>${ __( 'Next', 'strata-site-audit' ) }<//>
		</div>`;
	}

	/* Toasts: a tiny global queue so any component can confirm an action with Undo. `opts.action` is one
	   { label, onClick }; `opts.actions` a list of them, shown in order. A click closes the toast unless onClick
	   returns false. A toast closes by itself after `opts.timeout` (7 s by default), and its timer stops while it
	   has the focus or the pointer is over it (WCAG 2.2.1). A toast with more than one action, or marked `sticky`,
	   never closes by itself: an action, Dismiss, Escape or a newer sticky toast pushing it out closes it (a toast that
	   closes by itself is pushed out first). `focusAction`: the index of the action that takes the focus when the toast
	   shows. A toast that has the focus when it closes hands it on: to what the action's `focus()` gives once it is on
	   the page (the action may draw it a moment later), else to where the focus was before the toast took it, else to
	   an open dialog or drawer, else to the screen's heading. `onClose()`, when given, runs once when the toast leaves,
	   whatever closed it. */
	let toastListeners = [];
	let toastSeq = 0;
	function toast( message, opts = {} ) {
		const t = { id: ++toastSeq, message, ...opts };
		toastListeners.forEach( ( l ) => l( t ) );
	}
	// Least time a paused toast still shows once the focus or the pointer leaves it.
	const TOAST_RESUME = 2000;
	const toastActions = ( t ) => t.actions || ( t.action ? [ t.action ] : [] );
	const isSticky = ( t ) => !! t.sticky || toastActions( t ).length > 1;
	const focusLost = () => {
		const at = document.activeElement;
		return ! at || at === document.body || ! at.isConnected;
	};
	const focusable = ( n ) => !! n && n.isConnected && ! n.disabled && n.getAttribute( 'aria-disabled' ) !== 'true';
	// Where the focus goes once a toast that had it closed: see the comment on toast(). Tries for a second, for as
	// long as the focus is lost; the action's own target first, for half of it.
	function focusAfterToast( box, action, before ) {
		let ticks = 0;
		// Lost, or still in the toast while it is being taken off the page.
		const lost = () => focusLost() || box.contains( document.activeElement );
		const tick = () => {
			if ( ! lost() ) return;
			const own = action && action.focus ? action.focus() : null;
			let to = focusable( own ) ? own : null;
			if ( ! to && ( ! action || ! action.focus || ticks >= 10 ) ) {
				// An open dialog or drawer holds the page: the focus goes back into it, not behind it.
				const layer = document.querySelector( '[role="alertdialog"], [role="dialog"][aria-modal="true"]' );
				const heading = document.querySelector( '.strata-main h1, .strata h1' );
				// A control that went inert (behind a dialog), or one in another toast, is not where the focus goes back.
				const back = focusable( before ) && ! before.closest( '[inert], .strata-toast' ) ? before : null;
				to = back || layer || heading;
				if ( to && to !== before && ! to.matches( 'a[href], button, input, select, textarea, [tabindex]' ) ) to.setAttribute( 'tabindex', '-1' );
			}
			if ( to ) to.focus();
			if ( lost() && ticks++ < 20 ) setTimeout( tick, 50 );
		};
		setTimeout( tick, 0 );
	}
	function ToastItem( { t, onClose } ) {
		const node = useRef( null );
		// Where the focus was before it came into the toast.
		const before = useRef( null );
		const actions = toastActions( t );
		const sticky = isSticky( t );
		const msgId = 'strata-toast-msg-' + t.id;
		const close = ( action ) => {
			const box = node.current;
			const had = !! box && box.contains( document.activeElement );
			onClose( t.id );
			if ( had ) focusAfterToast( box, action, before.current );
		};
		useEffect( () => {
			const box = node.current;
			if ( ! box ) return undefined;
			const came = ( e ) => {
				if ( e.relatedTarget && ! box.contains( e.relatedTarget ) ) before.current = e.relatedTarget;
			};
			box.addEventListener( 'focusin', came );
			return () => box.removeEventListener( 'focusin', came );
		}, [] );
		useEffect( () => {
			const box = node.current;
			if ( sticky || ! box ) return undefined;
			let left = t.timeout || 7000;
			let since = 0;
			let timer = null;
			let hover = false;
			let focus = false;
			const run = () => {
				since = Date.now();
				timer = setTimeout( () => onClose( t.id ), left );
			};
			const update = () => {
				if ( hover || focus ) {
					if ( timer ) {
						clearTimeout( timer );
						timer = null;
						left = Math.max( TOAST_RESUME, left - ( Date.now() - since ) );
					}
				} else if ( ! timer ) run();
			};
			// The pointer counts once it moves on the toast: one that appears under a resting pointer still closes.
			const enter = () => ! hover && ( ( hover = true ), update() );
			const leave = () => ( ( hover = false ), update() );
			const fin = () => ( ( focus = true ), update() );
			const fout = ( e ) => ( ( focus = box.contains( e.relatedTarget ) ), update() );
			box.addEventListener( 'pointermove', enter );
			box.addEventListener( 'mouseleave', leave );
			box.addEventListener( 'focusin', fin );
			box.addEventListener( 'focusout', fout );
			run();
			return () => {
				clearTimeout( timer );
				box.removeEventListener( 'pointermove', enter );
				box.removeEventListener( 'mouseleave', leave );
				box.removeEventListener( 'focusin', fin );
				box.removeEventListener( 'focusout', fout );
			};
		}, [] );
		useEffect( () => {
			if ( t.focusAction === undefined || ! node.current ) return;
			const to = node.current.querySelectorAll( '.strata-toast-action' )[ t.focusAction ];
			if ( to ) to.focus();
		}, [] );
		// Escape closes the toast the focus is in, and goes no further.
		const onKeyDown = ( e ) => {
			if ( e.key !== 'Escape' ) return;
			e.stopPropagation();
			close( null );
		};
		return html`<div ref=${ node } role=${ t.error ? 'alert' : 'group' } aria-labelledby=${ msgId } onKeyDown=${ onKeyDown } className=${ cx( 'strata-toast', t.error && 'is-error', actions.length > 1 && 'is-stacked' ) }>
			<${ Icon } name=${ t.error ? 'warning' : 'check-circle' } size="large" className="strata-toast-icon" />
			<div className="strata-toast-body">
				<span id=${ msgId }>${ t.message }</span>
				${ t.details && t.details.length ? html`<ul className="strata-toast-details">${ t.details.map( ( d, i ) => html`<li key=${ i }>${ d }</li>` ) }</ul>` : null }
			</div>
			${ actions.map(
				( a, i ) => html`<button key=${ i } type="button" className="strata-toast-action" onClick=${ () => {
						// An action that answers false could not run now and keeps the toast open.
						if ( a.onClick() !== false ) close( a );
					} }>${ a.label }</button>`
			) }
			<button type="button" className="strata-toast-close" aria-label=${ __( 'Dismiss', 'strata-site-audit' ) } onClick=${ () => close( null ) }><${ Icon } name="close" /></button>
		</div>`;
	}
	function Toasts() {
		const [ items, setItems ] = useState( [] );
		// One polite live region, there from first paint, carries the success toasts: a region added together
		// with its text is often not announced. Errors keep role="alert" on the toast itself.
		// The region holds the words of the newest success toast (`id`) for as long as that toast is open.
		const [ announce, setAnnounce ] = useState( { id: 0, text: '' } );
		// Closing a toast takes its words out of the region, which stays in place, empty: taking text away is not
		// read out, and the same message is then a change the next time it comes. A newer toast's words stay.
		const close = useCallback( ( id ) => {
			setItems( ( cur ) => cur.filter( ( x ) => x.id !== id ) );
			setAnnounce( ( cur ) => ( cur.id === id ? { id: 0, text: '' } : cur ) );
		}, [] );
		// Each toast that left since the last draw, whatever closed it, says so once.
		const shown = useRef( [] );
		useEffect( () => {
			const now = new Set( items.map( ( x ) => x.id ) );
			shown.current.forEach( ( x ) => ! now.has( x.id ) && x.onClose && x.onClose() );
			shown.current = items;
		}, [ items ] );
		useEffect( () => {
			const add = ( t ) => {
				// A trailing no-break space makes the same message twice in a row, while the first is still open, a
				// change the reader announces.
				if ( ! t.error ) setAnnounce( ( cur ) => ( { id: t.id, text: t.message + ( cur.text.endsWith( '\u00A0' ) ? '' : '\u00A0' ) } ) );
				// Three at most: the oldest that would close by itself goes first. A toast that waits for the person
				// (sticky) goes only for another sticky one, once no quick one is left. A quick toast that finds three
				// sticky ones shows as a fourth, so four is the most that ever show.
				setItems( ( cur ) => {
					let list = cur;
					const room = () => {
						const quick = list.findIndex( ( x ) => ! isSticky( x ) );
						list = list.filter( ( x, i ) => i !== ( quick >= 0 ? quick : 0 ) );
					};
					if ( isSticky( t ) ) {
						while ( list.length >= 3 ) room();
					} else if ( list.length >= 3 && list.some( ( x ) => ! isSticky( x ) ) ) room();
					return [ ...list, t ];
				} );
			};
			toastListeners.push( add );
			return () => {
				toastListeners = toastListeners.filter( ( l ) => l !== add );
			};
		}, [] );
		return html`<div className="strata-toasts">
			<div className="screen-reader-text" role="status" aria-live="polite" aria-atomic="true">${ announce.text }</div>
			${ items.map( ( t ) => html`<${ ToastItem } key=${ t.id } t=${ t } onClose=${ close } />` ) }
		</div>`;
	}

	/* Work that more than one control can start, such as undoing a batch from its toast and from its Activity
	   row. A key is in the store only while its work runs, so every control for it can show busy and none starts
	   it a second time. The key leaves when the work ends, also when it fails, so nothing stays busy. */
	const runningKeys = new Set();
	const runningListeners = new Set();
	const runningChanged = () => runningListeners.forEach( ( l ) => l() );
	const running = {
		has: ( key ) => runningKeys.has( key ),
		size: () => runningKeys.size,
		// Runs `work` unless `key` is already running. Resolves with its result, or with undefined if it did not run.
		async run( key, work ) {
			if ( runningKeys.has( key ) ) return undefined;
			runningKeys.add( key );
			runningChanged();
			try {
				return await work();
			} finally {
				runningKeys.delete( key );
				runningChanged();
			}
		},
		// Draws the component again whenever a key starts or ends; returns `has`.
		use() {
			const [ , bump ] = useState( 0 );
			useEffect( () => {
				const l = () => bump( ( n ) => n + 1 );
				runningListeners.add( l );
				return () => runningListeners.delete( l );
			}, [] );
			return running.has;
		},
	};

	/* The scan store's version, which bumps when a scan finishes; draws again only then, not on every poll. */
	function useScanVersion() {
		const [ version, setVersion ] = useState( () => S.scanVersion() );
		useEffect( () => S.scan.subscribe( () => setVersion( S.scan.version ) ), [] );
		return version;
	}

	/* Data fetching hook with reload support. */
	function useApi( fn, deps ) {
		const [ state, setState ] = useState( { loading: true, data: null, error: null } );
		const [ tick, setTick ] = useState( 0 );
		// Refetch when a scan finishes (the store bumps its version) without remounting the screen.
		const scanVersion = useScanVersion();
		useEffect( () => {
			let live = true;
			setState( ( s ) => ( { ...s, loading: true, error: null } ) );
			Promise.resolve( fn() )
				.then( ( data ) => live && setState( { loading: false, data, error: null } ) )
				.catch( ( error ) => live && setState( { loading: false, data: null, error } ) );
			return () => {
				live = false;
			};
		}, [ ...deps, tick, scanVersion ] );
		const reload = useCallback( () => setTick( ( t ) => t + 1 ), [] );
		return { ...state, reload };
	}

	function relative( mysqlUtc ) {
		if ( ! mysqlUtc ) return '';
		const d = new Date( mysqlUtc.replace( ' ', 'T' ) + 'Z' );
		// Never in the future: a browser clock behind the server's would read "in 2 minutes" for something done.
		const s = Math.max( 0, Math.round( ( Date.now() - d.getTime() ) / 1000 ) );
		const rtf = new Intl.RelativeTimeFormat( undefined, { numeric: 'auto' } );
		if ( s < 60 ) return rtf.format( -s, 'second' );
		if ( s < 3600 ) return rtf.format( -Math.round( s / 60 ), 'minute' );
		if ( s < 86400 ) return rtf.format( -Math.round( s / 3600 ), 'hour' );
		return rtf.format( -Math.round( s / 86400 ), 'day' );
	}

	function pathOf( url ) {
		try {
			const u = new URL( url, window.location.origin );
			return u.origin === new URL( S.boot.siteUrl || window.location.origin ).origin ? u.pathname + u.search : url;
		} catch ( e ) {
			return url;
		}
	}

	S.cx = cx;
	S.toast = toast;
	// Whether the focus is lost (on the page body, or on a node that left), and whether a node can take it now.
	S.focusLost = focusLost;
	S.focusable = focusable;
	S.running = running;
	// The key a batch of changes runs under while it is being undone as a whole.
	S.batchKey = ( batchId ) => 'batch:' + batchId;
	S.useApi = useApi;
	S.useScanVersion = useScanVersion;
	S.format.relative = relative;
	S.format.path = pathOf;
	S.SEVERITY_LABELS = SEVERITY_LABELS;
	// "3 critical", "1 warning": a full plural string per severity so every language can order and inflect it.
	S.severityCount = ( severity, n ) => {
		const forms = {
			/* translators: %s: number of findings, already formatted for the language (such as 1,234). */
			critical: _n( '%s critical', '%s critical', n, 'strata-site-audit' ),
			/* translators: %s: number of findings, already formatted for the language (such as 1,234). */
			warning: _n( '%s warning', '%s warnings', n, 'strata-site-audit' ),
			/* translators: %s: number of findings, already formatted for the language (such as 1,234). */
			notice: _n( '%s notice', '%s notices', n, 'strata-site-audit' ),
			/* translators: %s: number of findings, already formatted for the language (such as 1,234). */
			info: _n( '%s info', '%s info', n, 'strata-site-audit' ),
		};
		// _n() needs the real number to pick the plural; the text shows it formatted, so the string takes %s.
		return sprintf( forms[ severity ] || '%s', S.format.number( n ) );
	};
	Object.assign( S.components, { Icon, Count, Button, SeverityTag, Tag, ProNote, EmptyState, Skeleton, ErrorBox, Menu, Tabs, Segmented, Pagination, Toasts, useOutside, useDialog, useScrollHint } );
} )();
