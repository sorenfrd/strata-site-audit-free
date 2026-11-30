/**
 * Overview: what is wrong and what to do next. Site health with the five areas, the top five issues,
 * the audit areas with what was read folded under them, and the Pro changes slot.
 */
( function () {
	'use strict';

	const S = window.Strata;
	const { html, api, __, _n, sprintf } = S;
	const { useState } = S.el;

	const AREAS = [
		{ key: 'content', label: __( 'Content', 'strata-site-audit' ) },
		{ key: 'code', label: __( 'Code', 'strata-site-audit' ) },
		{ key: 'css', label: __( 'CSS', 'strata-site-audit' ) },
		{ key: 'links', label: __( 'Links', 'strata-site-audit' ) },
		{ key: 'conflicts', label: __( 'Conflicts', 'strata-site-audit' ) },
	];

	const SOURCES = {
		theme: __( 'Theme files', 'strata-site-audit' ),
		customizer: __( 'Customizer CSS', 'strata-site-audit' ),
		wpcode: 'WPCode',
		'code-snippets': 'Code Snippets',
		'simple-css-js': 'Simple Custom CSS and JS',
		'elementor-custom-code': __( 'Elementor Custom Code', 'strata-site-audit' ),
		'elementor-css': __( 'Elementor custom CSS', 'strata-site-audit' ),
		'elementor-html': __( 'Elementor HTML widgets', 'strata-site-audit' ),
		'astra-hooks': __( 'Astra Custom Layouts', 'strata-site-audit' ),
		elementor: 'Elementor',
		gutenberg: __( 'Block editor', 'strata-site-audit' ),
		media: __( 'Media library', 'strata-site-audit' ),
		loopback: __( 'Link crawler', 'strata-site-audit' ),
		'external-links': __( 'External links', 'strata-site-audit' ),
		'addon-usage': __( 'Plugin usage', 'strata-site-audit' ),
		samples: __( 'Page samples', 'strata-site-audit' ),
	};

	// A source status is 'ok', 'ok (<note>)', 'unreadable: <error>', 'skipped (<reason>)' or 'none'. Only 'ok' was read.
	function sourceState( value ) {
		const v = String( value );
		if ( v === 'ok' ) return { cls: 'is-ok', text: __( 'Read', 'strata-site-audit' ), reason: '' };
		const note = /^ok \((.*)\)$/.exec( v );
		if ( note ) return { cls: 'is-ok', text: __( 'Read', 'strata-site-audit' ), reason: note[ 1 ] };
		if ( v.indexOf( 'unreadable' ) === 0 ) return { cls: 'is-bad', text: __( 'Could not read', 'strata-site-audit' ), reason: '', title: v };
		const m = /^skipped \((.*)\)$/.exec( v );
		return {
			cls: 'is-skipped',
			text: __( 'Skipped', 'strata-site-audit' ),
			reason: m ? m[ 1 ] : ( v === 'none' ? __( 'Nothing to read', 'strata-site-audit' ) : v ),
		};
	}

	// An area with no score (never scanned, or a source it needs could not be read) gets no grade either.
	// An open critical issue is never "Fair" or "Healthy": the word follows the worst thing on the list, the
	// number stays the weighted score.
	function grade( score, state, critical ) {
		if ( score === null || score === undefined ) {
			return { cls: 'is-none', text: state === 'failed' ? __( 'Scan failed', 'strata-site-audit' ) : __( 'Not scanned yet', 'strata-site-audit' ) };
		}
		if ( critical > 0 ) return { cls: 'is-poor', text: __( 'Needs attention', 'strata-site-audit' ) };
		if ( score >= 90 ) return { cls: 'is-good', text: __( 'Healthy', 'strata-site-audit' ) };
		if ( score >= 70 ) return { cls: 'is-fair', text: __( 'Fair', 'strata-site-audit' ) };
		return { cls: 'is-poor', text: __( 'Needs attention', 'strata-site-audit' ) };
	}

	const SEVERITIES = [ 'critical', 'warning', 'notice' ];

	function countsText( c ) {
		const parts = SEVERITIES.filter( ( k ) => c[ k ] ).map( ( k ) => S.severityCount( k, c[ k ] ) );
		return parts.length ? parts.join( ', ' ) : __( 'No open issues', 'strata-site-audit' );
	}

	// Open issues that need attention (info excluded, as in the tab counts), and how many are critical.
	function totals( areas ) {
		let total = 0;
		let critical = 0;
		AREAS.forEach( ( a ) => {
			const c = ( areas[ a.key ] && areas[ a.key ].counts ) || {};
			SEVERITIES.forEach( ( k ) => ( total += c[ k ] || 0 ) );
			critical += c.critical || 0;
		} );
		return { total, critical };
	}

	function sentence( { total, critical } ) {
		const n = S.format.number;
		if ( ! total ) return __( 'Nothing needs attention.', 'strata-site-audit' );
		if ( critical === total ) {
			return sprintf( /* translators: %s: number of critical issues. */ _n( '%s critical issue needs attention.', '%s critical issues need attention.', total, 'strata-site-audit' ), n( total ) );
		}
		if ( critical ) {
			return sprintf(
				/* translators: 1: number of open issues, 2: how many of them are critical. */
				_n( '%1$s issue needs attention, %2$s of them critical.', '%1$s issues need attention, %2$s of them critical.', total, 'strata-site-audit' ),
				n( total ),
				n( critical )
			);
		}
		return sprintf( /* translators: %s: number of open issues. */ _n( '%s issue needs attention.', '%s issues need attention.', total, 'strata-site-audit' ), n( total ) );
	}

	// How the health number stands against the scan before, in words: up, down or the same, and when that scan
	// finished. Words carry it; the line has one quiet color whichever way the number went.
	function change( by, when ) {
		const ago = S.format.relative( when );
		if ( by > 0 ) return sprintf( /* translators: 1: number of points, 2: relative time, such as "2 days ago". */ __( 'Up %1$s since the scan before, %2$s.', 'strata-site-audit' ), S.format.number( by ), ago );
		if ( by < 0 ) return sprintf( /* translators: 1: number of points, 2: relative time, such as "2 days ago". */ __( 'Down %1$s since the scan before, %2$s.', 'strata-site-audit' ), S.format.number( -by ), ago );
		return sprintf( /* translators: %s: relative time, such as "2 days ago". */ __( 'The same as the scan before, %s.', 'strata-site-audit' ), ago );
	}

	// The one health number with a plain sentence, beside the five areas, each a way into its issues.
	// An area whose last scan could not finish keeps its score and says the results are older, with when the
	// first such scan ended (stale_since).
	function Health( { h } ) {
		// What the number stands on: how many areas have a score, and whether the scan failed when none has.
		const basis = h.overall_basis || { scored: 0, total: AREAS.length, state: 'not_scanned' };
		const overall = grade( h.overall, basis.state, Object.keys( h.areas || {} ).reduce( ( n, k ) => n + ( ( ( h.areas[ k ] || {} ).counts || {} ).critical || 0 ), 0 ) );
		const scored = h.overall !== null && h.overall !== undefined;
		const partial = scored && basis.scored < basis.total;
		let empty = __( 'Not scanned yet.', 'strata-site-audit' );
		if ( basis.state === 'failed' ) empty = __( 'The scan could not read what these areas need. Scan again.', 'strata-site-audit' );
		return html`<div className="strata-section strata-panel strata-health">
			<div className="strata-health-overall">
				<h2 className="strata-health-label">${ __( 'Site health', 'strata-site-audit' ) }</h2>
				<div className="strata-health-value"><b>${ scored ? h.overall : '' }</b><span className=${ 'strata-score-grade ' + overall.cls }>${ overall.text }</span></div>
				${ scored ? html`<span className=${ 'strata-score-bar is-overall ' + overall.cls } aria-hidden="true"><i style=${ { width: Math.max( 0, Math.min( 100, h.overall ) ) + '%' } }></i></span>` : null }
				${ partial
					? html`<p className="strata-health-sentence">${ sprintf( /* translators: 1: number of areas with a score, 2: number of areas. */ _n( 'Based on %1$s of %2$s area', 'Based on %1$s of %2$s areas', basis.total, 'strata-site-audit' ), S.format.number( basis.scored ), S.format.number( basis.total ) ) }</p>`
					: null }
				<p className="strata-health-sentence">${ scored ? sentence( totals( h.areas ) ) : empty }</p>
				${ scored && h.previous && h.previous.overall !== null && h.previous.overall !== undefined ? html`<p className="strata-health-change">${ change( h.overall - h.previous.overall, h.previous.finished_at ) }</p>` : null }
			</div>
			<div className="strata-scores">
				${ AREAS.map( ( a ) => {
					const d = h.areas[ a.key ] || { score: null, state: 'not_scanned', counts: {} };
					const g = grade( d.score, d.state, ( d.counts || {} ).critical || 0 );
					const has = d.score !== null && d.score !== undefined;
					return html`<a key=${ a.key } className=${ 'strata-score' + ( d.stale_since ? ' is-stale' : '' ) } href=${ '#issues?area=' + a.key }>
						<span className="strata-score-label">${ a.label }</span>
						<span className="strata-score-value"><b>${ has ? d.score : '' }</b></span>
						<span className=${ 'strata-score-bar ' + g.cls } aria-hidden="true"><i style=${ { width: ( has ? Math.max( 0, Math.min( 100, d.score ) ) : 0 ) + '%' } }></i></span>
						<span className=${ 'strata-score-grade ' + g.cls }>${ g.text }</span>
						<span className="strata-score-counts">${ has || ( d.state === 'failed' && Object.keys( d.counts || {} ).length ) ? countsText( d.counts || {} ) : '' }</span>
						<${ S.components.Icon } name="chevron-right" />
						${ d.stale_since
							? html`<span className="strata-score-stale">${ sprintf( /* translators: %s: relative time, such as "2 days ago". */ __( 'Older results: the last scan of this area could not finish. First failed %s.', 'strata-site-audit' ), S.format.relative( d.stale_since ) ) }</span>`
							: null }
					</a>`;
				} ) }
			</div>
		</div>`;
	}

	// The Prioritizer's top five, in the shared issue row: what to do, and the fix or How to fix.
	function DoThisNext( { items, total, onChanged } ) {
		const { IssueRow, FindingDrawer, EmptyState } = S.components;
		const [ open, setOpen ] = useState( null );
		const top = items.slice( 0, 5 );
		return html`<div className="strata-section strata-next">
			<h2 className="strata-section-title">
				${ __( 'Do this next', 'strata-site-audit' ) }
				${ total
					? html`<a className="strata-title-action" href="#issues">${ sprintf( /* translators: %s: number of open issues. */ _n( 'See all %s issue', 'See all %s issues', total, 'strata-site-audit' ), S.format.number( total ) ) }</a>`
					: null }
			</h2>
			<div className="strata-panel">
				${ top.length
					? html`<ul className="strata-list">${ top.map( ( f ) => html`<${ IssueRow } key=${ f.id } finding=${ f } onOpen=${ ( x, fix ) => setOpen( { finding: x, fix: !! fix } ) } onChanged=${ onChanged } />` ) }</ul>`
					: html`<${ EmptyState } title=${ __( 'Nothing to do right now', 'strata-site-audit' ) }>${ __( 'No open critical, warning or notice issues. Scan again after you change the site.', 'strata-site-audit' ) }<//>` }
			</div>
			${ open ? html`<${ FindingDrawer } finding=${ open.finding } startFix=${ open.fix } onClose=${ () => setOpen( null ) } onChanged=${ onChanged } />` : null }
		</div>`;
	}

	// The list of sources and what each said, with the code and URL counts under it.
	function Sources( { sources, counts } ) {
		const keys = Object.keys( sources || {} );
		const c = counts || {};
		const items = Object.keys( c ).length > 0;
		return html`<div className="strata-sources-body">
			<ul className="strata-kv">
				${ keys.map( ( k ) => {
					const st = sourceState( sources[ k ] );
					return html`<li key=${ k }>
						<span>${ SOURCES[ k ] || k }${ st.reason ? html`<small className="strata-kv-reason">${ st.reason }</small>` : null }</span>
						<span className=${ st.cls } title=${ st.title }>${ st.text }</span>
					</li>`;
				} ) }
			</ul>
			${ items
				? html`<div className="strata-side-note">
						${ S.format.count( c[ 'code-inventory' ] || 0, /* translators: %d: number of code files and snippets. */ _n( '%d code file or snippet', '%d code files and snippets', c[ 'code-inventory' ] || 0, 'strata-site-audit' ) ) },
						${ ' ' }${ S.format.count( c.links || 0, /* translators: %d: number of URLs checked. */ _n( '%d URL checked', '%d URLs checked', c.links || 0, 'strata-site-audit' ) ) }.
					</div>`
				: null }
		</div>`;
	}

	// What the last scans read, folded under Audit areas: a count in the summary, the list inside.
	function SourcesDisclosure( { sources, counts } ) {
		const keys = Object.keys( sources || {} );
		const read = keys.filter( ( k ) => /^ok( \(.*\))?$/.test( String( sources[ k ] ) ) ).length;
		return html`<details className="strata-sources">
			<summary>
				<${ S.components.Icon } name="chevron-right" size="small" />
				${ sprintf( /* translators: 1: sources read, 2: sources there were. */ __( 'Sources read: %1$s of %2$s', 'strata-site-audit' ), S.format.number( read ), S.format.number( keys.length ) ) }
			</summary>
			<${ Sources } sources=${ sources } counts=${ counts } />
		</details>`;
	}

	function OverviewScreen() {
		const { Skeleton, ErrorBox, NoScanYet, AuditAreas, Environment } = S.components;
		const has = S.useHasScan();
		const q = S.useApi( () => api.get( '/health' ), [] );
		if ( ! has.loaded || ( q.loading && ! q.data ) ) {
			return html`<div className="strata-panel"><${ Skeleton } rows=${ 6 } /></div>`;
		}
		if ( q.error ) return html`<${ ErrorBox } error=${ q.error } onRetry=${ q.reload } />`;
		if ( ! q.data || ! q.data.scan_id ) {
			return html`<section>
				<h1 className="screen-reader-text">${ __( 'Overview', 'strata-site-audit' ) }</h1>
				<div className="strata-section"><${ NoScanYet } /></div>
				<${ Environment } />
				<${ AuditAreas } />
			</section>`;
		}
		const h = q.data;
		// A scan that recorded no sources has nothing to disclose.
		const read = Object.keys( h.sources || {} ).length > 0;
		return html`<section>
			<h1 className="screen-reader-text">${ __( 'Overview', 'strata-site-audit' ) }</h1>
			<${ Health } h=${ h } />
			<${ Environment } />
			<${ DoThisNext } items=${ h.fix_first || [] } total=${ totals( h.areas ).total } onChanged=${ q.reload } />
			<${ S.Slot } name="overview.changes" scanId=${ h.scan_id } fallback=${ null } />
			<${ AuditAreas }>${ read ? html`<${ SourcesDisclosure } sources=${ h.sources } counts=${ h.counts } />` : null }<//>
		</section>`;
	}

	S.register( 'overview', __( 'Overview', 'strata-site-audit' ), OverviewScreen );
} )();
