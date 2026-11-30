/**
 * Conflicts (a sub-tab of Code).
 */
( function () {
	'use strict';

	const S = window.Strata;
	const { html, __ } = S;

	function ConflictsScreen() {
		const { FindingsTable, NoScanYet, StaleNote } = S.components;
		const has = S.useHasScan();
		return html`<section>
			<div className="strata-screen-head">
				<div>
					<h1 className="strata-title">${ __( 'Conflicts', 'strata-site-audit' ) }</h1>
					<p className="strata-lede">${ __( 'Code in different places that competes, repeats or cancels itself out: theme files, snippet plugins, page builder code and CSS.', 'strata-site-audit' ) }</p>
				</div>
			</div>
			${ has.loaded && ! has.has
				? html`<${ NoScanYet } />`
				: html`<${ StaleNote } scanner="conflicts" /><${ FindingsTable } query=${ { scanner: 'conflicts' } } emptyTitle=${ __( 'No conflicts found', 'strata-site-audit' ) } />` }
		</section>`;
	}

	S.components.ConflictsScreen = ConflictsScreen;
} )();
