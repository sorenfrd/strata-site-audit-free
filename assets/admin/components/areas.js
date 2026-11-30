/**
 * Audit areas: one row per module with its last run, open issues and its own Scan button.
 * Ticking rows and pressing Scan selected starts a partial scan; the server adds what each area requires.
 */
( function () {
	'use strict';

	const S = window.Strata;
	const { html, api, __, _n, sprintf } = S;
	const { useState, useEffect } = S.el;

	// The areas that show older results because the last scan that tried them could not finish: module id to
	// { since, results_at, area, scanner }, as GET /health answers it. The shell loads /health for the tab
	// counts and puts the answer here (app.js), so the notes below need no request of their own. `area` and
	// `scanner` say where the module's findings are listed; the server decides that (a Pro module keeps its
	// findings with a Free one), so no list of modules per area is kept here.
	const stale = {
		value: {},
		listeners: [],
		set( next ) {
			const value = next && typeof next === 'object' ? next : {};
			if ( JSON.stringify( value ) === JSON.stringify( this.value ) ) return;
			this.value = value;
			this.listeners.forEach( ( l ) => l( value ) );
		},
		subscribe( fn ) {
			this.listeners.push( fn );
			return () => {
				this.listeners = this.listeners.filter( ( l ) => l !== fn );
			};
		},
	};

	function useStale() {
		const [ value, setValue ] = useState( stale.value );
		useEffect( () => {
			// The answer may have arrived between the first render and this effect.
			setValue( stale.value );
			return stale.subscribe( setValue );
		}, [] );
		return value;
	}

	// One line per area whose results are older than the last scan that tried it, above the list of its
	// findings. Name the list the way its query does: area (a health area, as on Issues and Links) or scanner
	// (a scanner id, as on the other screens). With neither it is a list of every area.
	function StaleNote( { area, scanner } ) {
		const all = useStale();
		const ids = Object.keys( S.MODULE_NAMES ).filter( ( id ) => all[ id ] && ( ! area || all[ id ].area === area ) && ( ! scanner || all[ id ].scanner === scanner ) );
		if ( ! ids.length ) return null;
		return html`<div className="strata-notice-line strata-stale-note">
			${ ids.map( ( id ) => {
				const name = S.MODULE_NAMES[ id ] || id;
				const from = all[ id ].results_at;
				return html`<p key=${ id } data-module=${ id }>${ from
					? sprintf( /* translators: 1: audit area name, such as "Media". 2: relative time, such as "3 days ago". */ __( '%1$s: the last scan of this area could not finish. These results are from %2$s.', 'strata-site-audit' ), name, S.format.relative( from ) )
					: sprintf( /* translators: %s: audit area name, such as "Media". */ __( '%s: the last scan of this area could not finish. These results are from an older scan.', 'strata-site-audit' ), name ) }</p>`;
			} ) }
		</div>`;
	}

	function duration( seconds ) {
		if ( seconds < 60 ) return __( 'under a minute', 'strata-site-audit' );
		const min = Math.round( seconds / 60 );
		if ( min < 60 ) return sprintf( /* translators: %d: minutes. */ _n( '%d minute', '%d minutes', min, 'strata-site-audit' ), min );
		const h = Math.floor( min / 60 );
		const m = min % 60;
		if ( m === 0 ) return sprintf( /* translators: %d: hours. */ _n( '%d hour', '%d hours', h, 'strata-site-audit' ), h );
		return sprintf( /* translators: 1: hours, 2: minutes. */ __( '%1$d h %2$d min', 'strata-site-audit' ), h, m );
	}

	function issuesText( counts ) {
		const order = [ 'critical', 'warning', 'notice' ];
		const parts = order.filter( ( k ) => counts[ k ] ).map( ( k ) => S.severityCount( k, counts[ k ] ) );
		const worst = order.find( ( k ) => counts[ k ] );
		return { text: parts.length ? parts.join( ', ' ) : __( 'No open issues', 'strata-site-audit' ), worst };
	}

	// One row per area that can be scanned: its name over what it checks and what it also runs, when it last
	// ran, its open issues in words, and Scan (shown when the row is pointed at or holds the focus). An area of
	// Pro that cannot be scanned here is no row: the line under the list names it.
	// An area whose last scan could not finish keeps the date of the results it shows and says so on a line
	// of its own under it, with when the first such scan ended (row.last.stale). Its Scan button stays.
	function AreaRow( { row, checked, onCheck, onScan, busy } ) {
		const { Button } = S.components;
		const requires = row.requires.filter( ( id ) => id !== row.id );
		const last = row.last;
		const issues = last ? issuesText( last.counts ) : null;
		const since = last && last.stale ? last.stale.since : '';
		const when = last
			? sprintf( /* translators: %s: relative time, such as "2 hours ago". */ __( 'Scanned %s', 'strata-site-audit' ), S.format.relative( last.finished_at ) )
			: html`<span className="strata-area-never">${ __( 'Not scanned yet', 'strata-site-audit' ) }</span>`;
		return html`<div className=${ 'strata-area' + ( since ? ' is-stale' : '' ) } data-module=${ row.id }>
			<label className="strata-area-check">
				<input type="checkbox" checked=${ checked } disabled=${ busy } onChange=${ ( e ) => onCheck( e.target.checked ) } aria-label=${ sprintf( /* translators: %s: audit area name. */ __( 'Select %s', 'strata-site-audit' ), row.label ) } />
			</label>
			<div className="strata-area-main">
				<span className="strata-area-name">${ row.label }</span>
				<span className="strata-area-desc">
					${ row.description }
					${ requires.length
						? html` <span className="strata-area-requires">${ sprintf( /* translators: %s: names of other audit areas. */ __( 'Also runs %s.', 'strata-site-audit' ), requires.map( ( id ) => S.MODULE_NAMES[ id ] || id ).join( ', ' ) ) }</span>`
						: null }
				</span>
			</div>
			<div className="strata-area-last">${ when }</div>
			<div className=${ 'strata-area-issues' + ( issues && issues.worst ? ' is-' + issues.worst : '' ) }>${ issues ? issues.text : '' }</div>
			<div className="strata-area-action">
				<${ Button } size="small" disabled=${ busy } onClick=${ onScan } aria-label=${ sprintf( /* translators: %s: audit area name. */ __( 'Scan %s', 'strata-site-audit' ), row.label ) }>${ __( 'Scan', 'strata-site-audit' ) }<//>
			</div>
			${ since
				? html`<div className="strata-area-stale">${ sprintf( /* translators: %s: relative time, such as "2 days ago". */ __( 'The last scan of this area could not finish. First failed %s.', 'strata-site-audit' ), S.format.relative( since ) ) }</div>`
				: null }
		</div>`;
	}

	// children: shown under the list (the Overview puts its sources disclosure there).
	function AuditAreas( { children } ) {
		const { Skeleton, ErrorBox, Button, ProNote } = S.components;
		const scan = S.useScan();
		// A fix, an ignore or an undo anywhere changes the open issues of an area: ask again.
		const [ nudge, setNudge ] = useState( 0 );
		useEffect( () => {
			const onChange = () => setNudge( ( n ) => n + 1 );
			window.addEventListener( 'strata:changed', onChange );
			return () => window.removeEventListener( 'strata:changed', onChange );
		}, [] );
		const q = S.useApi( () => api.get( '/modules' ), [ nudge ] );
		const [ picked, setPicked ] = useState( {} );
		if ( q.loading && ! q.data ) {
			return html`<div className="strata-section strata-areas-section"><div className="strata-panel"><${ Skeleton } rows=${ 6 } /></div></div>`;
		}
		if ( q.error ) return html`<div className="strata-section"><${ ErrorBox } error=${ q.error } onRetry=${ q.reload } /></div>`;
		const rows = q.data || [];
		const busy = !! scan.current || !! scan.pending;
		const names = ( list ) => list.map( ( r ) => r.label ).join( ', ' );
		const selected = rows.filter( ( r ) => picked[ r.id ] && r.available ).map( ( r ) => r.id );
		// The areas of Pro that cannot be scanned here: named in one line under the list. Those that ran before
		// the license ended (needs_pro) are said to need Pro; their results are no longer read.
		const locked = rows.filter( ( r ) => ! r.available && ! r.needs_pro );
		const lapsed = rows.filter( ( r ) => ! r.available && r.needs_pro );
		const latest = scan.latest && scan.latest.status === 'done' ? scan.latest : null;
		const took = latest && latest.progress && latest.progress.durations ? Object.values( latest.progress.durations ).reduce( ( a, b ) => a + b, 0 ) : 0;
		const choosable = rows.filter( ( r ) => r.available ).map( ( r ) => r.id );
		const all = choosable.length > 0 && selected.length === choosable.length;
		// The rows under the health score each one counts toward, in the order the server lists them (the run
		// order keeps the areas of one score together), so this list and the five scores above read as one. A score with one area of its own name (Code, Conflicts)
		// needs no title: the row says it.
		const groups = [];
		rows.filter( ( r ) => r.available ).forEach( ( row ) => {
			const area = row.area || '';
			const last = groups[ groups.length - 1 ];
			if ( last && last.area === area ) last.rows.push( row );
			else groups.push( { area, label: S.AREA_NAMES[ area ] || '', rows: [ row ] } );
		} );
		const start = async ( modules ) => {
			await scan.start( modules );
			if ( scan.current ) setPicked( {} );
		};
		return html`<div className="strata-section strata-areas-section">
			<h2 className="strata-section-title">
				${ __( 'Audit areas', 'strata-site-audit' ) }
				<small>${ __( 'Scan one area to re-check it. A full scan runs all of them.', 'strata-site-audit' ) }</small>
				<span className="strata-title-action">
					<${ Button } size="small" variant="primary" disabled=${ busy || ! selected.length } onClick=${ () => start( selected ) }>
						${ selected.length
							? sprintf( /* translators: %d: number of selected areas. */ __( 'Scan selected (%d)', 'strata-site-audit' ), selected.length )
							: __( 'Scan selected', 'strata-site-audit' ) }
					<//>
				</span>
			</h2>
			<div className="strata-panel strata-areas">
				<div className="strata-areas-head">
					<div className="strata-area-check">
						<input type="checkbox" id="strata-areas-all" checked=${ all } ref=${ ( el ) => { if ( el ) el.indeterminate = ! all && selected.length > 0; } } disabled=${ busy } onChange=${ ( e ) => setPicked( e.target.checked ? Object.fromEntries( choosable.map( ( id ) => [ id, true ] ) ) : {} ) } />
					</div>
					<label htmlFor="strata-areas-all">${ __( 'Select all', 'strata-site-audit' ) }</label>
				</div>
				${ groups.map( ( g ) => html`<div key=${ g.area } className="strata-area-group" role="group" aria-label=${ g.label }>
					${ g.label && ! ( g.rows.length === 1 && g.rows[ 0 ].label === g.label ) ? html`<h3 className="strata-area-group-title">${ g.label }</h3>` : null }
					${ g.rows.map( ( row ) => html`<${ AreaRow }
						key=${ row.id }
						row=${ row }
						busy=${ busy }
						checked=${ !! picked[ row.id ] }
						onCheck=${ ( on ) => setPicked( { ...picked, [ row.id ]: on } ) }
						onScan=${ () => start( [ row.id ] ) }
					/>` ) }
				</div>` ) }
				${ locked.length || lapsed.length
					? html`<div className="strata-areas-foot"><${ ProNote }>
							${ locked.length ? sprintf( /* translators: %s: names of audit areas. */ _n( '%s is part of Strata Pro.', '%s are part of Strata Pro.', locked.length, 'strata-site-audit' ), names( locked ) ) : null }
							${ locked.length && lapsed.length ? ' ' : null }
							${ lapsed.length ? sprintf( /* translators: %s: names of audit areas that ran while the site had Pro. */ _n( '%s needs Strata Pro to be scanned again.', '%s need Strata Pro to be scanned again.', lapsed.length, 'strata-site-audit' ), names( lapsed ) ) : null }
						<//></div>`
					: null }
				${ took > 600
					? html`<div className="strata-areas-foot">${ sprintf( /* translators: %s: a duration, such as "42 minutes". */ __( 'The last scan took %s. On managed hosting you can set Pause between requests to 0 and raise Time per background step in Settings.', 'strata-site-audit' ), duration( took ) ) }</div>`
					: null }
			</div>
			${ children || null }
		</div>`;
	}

	// The five health scores, by the key the server gives an audit area (`area`).
	S.AREA_NAMES = {
		content: __( 'Content', 'strata-site-audit' ),
		code: __( 'Code', 'strata-site-audit' ),
		css: __( 'CSS', 'strata-site-audit' ),
		links: __( 'Links', 'strata-site-audit' ),
		conflicts: __( 'Conflicts', 'strata-site-audit' ),
	};

	// Short names per module, for "Also runs" lines; the catalog on the server is the source for rows.
	S.MODULE_NAMES = {
		'code-inventory': __( 'Code', 'strata-site-audit' ),
		'builder-inventory': __( 'Builder', 'strata-site-audit' ),
		shortcodes: __( 'Shortcodes', 'strata-site-audit' ),
		'addon-usage': __( 'Plugin usage', 'strata-site-audit' ),
		media: __( 'Media', 'strata-site-audit' ),
		links: __( 'Links', 'strata-site-audit' ),
		'external-links': __( 'External links', 'strata-site-audit' ),
		pages: __( 'Page checks', 'strata-site-audit' ),
		'css-analysis': __( 'CSS', 'strata-site-audit' ),
		'dead-selectors': __( 'Unused selectors', 'strata-site-audit' ),
		conflicts: __( 'Conflicts', 'strata-site-audit' ),
	};

	S.stale = stale;
	Object.assign( S.components, { AuditAreas, StaleNote } );
} )();
