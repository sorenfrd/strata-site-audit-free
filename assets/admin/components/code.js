/**
 * Read-only code views: a whole file with one highlighted line, and the blocks a finding says to delete
 * ("Delete lines 27-98") with the dialog that deletes one.
 */
( function () {
	'use strict';

	const S = window.Strata;
	const { html, el, api, __, sprintf } = S;
	const { useEffect, useRef, useState } = el;

	function CodeView( { code, highlightLine, truncated } ) {
		const ref = useRef( null );
		const lines = String( code || '' ).split( '\n' );
		useEffect( () => {
			if ( highlightLine && ref.current ) {
				const li = ref.current.querySelector( '.is-hl' );
				if ( li ) li.scrollIntoView( { block: 'center' } );
			}
		}, [ highlightLine, code ] );
		return html`<div className="strata-code" ref=${ ref } tabIndex="0" aria-label=${ __( 'Source code', 'strata-site-audit' ) }>
			<ol>
				${ lines.map( ( line, i ) => html`<li key=${ i } className=${ i + 1 === highlightLine ? 'is-hl' : undefined }>${ line || ' ' }</li>` ) }
			</ol>
			${ truncated ? html`<div className="strata-code-note">${ __( 'Only the first 256 KB is shown.', 'strata-site-audit' ) }</div>` : null }
		</div>`;
	}

	// "27-98", or "41" for one line.
	const range = ( start, end ) => ( start === end ? String( start ) : start + '-' + end );

	// "Delete lines 27-98" or "Delete line 41".
	function deleteLabel( start, end ) {
		return start === end
			? sprintf( /* translators: %s: line number. */ __( 'Delete line %s', 'strata-site-audit' ), range( start, end ) )
			: sprintf( /* translators: %s: line numbers, such as 27-98. */ __( 'Delete lines %s', 'strata-site-audit' ), range( start, end ) );
	}

	// "Lines 27-98" or "Line 41": names a block without saying what to do with it (a block the user may not see).
	function linesLabel( start, end ) {
		return start === end
			? sprintf( /* translators: %s: line number. */ __( 'Line %s', 'strata-site-audit' ), range( start, end ) )
			: sprintf( /* translators: %s: line numbers, such as 27-98. */ __( 'Lines %s', 'strata-site-audit' ), range( start, end ) );
	}

	// "Open at lines 27-98" or "Open at line 41": a link into the code's own editor with those lines selected.
	function openLabel( start, end ) {
		return start === end
			? sprintf( /* translators: %s: line number. */ __( 'Open at line %s', 'strata-site-audit' ), range( start, end ) )
			: sprintf( /* translators: %s: line numbers, such as 27-98. */ __( 'Open at lines %s', 'strata-site-audit' ), range( start, end ) );
	}

	// Where a block's own editor link goes when Strata cannot select the lines there.
	function editLabel( block ) {
		if ( block.file ) return __( 'Open in the Theme File Editor', 'strata-site-audit' );
		if ( /^elementor-/.test( block.source || '' ) ) return __( 'Open in Elementor', 'strata-site-audit' );
		return __( 'Open in its editor', 'strata-site-audit' );
	}

	// Whether a finding's evidence names any block of lines (on itself, a side, a copy or a losing rule).
	function hasBlocks( value, depth = 0 ) {
		if ( ! value || typeof value !== 'object' || depth > 3 ) return false;
		if ( value.start_line > 0 && value.end_line >= value.start_line ) return true;
		return Object.keys( value ).some( ( k ) => hasBlocks( value[ k ], depth + 1 ) );
	}

	const sameBlock = ( b, args ) => b.unit_id === args.unit_id && b.start_line === Number( args.start_line ) && b.end_line === Number( args.end_line );

	// The block lines and two lines either side, dimmed, with the block marked. `only` shows the block alone.
	function BlockLines( { block, only } ) {
		const lines = block.lines.filter( ( l ) => ! only || l.in );
		const cut = block.clipped ? Math.floor( lines.length / 2 ) : -1;
		return html`<div className="strata-code strata-code-block" tabIndex="0" aria-label=${ sprintf( /* translators: %s: line numbers, such as 27-98. */ __( 'Lines %s', 'strata-site-audit' ), range( block.start_line, block.end_line ) ) }>
			<ol>
				${ lines.map(
					( l, i ) => html`<li key=${ l.n } className=${ S.cx( l.in ? 'is-del' : 'is-ctx', i === cut && 'is-cut' ) } data-n=${ l.n }>${ l.text || ' ' }</li>`
				) }
			</ol>
		</div>`;
	}

	function copyText( text ) {
		const done = () => S.toast( __( 'Lines copied.', 'strata-site-audit' ) );
		const fail = () => S.toast( __( 'Could not copy. Select the lines and copy them by hand.', 'strata-site-audit' ), { error: true } );
		// navigator.clipboard is missing on http:// admin sites; fall back to the legacy command.
		const legacy = () => {
			const ta = document.createElement( 'textarea' );
			ta.value = text;
			ta.setAttribute( 'readonly', '' );
			ta.style.position = 'fixed';
			ta.style.opacity = '0';
			document.body.appendChild( ta );
			ta.select();
			let ok = false;
			try {
				ok = document.execCommand( 'copy' );
			} catch ( e ) {
				ok = false;
			}
			ta.remove();
			( ok ? done : fail )();
		};
		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( text ).then( done ).catch( legacy );
		} else {
			legacy();
		}
	}

	// A network-wide snippet the user may not manage: the server sends no code, so say why in one line.
	// Same words as the server's refusal to change one (CodeAccess::change_message), for reading as well as changing.
	function networkNote() {
		return __( 'This is a network snippet. Only a network admin can see or change it.', 'strata-site-audit' );
	}

	// Code the user's role may not see: a theme PHP file when the Theme File Editor is closed to them, a
	// snippet the snippet plugin keeps from them. The server sends no code, so say so in one line.
	function restrictedNote() {
		return __( 'Your account is not allowed to see this code.', 'strata-site-audit' );
	}

	// The one line for code the user may not read, from the `restriction` of a unit or a block (CodeUnitsController
	// sends the same two codes in both), or null for any other value.
	function refusalNote( restriction ) {
		if ( restriction === 'strata_network_snippet' ) return networkNote();
		return restriction === 'strata_code_restricted' ? restrictedNote() : null;
	}

	// The one line for a block the server sent no code for. A block held back without a code it knows is said to
	// be a network snippet, as before the codes existed.
	function blockRefusal( block ) {
		return refusalNote( block.restriction ) || networkNote();
	}

	// What to do with a block Strata does not delete itself.
	function byHand( block ) {
		if ( block.file ) {
			return sprintf( /* translators: %s: line numbers, such as 27-98. */ __( 'Strata never edits theme files: open the file and delete lines %s.', 'strata-site-audit' ), range( block.start_line, block.end_line ) );
		}
		return sprintf( /* translators: %s: line numbers, such as 27-98. */ __( 'Strata cannot edit where this code is stored. Open it in its own editor and delete lines %s.', 'strata-site-audit' ), range( block.start_line, block.end_line ) );
	}

	// One block: what to do with it, its lines, Copy, and Delete when Strata can delete it.
	function Block( { finding, block, onAsk } ) {
		const { Button, Tag } = S.components;
		const keep = block.role === 'keep';
		const open = finding.status === 'open';
		const text = block.lines.filter( ( l ) => l.in ).map( ( l ) => l.text ).join( '\n' );
		return html`<div className=${ S.cx( 'strata-block', keep && 'is-keep' ) }>
			<div className="strata-block-head">
				<span className="strata-block-title">${ block.restricted
					? linesLabel( block.start_line, block.end_line )
					: keep
						? ( block.start_line === block.end_line
							? sprintf( /* translators: %s: line number. */ __( 'Keep line %s', 'strata-site-audit' ), range( block.start_line, block.end_line ) )
							: sprintf( /* translators: %s: line numbers, such as 27-98. */ __( 'Keep lines %s', 'strata-site-audit' ), range( block.start_line, block.end_line ) ) )
						: deleteLabel( block.start_line, block.end_line ) }</span>
				${ block.restricted ? null : keep ? html`<${ Tag } tone="accent">${ __( 'Keep', 'strata-site-audit' ) }<//>` : html`<${ Tag }>${ __( 'Delete', 'strata-site-audit' ) }<//>` }
			</div>
			<p className="strata-block-where">${ block.label } <span className="is-faint">${ S.sourceLabel( block.source ) }</span></p>
			${ block.restricted
				? html`<p className="strata-block-note">${ blockRefusal( block ) }</p>`
				: block.missing
					? html`<p className="strata-block-note">${ __( 'Strata no longer has the code this scan read. Run a new scan to see these lines.', 'strata-site-audit' ) }</p>`
					: html`<${ BlockLines } block=${ block } />` }
			${ ! keep && ! block.deletable && ! block.restricted ? html`<p className="strata-block-note">${ byHand( block ) }</p>` : null }
			${ block.restricted ? null : html`<div className="strata-step-actions">
				${ ! keep && block.deletable && open && ! block.missing ? html`<${ Button } variant="primary" size="small" onClick=${ () => onAsk( block ) }>${ deleteLabel( block.start_line, block.end_line ) }<//>` : null }
				${ ! block.missing ? html`<${ Button } size="small" onClick=${ () => copyText( text ) }>${ __( 'Copy', 'strata-site-audit' ) }<//>` : null }
				${ block.jump_url
					? html`<a className="strata-jump" href=${ S.format.safeUrl( block.jump_url ) } target="_blank" rel="noopener noreferrer">${ openLabel( block.start_line, block.end_line ) }</a>`
					: block.edit_url
						? html`<a href=${ S.format.safeUrl( block.edit_url ) } target="_blank" rel="noopener noreferrer">${ editLabel( block ) }</a>`
						: null }
			</div>` }
		</div>`;
	}

	// Every block a finding names, from the server (the code is never in the evidence).
	function CodeBlocks( { finding, onChanged, onDone } ) {
		const { Skeleton, ErrorBox } = S.components;
		const q = S.useApi( () => api.get( '/code-units/blocks', { finding_id: finding.id } ), [ finding.id ] );
		const [ asking, setAsking ] = useState( null );
		if ( q.loading && ! q.data ) return html`<${ Skeleton } rows=${ 4 } />`;
		if ( q.error ) return html`<${ ErrorBox } error=${ q.error } onRetry=${ q.reload } />`;
		const blocks = ( q.data && q.data.blocks ) || [];
		if ( ! blocks.length ) return null;
		return html`<div className="strata-blocks">
			${ blocks.map( ( b ) => html`<${ Block } key=${ b.unit_id + ':' + b.start_line } finding=${ finding } block=${ b } onAsk=${ setAsking } />` ) }
			${ asking
				? html`<${ DeleteBlockDialog }
						finding=${ finding }
						args=${ { unit_id: asking.unit_id, start_line: asking.start_line, end_line: asking.end_line } }
						onCancel=${ () => setAsking( null ) }
						onDone=${ () => {
							setAsking( null );
							if ( onDone ) onDone();
						} }
						onChanged=${ onChanged }
					/>`
				: null }
		</div>`;
	}

	// The question before Strata deletes lines: which lines, from where, the exact code, and what is left.
	// `args` names the block; without it the finding's only deletable block is meant.
	function DeleteBlockDialog( { finding, args, onCancel, onDone, onChanged } ) {
		const { Button, Skeleton, ConfirmDialog } = S.components;
		const q = S.useApi( () => api.get( '/code-units/blocks', { finding_id: finding.id } ), [ finding.id ] );
		const [ busy, setBusy ] = useState( false );
		const blocks = ( q.data && q.data.blocks ) || [];
		const deletable = blocks.filter( ( b ) => b.deletable );
		const block = args && args.unit_id ? blocks.find( ( b ) => sameBlock( b, args ) ) : deletable.length === 1 ? deletable[ 0 ] : null;
		const go = async () => {
			setBusy( true );
			const ok = await S.applyFix( finding, 'remove-code-block', args && args.unit_id ? args : {}, onChanged );
			setBusy( false );
			if ( ok ) onDone();
		};
		let body;
		if ( q.loading && ! q.data ) {
			body = html`<${ Skeleton } rows=${ 4 } />`;
		} else if ( q.error ) {
			body = html`<p className="strata-places-error" role="alert">${ q.error.message || __( 'Strata could not load the lines.', 'strata-site-audit' ) }</p>`;
		} else if ( ! block || ! block.deletable || block.missing ) {
			body = html`<p role="alert">${ block && block.restricted ? blockRefusal( block ) : block && ! block.deletable ? byHand( block ) : __( 'Strata cannot tell which lines to delete. Run a new scan and try again.', 'strata-site-audit' ) }</p>`;
		} else {
			body = html`<p>${ sprintf(
				/* translators: 1: line numbers, such as 27-98, 2: name of the code, 3: plugin or place it is stored in. */
				__( 'Strata deletes lines %1$s from "%2$s" (%3$s). Every other line stays as it is.', 'strata-site-audit' ),
				range( block.start_line, block.end_line ),
				block.label,
				S.sourceLabel( block.source )
			) }</p>
				<${ BlockLines } block=${ block } only=${ true } />
				${ block.empties ? html`<p className="strata-block-note">${ __( 'These are all of its lines, so it will be left empty. Strata keeps it, empty, and does not delete it.', 'strata-site-audit' ) }</p>` : null }
				<p className="strata-modal-note">${ __( 'Strata keeps a copy, and Undo puts the lines back unless the code is edited after. If the code changed since the scan, nothing is deleted.', 'strata-site-audit' ) }</p>`;
		}
		const ready = block && block.deletable && ! block.missing;
		return html`<${ ConfirmDialog }
			title=${ block ? sprintf( /* translators: %s: "Delete lines 27-98". */ __( '%s?', 'strata-site-audit' ), deleteLabel( block.start_line, block.end_line ) ) : __( 'Delete lines?', 'strata-site-audit' ) }
			onCancel=${ busy ? () => {} : onCancel }
			footer=${ html`
				${ ready ? html`<${ Button } variant="primary" disabled=${ busy } onClick=${ go }>${ deleteLabel( block.start_line, block.end_line ) }<//>` : null }
				<${ Button } variant="quiet" className="strata-modal-cancel" disabled=${ busy } onClick=${ onCancel }>${ ready ? __( 'Cancel', 'strata-site-audit' ) : __( 'Close', 'strata-site-audit' ) }<//>
			` }
		>${ body }<//>`;
	}

	Object.assign( S.components, { CodeView, CodeBlocks, DeleteBlockDialog } );
	S.code = { hasBlocks, deleteLabel, range, openLabel, networkNote, restrictedNote, refusalNote };
} )();
