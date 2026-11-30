/**
 * Code: every theme file, snippet and code widget, with what it does.
 */
( function () {
	'use strict';

	const S = window.Strata;
	const { html, el, api, __, _n, sprintf } = S;
	const { useState, useEffect, useRef } = el;

	const LANG = { php: 'PHP', css: 'CSS', js: 'JS', html: 'HTML' };

	// Where a fact sits: the lines of its whole statement or definition when Strata knows them, else its line.
	function lines( r ) {
		if ( r.start > 0 && r.end > r.start ) return sprintf( /* translators: %s: line numbers, such as 27-98. */ __( 'lines %s', 'strata-site-audit' ), r.start + '-' + r.end );
		return sprintf( /* translators: %d: line number in a file. */ __( 'line %d', 'strata-site-audit' ), r.line );
	}

	function Facts( { facts } ) {
		if ( ! facts ) return null;
		const groups = [
			[ __( 'Hooks added', 'strata-site-audit' ), ( facts.hooks_added || [] ).map( ( h ) => ( { main: h.hook, sub: sprintf( /* translators: 1: callback name, 2: hook priority. */ __( '%1$s, priority %2$s', 'strata-site-audit' ), h.callback, h.priority ), line: h.line, start: h.start_line, end: h.end_line } ) ) ],
			[ __( 'Hooks removed', 'strata-site-audit' ), ( facts.hooks_removed || [] ).map( ( h ) => ( { main: h.hook, sub: h.callback, line: h.line, start: h.start_line, end: h.end_line } ) ) ],
			[ __( 'Functions', 'strata-site-audit' ), ( facts.functions || [] ).map( ( f ) => ( { main: f.name + '()', sub: f.guarded ? __( 'guarded', 'strata-site-audit' ) : '', line: f.line, start: f.start_line, end: f.end_line } ) ) ],
			[ __( 'Shortcodes', 'strata-site-audit' ), ( facts.shortcodes || [] ).map( ( f ) => ( { main: '[' + f.tag + ']', sub: f.callback, line: f.line, start: f.start_line, end: f.end_line } ) ) ],
			[ __( 'Loads', 'strata-site-audit' ), ( facts.enqueues || [] ).map( ( f ) => ( { main: f.handle, sub: f.src || '', line: f.line, start: f.start_line, end: f.end_line } ) ) ],
			[ __( 'Unloads', 'strata-site-audit' ), ( facts.dequeues || [] ).map( ( f ) => ( { main: f.handle, sub: '', line: f.line, start: f.start_line, end: f.end_line } ) ) ],
		].filter( ( g ) => g[ 1 ].length );
		if ( ! groups.length ) return null;
		return groups.map(
			( g ) => html`<div key=${ g[ 0 ] }>
				<h3>${ g[ 0 ] }</h3>
				<ul className="strata-where">${ g[ 1 ].map( ( r, i ) => html`<li key=${ i }><span><code>${ r.main }</code> <span className="is-faint">${ r.sub }</span></span><span className="is-faint">${ lines( r ) }</span></li>` ) }</ul>
			</div>`
		);
	}

	function UnitDrawer( { id, onClose } ) {
		const { Button, CodeView, Skeleton, Tag, ErrorBox } = S.components;
		const ref = useRef( null );
		const q = S.useApi( () => api.get( '/code-units/' + id ), [ id ] );
		S.components.useDialog( ref, onClose );
		useEffect( () => {
			if ( q.data && ref.current ) ref.current.querySelector( 'h2' ).focus();
		}, [ q.data ] );
		const u = q.data;
		const m = ( u && u.meta ) || {};
		return html`<div>
			<div className="strata-drawer-backdrop" onClick=${ onClose }></div>
			<aside className="strata-drawer" ref=${ ref } role="dialog" aria-modal="true" aria-labelledby="strata-unit-title">
				${ ! u
					? html`<div className="strata-drawer-body">${ q.error
						? html`<${ ErrorBox } error=${ q.error } onRetry=${ q.reload } />`
						: html`<${ Skeleton } rows=${ 8 } />` }</div>`
					: html`<div className="strata-drawer-head">
								<div><${ Tag }>${ LANG[ m.language ] || m.language }<//> ${ m.enabled ? null : html`<${ Tag } tone="off">${ __( 'Inactive', 'strata-site-audit' ) }<//>` }</div>
								<${ Button } variant="quiet" className="strata-icon-btn" icon="close" aria-label=${ __( 'Close', 'strata-site-audit' ) } onClick=${ onClose } />
								<h2 id="strata-unit-title" tabIndex="-1">${ u.label }</h2>
							</div>
							<div className="strata-drawer-body">
								<dl className="strata-dl">
									<dt>${ __( 'Source', 'strata-site-audit' ) }</dt><dd>${ S.sourceLabel( m.source ) }</dd>
									<dt>${ __( 'Runs', 'strata-site-audit' ) }</dt><dd>${ m.location }</dd>
									${ m.file ? html`<dt>${ __( 'File', 'strata-site-audit' ) }</dt><dd><code>${ m.file }</code></dd>` : null }
									<dt>${ __( 'Size', 'strata-site-audit' ) }</dt><dd>${ S.format.count( m.lines || 0, /* translators: %d: number of lines in a file. */ _n( '%d line', '%d lines', m.lines || 0, 'strata-site-audit' ) ) }</dd>
									${ ( m.tracking || [] ).length ? html`<dt>${ __( 'Tracking', 'strata-site-audit' ) }</dt><dd>${ m.tracking.map( ( t ) => t.id ).join( ', ' ) }</dd>` : null }
									${ ( m.libraries || [] ).length ? html`<dt>${ __( 'Libraries', 'strata-site-audit' ) }</dt><dd>${ m.libraries.map( ( l ) => l.library + ( l.version ? ' ' + l.version : '' ) ).join( ', ' ) }</dd>` : null }
								</dl>
								<${ Facts } facts=${ m.facts } />
								<h3>${ __( 'Code', 'strata-site-audit' ) }</h3>
								${ u.restricted
									? html`<p className="strata-block-note">${ S.code.refusalNote( u.restriction ) || S.code.restrictedNote() }</p>`
									: html`<${ CodeView } code=${ m.code } truncated=${ m.truncated } highlightLine=${ m.facts && m.facts.parse_error ? m.facts.parse_error.line : null } />` }
							</div>
							${ m.edit_url ? html`<div className="strata-drawer-foot"><a className="strata-btn" href=${ S.format.safeUrl( m.edit_url ) } target="_blank" rel="noopener noreferrer">${ __( 'Open in its editor', 'strata-site-audit' ) }</a></div>` : null }` }
			</aside>
		</div>`;
	}

	const PER_PAGE = 50;

	/* Filtering, ordering (snippets and builder code first, then the child theme, then the parent theme) and paging happen on the server. */
	function UnitsTable() {
		const { Skeleton, Segmented, Tag, EmptyState, ErrorBox, Pagination } = S.components;
		const [ lang, setLang ] = useState( 'all' );
		const [ source, setSource ] = useState( '' );
		const [ search, setSearch ] = useState( '' );
		const [ term, setTerm ] = useState( '' );
		const [ open, setOpen ] = useState( null );
		const [ scope, setScope ] = useState( 'custom' );
		const [ page, setPage ] = useState( 1 );
		useEffect( () => {
			if ( search === term ) return undefined;
			const t = setTimeout( () => setTerm( search ), 250 );
			return () => clearTimeout( t );
		}, [ search ] );
		useEffect( () => setPage( 1 ), [ scope, lang, source, term ] );
		const q = S.useApi( () => api.getPaged( '/code-units', { scope, type: lang === 'all' ? '' : lang, source, search: term, page, per_page: PER_PAGE } ), [ scope, lang, source, term, page ] );
		const counts = S.useApi( () => api.get( '/code-units/counts', { scope, source, search: term } ), [ scope, source, term ] );
		const c = counts.data || { scope: {}, type: {}, sources: [] };
		// The chosen source is always an option, also while the counts load or after they failed: a select with
		// no option for its value shows the first one ("All sources") while the list is still filtered.
		const sources = source && ! c.sources.includes( source ) ? [ source ].concat( c.sources ) : c.sources;
		const rows = ( q.data && q.data.items ) || [];
		return html`<div className="strata-panel">
			<div className="strata-filters">
				<${ Segmented }
					label=${ __( 'Scope', 'strata-site-audit' ) }
					value=${ scope }
					onChange=${ setScope }
					options=${ [
						{ value: 'custom', label: __( 'Custom code', 'strata-site-audit' ), count: c.scope.custom },
						{ value: 'all', label: __( 'Including parent theme', 'strata-site-audit' ), count: c.scope.all },
					] }
				/>
				<${ Segmented }
					label=${ __( 'Language', 'strata-site-audit' ) }
					value=${ lang }
					onChange=${ setLang }
					options=${ [ { value: 'all', label: __( 'All', 'strata-site-audit' ), count: c.type.all } ].concat( [ 'php', 'css', 'js', 'html' ].map( ( l ) => ( { value: l, label: LANG[ l ], count: c.type[ l ] } ) ) ) }
				/>
				<span className="strata-spacer"></span>
				<label className="screen-reader-text" htmlFor="strata-code-source">${ __( 'Source', 'strata-site-audit' ) }</label>
				<select id="strata-code-source" className="strata-input" value=${ source } onChange=${ ( e ) => setSource( e.target.value ) }>
					<option value="">${ __( 'All sources', 'strata-site-audit' ) }</option>
					${ sources.map( ( s ) => html`<option key=${ s } value=${ s }>${ S.sourceLabel( s ) }</option>` ) }
				</select>
				<label className="screen-reader-text" htmlFor="strata-code-search">${ __( 'Search', 'strata-site-audit' ) }</label>
				<input id="strata-code-search" className="strata-input strata-search" type="search" placeholder=${ __( 'Search by name', 'strata-site-audit' ) } value=${ search } onInput=${ ( e ) => setSearch( e.target.value ) } />
			</div>
			${ q.loading && ! q.data
				? html`<${ Skeleton } rows=${ 8 } />`
				: q.error
					? html`<div className="strata-panel-error"><${ ErrorBox } error=${ q.error } onRetry=${ q.reload } /></div>`
				: rows.length
					? html`<div className="strata-table-wrap"><table className="strata-table">
							<thead><tr>
								<th>${ __( 'Name', 'strata-site-audit' ) }</th>
								<th>${ __( 'Source', 'strata-site-audit' ) }</th>
								<th>${ __( 'Type', 'strata-site-audit' ) }</th>
								<th>${ __( 'Runs', 'strata-site-audit' ) }</th>
								<th className="is-num">${ __( 'Hooks', 'strata-site-audit' ) }</th>
								<th>${ __( 'Tracking', 'strata-site-audit' ) }</th>
								<th className="is-shrink">${ __( 'Status', 'strata-site-audit' ) }</th>
							</tr></thead>
							<tbody>
								${ rows.map(
									( u ) => html`<tr key=${ u.id } className="is-clickable" onClick=${ () => setOpen( u.id ) }>
										<td><button type="button" className="strata-cell-name strata-cell-btn" onClick=${ ( e ) => {
											e.stopPropagation();
											setOpen( u.id );
										} }>${ u.label }</button></td>
										<td className="is-muted">${ S.sourceLabel( u.source ) }</td>
										<td>${ LANG[ u.meta.language ] || u.meta.language }</td>
										<td className="is-muted">${ u.meta.location }</td>
										<td className="is-num">${ u.hooks || '' }</td>
										<td className="is-muted"><code>${ ( u.tracking || [] ).join( ', ' ) }</code></td>
										<td className="is-shrink">${ u.meta.enabled ? html`<span className="is-muted">${ __( 'Active', 'strata-site-audit' ) }</span>` : html`<${ Tag }>${ __( 'Inactive', 'strata-site-audit' ) }<//>` }</td>
									</tr>`
								) }
							</tbody>
						</table></div>`
					: html`<${ EmptyState } title=${ __( 'No code matches', 'strata-site-audit' ) } />` }
			${ q.data ? html`<${ Pagination } page=${ page } pages=${ q.data.pages } total=${ q.data.total } onChange=${ setPage } />` : null }
			${ open ? html`<${ UnitDrawer } id=${ open } onClose=${ () => setOpen( null ) } />` : null }
		</div>`;
	}

	function CodeUnitsScreen() {
		const { FindingsTable, NoScanYet, Button, StaleNote } = S.components;
		const has = S.useHasScan();
		const [ busy, setBusy ] = useState( false );
		const check = async () => {
			setBusy( true );
			try {
				const r = await api.post( '/theme-integrity', {} );
				if ( r.status === 'ok' ) S.toast( __( 'The parent theme matches its WordPress.org release.', 'strata-site-audit' ) );
				else if ( r.status === 'modified' ) S.toast( S.format.count( r.files.length, /* translators: %d: number of changed files. */ _n( '%d file differs from the release. See the findings below.', '%d files differ from the release. See the findings below.', r.files.length, 'strata-site-audit' ) ) );
				else S.toast( r.reason || __( 'No release to compare against.', 'strata-site-audit' ) );
				window.dispatchEvent( new Event( 'strata:changed' ) );
			} catch ( e ) {
				S.toast( e.message, { error: true } );
			}
			setBusy( false );
		};
		if ( has.loaded && ! has.has ) return html`<${ NoScanYet } />`;
		return html`<section>
			<div className="strata-screen-head">
				<div>
					<h1 className="strata-title">${ __( 'Code', 'strata-site-audit' ) }</h1>
					<p className="strata-lede">${ __( 'Theme files, snippet plugins and code pasted into page builders. Code is read, never run.', 'strata-site-audit' ) }</p>
				</div>
				<div className="strata-actions">
					<${ Button } onClick=${ check } disabled=${ busy } title=${ __( 'Downloads the matching release from WordPress.org and compares files', 'strata-site-audit' ) }>${ busy ? __( 'Comparing...', 'strata-site-audit' ) : __( 'Compare parent theme', 'strata-site-audit' ) }<//>
				</div>
			</div>
			<${ StaleNote } scanner="code-inventory" />
			<div className="strata-section">
				<h2 className="strata-section-title">${ __( 'Code issues', 'strata-site-audit' ) }</h2>
				<${ FindingsTable } query=${ { scanner: 'code-inventory' } } />
			</div>
			<${ S.Slot } name="code.plugins" />
			<div className="strata-section">
				<h2 className="strata-section-title">${ __( 'All code', 'strata-site-audit' ) }</h2>
				<${ UnitsTable } />
			</div>
		</section>`;
	}

	// Code, CSS and Conflicts are all about code, so they share one tab with a sub-route each.
	const SUBS = [
		{ sub: '', label: __( 'Code', 'strata-site-audit' ), screen: () => CodeUnitsScreen },
		{ sub: 'css', label: 'CSS', screen: () => S.components.CssScreen },
		{ sub: 'conflicts', label: __( 'Conflicts', 'strata-site-audit' ), screen: () => S.components.ConflictsScreen },
	];

	function CodeScreen( { sub, params, counts = {} } ) {
		const { Count } = S.components;
		const current = SUBS.find( ( x ) => x.sub === sub ) || SUBS[ 0 ];
		const Screen = current.screen();
		const subnav = useRef( null );
		S.components.useScrollHint( subnav, current.sub );
		return html`<${ el.Fragment }>
			<nav className="strata-subnav" ref=${ subnav } aria-label=${ __( 'Code sections', 'strata-site-audit' ) }>
				${ SUBS.map(
					( x ) => html`<a key=${ x.sub } href=${ '#code' + ( x.sub ? '/' + x.sub : '' ) } aria-current=${ x === current ? 'page' : undefined }>
						${ x.label }<${ Count } counts=${ counts[ 'code/' + x.sub ] } />
					</a>`
				) }
			</nav>
			<${ Screen } key=${ current.sub } params=${ params } />
		<//>`;
	}

	S.register( 'code', __( 'Code', 'strata-site-audit' ), CodeScreen );
} )();
