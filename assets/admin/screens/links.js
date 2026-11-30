/**
 * Links: broken links, redirects and every crawled URL.
 */
( function () {
	'use strict';

	const S = window.Strata;
	const { html, el, api, __, _n, sprintf } = S;
	const STATUS_WORDS = {
		301: __( 'Moved', 'strata-site-audit' ),
		302: __( 'Found', 'strata-site-audit' ),
		307: __( 'Redirect', 'strata-site-audit' ),
		308: __( 'Redirect', 'strata-site-audit' ),
		401: __( 'Needs login', 'strata-site-audit' ),
		403: __( 'Forbidden', 'strata-site-audit' ),
		404: __( 'Not found', 'strata-site-audit' ),
		410: __( 'Gone', 'strata-site-audit' ),
		429: __( 'Rate limited', 'strata-site-audit' ),
		500: __( 'Server error', 'strata-site-audit' ),
		503: __( 'Unavailable', 'strata-site-audit' ),
	};
	const { useState, useEffect } = el;

	function statusCell( row ) {
		if ( row.status === null || row.status === undefined ) return html`<span className="is-faint">${ row.internal ? __( 'Not checked', 'strata-site-audit' ) : __( 'External', 'strata-site-audit' ) }</span>`;
		if ( row.status === 0 ) return html`<span className="strata-status-bad" title=${ row.error || '' }>${ __( 'No response', 'strata-site-audit' ) }</span>`;
		const cls = row.status >= 400 ? 'strata-status-bad' : row.status >= 300 ? 'strata-status-warn' : undefined;
		// A colored code also says what it means; color alone is not a label.
		const word = STATUS_WORDS[ row.status ] || ( row.status >= 500 ? __( 'Server error', 'strata-site-audit' ) : row.status >= 400 ? __( 'Error', 'strata-site-audit' ) : row.status >= 300 ? __( 'Redirect', 'strata-site-audit' ) : '' );
		return html`<span className=${ cls }>${ row.status }${ cls && word ? html`<span className="strata-status-word">${ word }</span>` : null }</span>`;
	}

	function AllUrls() {
		const { Segmented, Skeleton, EmptyState, ErrorBox, Pagination } = S.components;
		const [ cls, setCls ] = useState( 'broken' );
		const [ page, setPage ] = useState( 1 );
		const [ search, setSearch ] = useState( '' );
		const [ term, setTerm ] = useState( '' );
		useEffect( () => {
			const t = setTimeout( () => setTerm( search ), 250 );
			return () => clearTimeout( t );
		}, [ search ] );
		useEffect( () => setPage( 1 ), [ cls, term ] );
		const params = { page, per_page: 50, search: term };
		if ( cls === 'external' ) params.internal = 'false';
		else if ( cls !== 'all' ) {
			params.status_class = cls;
			params.internal = 'true';
		}
		const q = S.useApi( () => api.getPaged( '/links', params ), [ cls, page, term ] );
		const rows = ( q.data && q.data.items ) || [];
		return html`<div className="strata-panel">
			<div className="strata-filters">
				<${ Segmented }
					label=${ __( 'Status', 'strata-site-audit' ) }
					value=${ cls }
					onChange=${ setCls }
					options=${ [
						{ value: 'broken', label: __( 'Broken', 'strata-site-audit' ) },
						{ value: '3xx', label: __( 'Redirected', 'strata-site-audit' ) },
						{ value: '2xx', label: __( 'OK', 'strata-site-audit' ) },
						{ value: 'unchecked', label: __( 'Not checked', 'strata-site-audit' ) },
						{ value: 'external', label: __( 'External', 'strata-site-audit' ) },
						{ value: 'all', label: __( 'All', 'strata-site-audit' ) },
					] }
				/>
				<span className="strata-spacer"></span>
				<label className="screen-reader-text" htmlFor="strata-url-search">${ __( 'Search URLs', 'strata-site-audit' ) }</label>
				<input id="strata-url-search" className="strata-input strata-search" type="search" placeholder=${ __( 'Search URLs', 'strata-site-audit' ) } value=${ search } onInput=${ ( e ) => setSearch( e.target.value ) } />
			</div>
			${ q.loading && ! q.data
				? html`<${ Skeleton } rows=${ 6 } />`
				: q.error
					? html`<div className="strata-panel-error"><${ ErrorBox } error=${ q.error } onRetry=${ q.reload } /></div>`
				: rows.length
					? html`<div className="strata-table-wrap"><table className="strata-table">
							<thead><tr>
								<th>URL</th>
								<th className="is-shrink">${ __( 'Status', 'strata-site-audit' ) }</th>
								<th className="is-num">${ __( 'Found on', 'strata-site-audit' ) }</th>
							</tr></thead>
							<tbody>
								${ rows.map(
									( r ) => html`<tr key=${ r.id }>
										<td><${ UrlCell } url=${ r.url } shown=${ S.format.path( r.url ) } />${ r.hops && r.hops.length ? html`<span className="strata-cell-sub strata-url" title=${ r.final_url }>→ ${ S.format.path( r.final_url ) }</span>` : null }</td>
										<td className="is-shrink">${ statusCell( r ) }</td>
										<td className="is-num">${ ( r.found_on || [] ).length || '' }</td>
									</tr>`
								) }
							</tbody>
						</table></div>`
					: html`<${ EmptyState } title=${ cls === 'broken' ? __( 'No broken URLs', 'strata-site-audit' ) : __( 'Nothing here', 'strata-site-audit' ) } />` }
			${ q.data ? html`<${ Pagination } page=${ page } pages=${ q.data.pages } total=${ q.data.total } onChange=${ setPage } />` : null }
		</div>`;
	}

	// Copies text to the clipboard; navigator.clipboard is missing on http:// admin sites, so the legacy command
	// is the fallback.
	function copyText( text ) {
		const done = () => S.toast( __( 'Address copied.', 'strata-site-audit' ) );
		const fail = () => S.toast( __( 'Could not copy. Select the address and copy it by hand.', 'strata-site-audit' ), { error: true } );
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
		if ( navigator.clipboard && window.isSecureContext ) navigator.clipboard.writeText( text ).then( done ).catch( legacy );
		else legacy();
	}

	// An address in a table cell: wraps instead of widening the table, at most three lines, with the whole
	// address on hover and a copy button.
	function UrlCell( { url, shown } ) {
		const text = shown || url;
		return html`<span className="strata-url-cell">
			<code className="strata-url" title=${ url }>${ text }</code>
			<button type="button" className="strata-copy" aria-label=${ sprintf( /* translators: %s: an address. */ __( 'Copy %s', 'strata-site-audit' ), url ) } title=${ __( 'Copy', 'strata-site-audit' ) } onClick=${ ( e ) => {
				e.stopPropagation();
				copyText( url );
			} }><${ S.components.Icon } name="copy" size="small" /></button>
		</span>`;
	}
	S.components.UrlCell = UrlCell;

	// What a tested rule does for a visitor. Problems are tags in the severity colors; a rule that works is plain text.
	const OUTCOMES = {
		works: { label: __( 'Works', 'strata-site-audit' ) },
		broken: { label: __( 'Broken target', 'strata-site-audit' ), tone: 'bad', problem: true },
		loop: { label: __( 'Loop', 'strata-site-audit' ), tone: 'bad', problem: true },
		chain: { label: __( 'Chain', 'strata-site-audit' ), tone: 'warn', problem: true },
		'no-redirect': { label: __( 'Does not redirect', 'strata-site-audit' ), tone: 'warn', problem: true },
		shadowed: { label: __( 'Overridden', 'strata-site-audit' ), tone: 'warn', problem: true },
		unchecked: { label: __( 'Could not check', 'strata-site-audit' ) },
		pattern: { label: __( 'Not tested', 'strata-site-audit' ) },
		off: { label: __( 'Not tested', 'strata-site-audit' ) },
	};

	// A rule's identity across reloads of the list: its plugin and its id there.
	const ruleKey = ( r ) => r.source + ':' + r.native_id;

	const pause = ( ms ) => new Promise( ( done ) => setTimeout( done, ms ) );

	// Test all: asks the server for one chunk of rules at a time, so no request outlives the host's time limit,
	// and waits when the server says the site is busy. Results are keyed by plugin and rule id (ruleKey).
	function useRedirectTest() {
		const [ state, setState ] = useState( null );
		const live = el.useRef( true );
		const stopped = el.useRef( false );
		// Each start takes the next number; a loop whose number is no longer the current one is over.
		const runId = el.useRef( 0 );
		useEffect( () => () => ( live.current = false ), [] );
		const start = async () => {
			const run = ++runId.current;
			const mine = () => live.current && runId.current === run;
			stopped.current = false;
			let offset = 0;
			let results = {};
			setState( { running: true, done: 0, total: null, results } );
			try {
				while ( offset !== null && mine() && ! stopped.current ) {
					const r = await api.post( '/redirects/test', { offset } );
					results = { ...results };
					( r.results || [] ).forEach( ( x ) => ( results[ ruleKey( x ) ] = x ) );
					offset = r.next;
					if ( ! mine() ) return;
					setState( { running: offset !== null && ! stopped.current, stopped: offset !== null && stopped.current, done: offset === null ? r.total : offset, total: r.total, results } );
					if ( offset !== null && r.wait_ms ) await pause( r.wait_ms );
				}
			} catch ( e ) {
				if ( mine() ) setState( ( cur ) => ( { ...( cur || {} ), running: false, error: e } ) );
			}
		};
		const stop = () => {
			stopped.current = true;
			setState( ( cur ) => ( cur ? { ...cur, running: false, stopped: true } : cur ) );
		};
		return { state, start, stop };
	}

	function TestCell( { result } ) {
		const { Tag } = S.components;
		if ( ! result ) return html`<span className="is-faint">${ __( 'Not tested yet', 'strata-site-audit' ) }</span>`;
		const o = OUTCOMES[ result.outcome ] || OUTCOMES.unchecked;
		const where = result.final_url ? S.format.path( result.final_url ) : '';
		const status = result.status ? ' (' + result.status + ')' : '';
		return html`<div className="strata-test-cell">
			${ o.tone ? html`<${ Tag } tone=${ o.tone }>${ o.label }<//>` : html`<span className=${ result.outcome === 'works' ? 'strata-test-ok' : 'is-muted' }>${ o.label }</span>` }
			${ where && result.outcome !== 'off' && result.outcome !== 'pattern' ? html`<span className="strata-cell-sub strata-url" title=${ result.final_url }>→ ${ where }${ status }</span>` : null }
			${ result.message ? html`<span className="strata-cell-sub">${ result.message }</span>` : null }
		</div>`;
	}

	// One line that sums up a finished or running test: "Tested 40 of 143: 30 work, 2 broken targets, ...".
	function testSummary( t ) {
		const list = Object.values( t.results || {} );
		const n = ( k ) => list.filter( ( r ) => r.outcome === k ).length;
		const parts = [
			[ n( 'works' ), _n( '%d works', '%d work', n( 'works' ), 'strata-site-audit' ) ],
			[ n( 'broken' ), _n( '%d broken target', '%d broken targets', n( 'broken' ), 'strata-site-audit' ) ],
			[ n( 'loop' ), _n( '%d loop', '%d loops', n( 'loop' ), 'strata-site-audit' ) ],
			[ n( 'chain' ), _n( '%d chain', '%d chains', n( 'chain' ), 'strata-site-audit' ) ],
			[ n( 'no-redirect' ), _n( '%d does not redirect', '%d do not redirect', n( 'no-redirect' ), 'strata-site-audit' ) ],
			[ n( 'shadowed' ), _n( '%d answered by another redirect first', '%d answered by another redirect first', n( 'shadowed' ), 'strata-site-audit' ) ],
			[ n( 'unchecked' ), _n( '%d could not be checked', '%d could not be checked', n( 'unchecked' ), 'strata-site-audit' ) ],
		]
			.filter( ( p ) => p[ 0 ] > 0 )
			.map( ( p ) => S.format.count( p[ 0 ], p[ 1 ] ) );
		const head = t.running
			? sprintf( /* translators: 1: rules tested so far, 2: all rules. */ __( 'Testing %1$s of %2$s', 'strata-site-audit' ), S.format.number( t.done ), t.total === null ? '...' : S.format.number( t.total ) )
			: t.stopped
				? sprintf( /* translators: %s: number of rules tested. */ __( 'Stopped after %s rules', 'strata-site-audit' ), S.format.number( t.done ) )
				: sprintf( /* translators: %s: number of rules tested. */ __( 'Tested %s rules', 'strata-site-audit' ), S.format.number( t.done ) );
		return parts.length ? head + ': ' + parts.join( ', ' ) + '.' : head + '.';
	}

	function Redirects() {
		const { Skeleton, EmptyState, ErrorBox, Tag, Button, Segmented } = S.components;
		const q = S.useApi( () => api.get( '/redirects' ), [] );
		const test = useRedirectTest();
		const [ show, setShow ] = useState( 'all' );
		const [ exporting, setExporting ] = useState( false );
		const rows = q.data || [];
		const t = test.state;
		const exportCsv = () => {
			setExporting( true );
			api.download( '/redirects/export', 'redirects.csv' )
				.catch( ( e ) => S.toast( ( e && e.message ) || __( 'Export failed.', 'strata-site-audit' ), { error: true } ) )
				.finally( () => setExporting( false ) );
		};
		const upgrade = S.boot.upgradeUrl;
		const toolbar = html`<div className="strata-filters strata-redirect-tools">
			<span className="is-muted">${ q.data ? S.format.count( rows.length, /* translators: %d: number of redirect rules. */ _n( '%d rule', '%d rules', rows.length, 'strata-site-audit' ) ) : '' }</span>
			<span className="strata-spacer"></span>
			${ t && t.running
				? html`<${ Button } size="small" onClick=${ test.stop }>${ __( 'Stop test', 'strata-site-audit' ) }<//>`
				: html`<${ Button } size="small" disabled=${ ! rows.length } onClick=${ test.start }>${ t ? __( 'Test again', 'strata-site-audit' ) : __( 'Test all', 'strata-site-audit' ) }<//>` }
			<${ Button } size="small" icon="download" disabled=${ ! rows.length || exporting } onClick=${ exportCsv }>${ __( 'Export CSV', 'strata-site-audit' ) }<//>
			<${ S.Slot }
				name="links.redirects.tools"
				onImported=${ q.reload }
				fallback=${ upgrade
					? html`<a className="strata-menu-note strata-locked-tool" href=${ upgrade }>${ __( 'Import CSV', 'strata-site-audit' ) } <${ Tag } tone="accent">${ __( 'Pro', 'strata-site-audit' ) }<//></a>`
					: html`<span className="strata-menu-note strata-locked-tool">${ __( 'Import CSV', 'strata-site-audit' ) } <${ Tag } tone="accent">${ __( 'Pro', 'strata-site-audit' ) }<//></span>` }
			/>
		</div>`;
		let body;
		if ( q.loading && ! q.data ) body = html`<${ Skeleton } rows=${ 5 } />`;
		else if ( q.error ) body = html`<div className="strata-panel-error"><${ ErrorBox } error=${ q.error } onRetry=${ q.reload } /></div>`;
		else if ( ! rows.length ) body = html`<${ EmptyState } title=${ __( 'No redirects', 'strata-site-audit' ) }>${ __( 'None of the supported redirect plugins has rules on this site.', 'strata-site-audit' ) }<//>`;
		else {
			const results = ( t && t.results ) || {};
			const problems = rows.map( ( r, i ) => i ).filter( ( i ) => results[ ruleKey( rows[ i ] ) ] && ( OUTCOMES[ results[ ruleKey( rows[ i ] ) ].outcome ] || {} ).problem );
			const shown = show === 'problems' && t ? problems : rows.map( ( r, i ) => i );
			body = html`
				${ t
					? html`<div className="strata-filters strata-test-summary">
							<span role="status" aria-live="polite">${ t.running ? html`<span className="strata-spinner" aria-hidden="true"></span>` : null }${ testSummary( t ) }</span>
							${ t.error ? html`<span className="strata-status-bad" role="alert">${ ( t.error && t.error.message ) || __( 'The test stopped.', 'strata-site-audit' ) }</span>` : null }
							<span className="strata-spacer"></span>
							<${ Segmented }
								label=${ __( 'Show', 'strata-site-audit' ) }
								value=${ show }
								onChange=${ setShow }
								options=${ [
									{ value: 'all', label: __( 'All rules', 'strata-site-audit' ) },
									{ value: 'problems', label: sprintf( /* translators: %s: number of rules with a problem. */ __( 'Problems (%s)', 'strata-site-audit' ), S.format.number( problems.length ) ) },
								] }
							/>
						</div>`
					: null }
				${ shown.length
					? html`<div className="strata-table-wrap"><table className="strata-table">
						<thead><tr>
							<th>${ __( 'From', 'strata-site-audit' ) }</th>
							<th>${ __( 'To', 'strata-site-audit' ) }</th>
							<th className="is-shrink">${ __( 'Code', 'strata-site-audit' ) }</th>
							<th className="is-shrink">${ __( 'Managed by', 'strata-site-audit' ) }</th>
							${ t ? html`<th>${ __( 'Test', 'strata-site-audit' ) }</th>` : null }
							<th className="is-shrink"><span className="screen-reader-text">${ __( 'Edit', 'strata-site-audit' ) }</span></th>
						</tr></thead>
						<tbody>
							${ shown.map( ( i ) => {
								const r = rows[ i ];
								return html`<tr key=${ i }>
									<td><${ UrlCell } url=${ r.from } />${ r.regex || ! r.enabled ? html`<span className="strata-cell-tags">${ r.regex ? html`<${ Tag }>${ __( 'Pattern', 'strata-site-audit' ) }<//>` : null } ${ r.enabled ? null : html`<${ Tag } tone="off">${ __( 'Off', 'strata-site-audit' ) }<//>` }</span>` : null }</td>
									<td><${ UrlCell } url=${ r.to } shown=${ S.format.path( r.to ) } /></td>
									<td className="is-shrink">${ r.code }</td>
									<td className="is-shrink is-muted">${ r.source_label }</td>
									${ t ? html`<td><${ TestCell } result=${ results[ ruleKey( r ) ] } /></td>` : null }
									<td className="is-shrink">${ r.edit_url && r.source !== 'strata' ? html`<a href=${ S.format.safeUrl( r.edit_url ) } target="_blank" rel="noopener noreferrer">${ __( 'Edit', 'strata-site-audit' ) }</a>` : null }</td>
								</tr>`;
							} ) }
						</tbody>
					</table></div>`
					: html`<${ EmptyState } title=${ __( 'No problems found', 'strata-site-audit' ) }>${ __( 'Every rule tested so far works, or could not be tested.', 'strata-site-audit' ) }<//>` }`;
		}
		return html`<div className="strata-panel">
			${ toolbar }
			<${ S.Slot } name="links.redirects.panel" onImported=${ q.reload } />
			${ body }
		</div>`;
	}

	function NotFoundFallback() {
		const { Tag } = S.components;
		return html`<div className="strata-panel strata-pad"><${ S.components.ProNote }>${ __( 'Strata Pro records the missing pages real visitors hit, with a suggested redirect for each.', 'strata-site-audit' ) }<//></div>`;
	}

	function LinksScreen( { params } ) {
		const { Tabs, FindingsTable, NoScanYet, StaleNote } = S.components;
		const has = S.useHasScan();
		const [ tab, setTab ] = useState( params.tab || 'problems' );
		const noScan = has.loaded && ! has.has;
		return html`<section>
			<${ Tabs }
				lead
				value=${ tab }
				onChange=${ setTab }
				tabs=${ [
					{ value: 'problems', label: __( 'Problems', 'strata-site-audit' ) },
					{ value: 'redirects', label: __( 'Redirects', 'strata-site-audit' ) },
					{ value: 'urls', label: __( 'All URLs', 'strata-site-audit' ) },
					{ value: '404', label: __( 'Visitor 404s', 'strata-site-audit' ) },
				] }
			>
				<div className="strata-screen-head">
					<div>
						<h1 className="strata-title">${ __( 'Links', 'strata-site-audit' ) }</h1>
						<p className="strata-lede">${ __( 'Every page, link, image and file Strata found by crawling the site, plus redirects from every redirect plugin.', 'strata-site-audit' ) }</p>
					</div>
				</div>
				${ noScan && tab !== '404' && tab !== 'redirects' ? html`<${ NoScanYet } />` : null }
				${ ! noScan && tab === 'problems'
					? html`<${ StaleNote } area="links" /><${ FindingsTable } query=${ { area: 'links' } } emptyTitle=${ __( 'No link or page problems found', 'strata-site-audit' ) } />`
					: null }
				${ tab === 'redirects' ? html`<${ Redirects } />` : null }
				${ ! noScan && tab === 'urls' ? html`<${ AllUrls } />` : null }
				${ tab === '404' ? html`<${ S.Slot } name="links.404" fallback=${ html`<${ NotFoundFallback } />` } />` : null }
			<//>
		</section>`;
	}

	S.register( 'links', __( 'Links', 'strata-site-audit' ), LinksScreen );
} )();
