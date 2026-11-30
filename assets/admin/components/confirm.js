/**
 * Confirm before removing: a dialog that names exactly what Strata will remove and every place it is used,
 * for removals started from a finding (the drawer) or from an asset row (Assets screen).
 */
( function () {
	'use strict';

	const S = window.Strata;
	const { html, el, api, __, _n, sprintf } = S;
	const { useState, useEffect, useRef } = el;

	const PLACES_SHOWN = 50;

	// Words for each removal. `title` and `ask` take the item's name; `used` heads the list of places.
	const COPY = {
		'remove-widget': {
			title: /* translators: %s: widget name. */ __( 'Remove the widget "%s"?', 'strata-site-audit' ),
			note: __( 'Strata removes every instance of this widget from the places below, including templates, popups and global widgets. Everything else on each page stays. Each page keeps a copy, and Undo puts back every page not edited since.', 'strata-site-audit' ),
			action: __( 'Remove from all pages', 'strata-site-audit' ),
			used: __( 'Will be removed from', 'strata-site-audit' ),
		},
		'remove-block': {
			title: /* translators: %s: block name. */ __( 'Remove the block "%s"?', 'strata-site-audit' ),
			note: __( 'Strata removes every block of this type, with anything inside it, from the places below. Everything else stays. Posts keep a revision, and Undo puts back every post not edited since.', 'strata-site-audit' ),
			action: __( 'Remove from all posts', 'strata-site-audit' ),
			used: __( 'Will be removed from', 'strata-site-audit' ),
		},
		'remove-element': {
			title: /* translators: %s: widget name, such as HTML widget on Home. */ __( 'Remove "%s"?', 'strata-site-audit' ),
			note: __( 'Strata removes this one widget and its code. Everything else on the page stays, and Undo puts it back unless the page was edited since.', 'strata-site-audit' ),
			action: __( 'Remove this widget', 'strata-site-audit' ),
			used: __( 'Will be removed from', 'strata-site-audit' ),
		},
		'trash-template': {
			title: /* translators: %s: template, popup or pattern name. */ __( 'Move "%s" to the trash?', 'strata-site-audit' ),
			note: __( 'Places that show it will show nothing where it was. You can undo this until WordPress empties the trash.', 'strata-site-audit' ),
			action: __( 'Move to trash', 'strata-site-audit' ),
			used: __( 'Used in', 'strata-site-audit' ),
		},
		'remove-global': {
			title: /* translators: %s: global color or font name. */ __( 'Remove the global "%s"?', 'strata-site-audit' ),
			note: __( 'Strata removes it from the Elementor site settings. Places that use it fall back to their own value or the default. Undo puts it back.', 'strata-site-audit' ),
			action: __( 'Remove', 'strata-site-audit' ),
			used: __( 'Used in', 'strata-site-audit' ),
		},
	};
	const STATUS = {
		draft: __( 'Draft', 'strata-site-audit' ),
		pending: __( 'Pending', 'strata-site-audit' ),
		private: __( 'Private', 'strata-site-audit' ),
		future: __( 'Scheduled', 'strata-site-audit' ),
	};
	const asksInDialog = ( type ) => !! COPY[ type ];

	function errorText( e ) {
		return ( e && e.message ) || __( 'The change could not be made.', 'strata-site-audit' );
	}

	// The fix flow for an asset row: POST /assets/{id}/fix, a toast with Undo, an Activity entry.
	async function applyAssetFix( assetId, type, onChanged, args ) {
		const changed = () => {
			window.dispatchEvent( new Event( 'strata:changed' ) );
			if ( onChanged ) onChanged();
		};
		try {
			const r = await api.post( '/assets/' + assetId + '/fix', { fix_type: type, args: args || {} } );
			S.toast( r.message, {
				action: {
					label: __( 'Undo', 'strata-site-audit' ),
					onClick: async () => {
						try {
							S.toast( ( await api.post( '/actions/' + r.action_id + '/undo', {} ) ).message );
						} catch ( e ) {
							S.toast( errorText( e ), { error: true } );
						}
						changed();
					},
				},
			} );
			changed();
			return true;
		} catch ( e ) {
			S.toast( errorText( e ), { error: true } );
			if ( e && e.data && ( e.data.status === 409 || e.data.action_id ) ) changed();
			return false;
		}
	}

	// A modal on top of everything, the page and any drawer behind it inert. It mounts one render after its
	// opener, so a drawer opening in the same click has made itself modal first. Escape and Tab are handled
	// here before the drawer's own keys see them.
	function ConfirmDialog( props ) {
		const [ ready, setReady ] = useState( false );
		useEffect( () => setReady( true ), [] );
		return ready ? html`<${ Modal } ...${ props } />` : null;
	}

	function Modal( { title, children, footer, onCancel } ) {
		const ref = useRef( null );
		S.components.useDialog( ref, onCancel, { initialFocus: '.strata-modal-cancel' } );
		useEffect( () => {
			const onKey = ( ev ) => {
				if ( ev.key === 'Escape' ) {
					ev.preventDefault();
					ev.stopPropagation();
					onCancel();
					return;
				}
				if ( ev.key !== 'Tab' || ! ref.current ) return;
				ev.stopPropagation();
				const f = Array.from( ref.current.querySelectorAll( 'a[href], button:not([disabled]), input:not([disabled])' ) );
				if ( ! f.length ) return;
				const i = f.indexOf( document.activeElement );
				const next = ev.shiftKey ? ( i <= 0 ? f.length - 1 : i - 1 ) : ( i === -1 || i === f.length - 1 ? 0 : i + 1 );
				ev.preventDefault();
				f[ next ].focus();
			};
			window.addEventListener( 'keydown', onKey, true );
			return () => window.removeEventListener( 'keydown', onKey, true );
		}, [ onCancel ] );
		const root = document.querySelector( '.strata' ) || document.body;
		return el.createPortal(
			html`<div className="strata-modal-wrap">
				<div className="strata-modal-backdrop" onClick=${ onCancel }></div>
				<div className="strata-modal" ref=${ ref } role="alertdialog" aria-modal="true" aria-labelledby="strata-modal-title">
					<h2 id="strata-modal-title" tabIndex="-1">${ title }</h2>
					<div className="strata-modal-body">${ children }</div>
					<div className="strata-modal-foot">${ footer }</div>
				</div>
			</div>`,
			root
		);
	}

	function PlaceList( { data, heading } ) {
		const places = data.places || [];
		if ( ! places.length ) return html`<p className="strata-modal-none">${ __( 'Strata found no place that uses it.', 'strata-site-audit' ) }</p>`;
		const more = Math.max( 0, data.total_places - Math.min( places.length, PLACES_SHOWN ) );
		// The server stopped counting at its bounds (at_least): the totals are of the places it got to.
		const atLeast = !! data.at_least;
		return html`<div className="strata-modal-places">
			<p className="strata-places-title">${ heading }: ${ sprintf(
				atLeast
					? /* translators: 1: number of instances, a lower bound, 2: number of places, such as "40 places". */ _n( 'At least %1$d instance in %2$s', 'At least %1$d instances in %2$s', data.total_instances, 'strata-site-audit' )
					: /* translators: 1: number of instances, 2: number of places. */ _n( '%1$d instance in %2$s', '%1$d instances in %2$s', data.total_instances, 'strata-site-audit' ),
				data.total_instances,
				sprintf( /* translators: %d: number of places. */ _n( '%d place', '%d places', data.total_places, 'strata-site-audit' ), data.total_places )
			) }</p>
			<ul className="strata-where">
				${ places.slice( 0, PLACES_SHOWN ).map(
					( p, i ) => html`<li key=${ i }>
						<span>${ p.title } <span className="is-faint">${ [ p.kind, p.instances > 1 ? sprintf( /* translators: %d: number of instances. */ _n( '%d instance', '%d instances', p.instances, 'strata-site-audit' ), p.instances ) : '', p.status && p.status !== 'publish' ? STATUS[ p.status ] || p.status : '' ].filter( Boolean ).join( ', ' ) }</span>${ p.nested && p.nested.total
							? html` <span className="strata-nested-count">${ sprintf( /* translators: %d: number of items inside. */ _n( '%d item inside', '%d items inside', p.nested.total, 'strata-site-audit' ), p.nested.total ) }</span>`
							: null }</span>
						${ p.edit_url ? html`<a href=${ S.format.safeUrl( p.edit_url ) } target="_blank" rel="noopener noreferrer">${ __( 'Edit', 'strata-site-audit' ) }</a>` : null }
					</li>`
				) }
			</ul>
			${ more > 0
				? html`<p className="strata-places-more">${ atLeast
						? sprintf( /* translators: %d: number of places not listed, a lower bound. */ _n( 'and at least %d more', 'and at least %d more', more, 'strata-site-audit' ), more )
						: sprintf( /* translators: %d: number of places not listed. */ __( 'and %d more', 'strata-site-audit' ), more ) }</p>`
				: null }
		</div>`;
	}

	// Every place Strata looked for uses of what goes to the trash, from the server (UseChecks), each with a
	// mark and what it found there, then what Strata cannot see. `checks` is the preview's checks body.
	function WhereChecked( { checks } ) {
		if ( ! checks || ! checks.items ) return null;
		const result = ( c ) => {
			if ( c.key === 'conditions' ) {
				return c.found
					? sprintf( /* translators: %d: number of Theme Builder display conditions. */ _n( '%d display condition', '%d display conditions', c.found, 'strata-site-audit' ), c.found )
					: __( 'None', 'strata-site-audit' );
			}
			return c.found ? sprintf( /* translators: %d: number of uses found. */ _n( '%d use found', '%d uses found', c.found, 'strata-site-audit' ), c.found ) : __( 'No use found', 'strata-site-audit' );
		};
		return html`<div className="strata-checks">
			<p className="strata-checks-title">${ __( 'Where Strata looked', 'strata-site-audit' ) } <span className="is-faint">${ checks.basis || '' }</span></p>
			<ul className="strata-checks-list">
				${ checks.items.map(
					( c ) => html`<li key=${ c.key } className=${ c.found ? 'is-found' : 'is-clear' }>
						<${ S.components.Icon } name=${ c.found ? 'warning' : 'check' } />
						<span className="strata-check-label">${ c.label }</span>
						<span className="strata-check-result">${ result( c ) }</span>
						${ c.uses && c.uses.length
							? html`<ul className="strata-check-uses">
									${ c.uses.map(
										( u, i ) => html`<li key=${ i }>
											<span>${ u.title }${ u.place || u.file ? html` <span className="is-faint">${ [ u.place, u.file ].filter( Boolean ).join( ', ' ) }</span>` : null }</span>
											${ u.edit_url ? html`<a href=${ S.format.safeUrl( u.edit_url ) } target="_blank" rel="noopener noreferrer">${ __( 'Edit', 'strata-site-audit' ) }</a>` : null }
										</li>`
									) }
									${ c.found > c.uses.length ? html`<li className="is-faint">${ sprintf( /* translators: %d: number of uses not listed. */ __( 'and %d more', 'strata-site-audit' ), c.found - c.uses.length ) }</li>` : null }
								</ul>`
							: null }
					</li>`
				) }
			</ul>
			${ checks.capped
				? html`<p className="strata-checks-note">${ sprintf( /* translators: %d: number of files checked now. */ _n( 'Strata checked the first %d file now. It checks every file again as it goes.', 'Strata checked the first %d files now. It checks every file again as it goes.', checks.files, 'strata-site-audit' ), checks.files ) }</p>`
				: null }
			${ checks.cannot_see ? html`<p className="strata-checks-note">${ checks.cannot_see }</p>` : null }
		</div>`;
	}

	// The danger callout for a removal that takes content held inside it: how much goes, of which kinds, in
	// how many instances and places, from the server's count.
	function NestedWarning( { nested, type } ) {
		const holders = sprintf(
			type === 'remove-block'
				? /* translators: %d: number of blocks that hold other blocks. */ _n( '%d of these blocks', '%d of these blocks', nested.holders, 'strata-site-audit' )
				: /* translators: %d: number of widgets that hold other elements. */ _n( '%d of these widgets', '%d of these widgets', nested.holders, 'strata-site-audit' ),
			nested.holders
		);
		const places = sprintf( /* translators: %d: number of places. */ _n( '%d place', '%d places', nested.places, 'strata-site-audit' ), nested.places );
		return html`<div className="strata-danger-box" role="note" aria-labelledby="strata-nested-title">
			<p className="strata-danger-title" id="strata-nested-title"><${ S.components.Icon } name="warning" size="large" />${ __( 'Everything inside goes too', 'strata-site-audit' ) }</p>
			<p>${ sprintf(
				/* translators: 1: number of items, 2: "3 of these widgets", 3: "2 places". */
				_n( '%1$d item is inside %2$s, in %3$s. It is removed with them.', '%1$d items are inside %2$s, in %3$s. They are removed with them.', nested.total, 'strata-site-audit' ),
				nested.total,
				holders,
				places
			) }</p>
			<ul className="strata-nested-types" aria-label=${ __( 'What is inside', 'strata-site-audit' ) }>
				${ nested.types.map( ( t ) => html`<li key=${ t.type }><span>${ t.label }</span><b>${ S.format.number( t.count ) }</b></li>` ) }
			</ul>
			<p>${ __( 'Check each page below first: a slider, tabs or a container usually holds headings, images and text you may want to keep. Undo puts back every page not edited since.', 'strata-site-audit' ) }</p>
		</div>`;
	}

	// Loads what the removal will touch, shows it, and runs it only on the confirm button.
	// `preview` returns a promise of the preview body; `run( args )` returns a promise of true when the fix ran.
	function RemovalDialog( { type, preview, run, onDone, onCancel, name } ) {
		const { Button, Skeleton } = S.components;
		const copy = COPY[ type ];
		const q = S.useApi( preview, [ type ] );
		const [ busy, setBusy ] = useState( false );
		const [ understood, setUnderstood ] = useState( false );
		const data = q.data;
		const item = ( data && data.item ) || name || '';
		const nested = data && ! data.refusal && data.nested && data.nested.total > 0 ? data.nested : null;
		const go = async () => {
			setBusy( true );
			// The server removes content held inside only with this confirmation.
			const ok = await run( nested ? { nested: true } : {} );
			setBusy( false );
			if ( ok ) onDone();
		};
		let body;
		if ( q.loading && ! data ) {
			body = html`<p className="strata-places-more" role="status">${ __( 'Looking for every place it is used...', 'strata-site-audit' ) }</p><${ Skeleton } rows=${ 2 } />`;
		} else if ( q.error ) {
			body = html`<p className="strata-places-error" role="alert">${ errorText( q.error ) }</p>`;
		} else if ( data && data.refusal ) {
			body = html`<p role="alert">${ data.refusal }</p>`;
		} else if ( data ) {
			body = html`<p className="strata-modal-note">${ copy.note }</p>
				${ nested ? html`<${ NestedWarning } nested=${ nested } type=${ type } />` : null }
				${ data.conditions ? html`<p>${ sprintf( /* translators: %d: number of Theme Builder display conditions. */ _n( 'It also shows on the pages its %d display condition picks, which will lose it too.', 'It also shows on the pages its %d display conditions pick, which will lose it too.', data.conditions, 'strata-site-audit' ), data.conditions ) }</p>` : null }
				<${ PlaceList } data=${ data } heading=${ copy.used } />
				${ data.checks ? html`<${ WhereChecked } checks=${ data.checks } />` : null }
				${ nested
					? html`<label className="strata-ack"><input type="checkbox" checked=${ understood } disabled=${ busy } onChange=${ ( e ) => setUnderstood( e.target.checked ) } /><span>${ __( 'I understand everything inside these will be removed too', 'strata-site-audit' ) }</span></label>`
					: null }`;
		}
		const ready = data && ! data.refusal && ! q.error;
		const blocked = !! nested && ! understood;
		return html`<${ ConfirmDialog }
			title=${ sprintf( copy.title, item ) }
			onCancel=${ busy ? () => {} : onCancel }
			footer=${ html`
				${ ready ? html`<${ Button } variant="primary" disabled=${ busy || blocked } onClick=${ go }>${ copy.action }<//>` : null }
				<${ Button } variant="quiet" className="strata-modal-cancel" disabled=${ busy } onClick=${ onCancel }>${ ready ? __( 'Cancel', 'strata-site-audit' ) : __( 'Close', 'strata-site-audit' ) }<//>
			` }
		>${ body }<//>`;
	}

	// The dialog for a finding's fix, opened from the drawer.
	function FindingFixDialog( { finding, type, onDone, onCancel, onChanged } ) {
		return html`<${ RemovalDialog }
			type=${ type }
			preview=${ () => api.get( '/findings/' + finding.id + '/fix-preview', { fix_type: type } ) }
			run=${ ( args ) => S.applyFix( finding, type, args || {}, onChanged ) }
			onDone=${ onDone }
			onCancel=${ onCancel }
		/>`;
	}

	// The dialog for an asset row on the Assets screen.
	function AssetFixDialog( { asset, type, onDone, onCancel, onChanged } ) {
		return html`<${ RemovalDialog }
			type=${ type }
			name=${ asset.label }
			preview=${ () => api.get( '/assets/' + asset.id + '/fix', { fix_type: type } ) }
			run=${ ( args ) => applyAssetFix( asset.id, type, onChanged, args ) }
			onDone=${ onDone }
			onCancel=${ onCancel }
		/>`;
	}

	Object.assign( S.components, { ConfirmDialog, RemovalDialog, FindingFixDialog, AssetFixDialog, RemovalPlaces: PlaceList, WhereChecked } );
	S.asksInDialog = asksInDialog;
	// What the dialog of a removal says it does, for anything that asks about the same fix elsewhere; null for none.
	S.dialogNote = ( type ) => ( COPY[ type ] ? COPY[ type ].note : null );
	S.REMOVAL_LABELS = Object.fromEntries( Object.keys( COPY ).map( ( k ) => [ k, COPY[ k ].action ] ) );
} )();
