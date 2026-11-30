/**
 * CSS (a sub-tab of Code): every stylesheet source and how its rules interact.
 */
( function () {
	'use strict';

	const S = window.Strata;
	const { html, api, __, _n, sprintf } = S;

	function Sources() {
		const { Skeleton, EmptyState, ErrorBox } = S.components;
		// Every page of CSS sources: the list is a summary table, so all of them are shown.
		const q = S.useApi( async () => {
			const all = [];
			for ( let page = 1, pages = 1; page <= pages; page++ ) {
				const res = await api.getPaged( '/code-units', { type: 'css', scope: 'all', shape: 'light', per_page: 500, page } );
				all.push( ...res.items );
				pages = res.pages;
			}
			return all;
		}, [] );
		const rows = ( q.data || [] ).filter( ( u ) => u.meta.css );
		if ( q.loading && ! q.data ) return html`<div className="strata-panel"><${ Skeleton } rows=${ 4 } /></div>`;
		if ( q.error ) return html`<div className="strata-panel strata-panel-error"><${ ErrorBox } error=${ q.error } onRetry=${ q.reload } /></div>`;
		if ( ! rows.length ) return html`<div className="strata-panel"><${ EmptyState } title=${ __( 'No custom CSS found', 'strata-site-audit' ) } /></div>`;
		return html`<div className="strata-panel strata-table-wrap"><table className="strata-table">
			<thead><tr>
				<th>${ __( 'Source', 'strata-site-audit' ) }</th>
				<th className="is-num">${ __( 'Rules', 'strata-site-audit' ) }</th>
				<th className="is-num">${ __( 'Declarations', 'strata-site-audit' ) }</th>
				<th className="is-num">!important</th>
				<th className="is-num">${ __( 'Errors', 'strata-site-audit' ) }</th>
			</tr></thead>
			<tbody>
				${ rows.map( ( u ) => {
					const c = u.meta.css;
					const name = html`<td><span className="strata-cell-name">${ u.label }</span><span className="strata-cell-sub">${ S.sourceLabel( u.source ) }</span></td>`;
					// Code this user may not read: the row stays, and one line stands where the four figures would be.
					if ( c.restricted ) {
						return html`<tr key=${ u.id }>${ name }<td colSpan="4" className="is-muted">${ S.code.refusalNote( u.restriction ) || S.code.restrictedNote() }</td></tr>`;
					}
					const pct = Math.round( ( c.important_ratio || 0 ) * 100 );
					return html`<tr key=${ u.id }>
						${ name }
						<td className="is-num">${ S.format.number( c.rules ) }</td>
						<td className="is-num">${ S.format.number( c.declarations ) }</td>
						<td className="is-num">${ pct > 20 && c.declarations >= 10 ? html`<span className="strata-status-warn">${ pct }%<span className="strata-status-word">${ __( 'high', 'strata-site-audit' ) }</span></span>` : pct + '%' }</td>
						<td className="is-num">${ c.errors && c.errors.length ? html`<span className="strata-status-bad">${ sprintf( /* translators: %d: number of CSS parse errors. */ _n( '%d error', '%d errors', c.errors.length, 'strata-site-audit' ), c.errors.length ) }</span>` : '0' }</td>
					</tr>`;
				} ) }
			</tbody>
		</table></div>`;
	}

	// Every css-analysis rule (and its scan errors) except dead-selector, which has its own section.
	const ISSUE_RULES = 'invalid-css,important-heavy,duplicate-rule,overridden-declaration,scan-error';

	function Unused() {
		const { FindingsTable } = S.components;
		const latest = S.useScan().latest;
		const sources = ( latest && latest.progress && latest.progress.sources ) || {};
		if ( ! S.boot.isPro ) {
			return html`<div className="strata-panel strata-pad"><${ S.components.ProNote }>${ __( 'Strata Pro lists selectors that match nothing on a sample of your pages.', 'strata-site-audit' ) }<//></div>`;
		}
		return html`<${ FindingsTable }
			name="css-unused"
			query=${ { scanner: 'css-analysis', rule: 'dead-selector' } }
			filters=${ false }
			emptyTitle=${ sources.samples === 'none' ? __( 'Unused selectors not checked', 'strata-site-audit' ) : __( 'No unused selectors found', 'strata-site-audit' ) }
			emptyText=${ sources.samples === 'none'
				? __( 'No pages were sampled in this scan, so unused selectors could not be checked.', 'strata-site-audit' )
				: __( 'Every selector matched something on the pages sampled during the last scan.', 'strata-site-audit' ) }
		/>`;
	}

	function CssScreen() {
		const { FindingsTable, NoScanYet, StaleNote } = S.components;
		const has = S.useHasScan();
		if ( has.loaded && ! has.has ) return html`<${ NoScanYet } />`;
		return html`<section>
			<div className="strata-screen-head">
				<div>
					<h1 className="strata-title">CSS</h1>
					<p className="strata-lede">${ __( 'Custom CSS from the theme, the Customizer, snippet plugins and Elementor, compared rule by rule. Rules that fight across sources are listed under Conflicts.', 'strata-site-audit' ) }</p>
				</div>
			</div>
			<${ StaleNote } scanner="css-analysis" />
			<div className="strata-section">
				<h2 className="strata-section-title">${ __( 'CSS issues', 'strata-site-audit' ) }</h2>
				<${ FindingsTable } name="css-issues" query=${ { scanner: 'css-analysis', rule: ISSUE_RULES } } />
			</div>
			<div className="strata-section">
				<h2 className="strata-section-title">${ __( 'Likely unused', 'strata-site-audit' ) } <small>${ __( 'Selectors that matched no element on any sampled page. Check before removing them.', 'strata-site-audit' ) }</small></h2>
				<${ Unused } />
			</div>
			<div className="strata-section">
				<h2 className="strata-section-title">${ __( 'Stylesheets', 'strata-site-audit' ) }</h2>
				<${ Sources } />
			</div>
		</section>`;
	}

	S.components.CssScreen = CssScreen;
} )();
