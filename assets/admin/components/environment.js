/**
 * "On this server": what about the server changes what Strata can do (a missing PHP extension, a site that
 * cannot request its own pages, a scheduler that is off, little memory), each with what Strata does without it
 * and what to do. Shown only when there is something to say; a server with nothing to say gets no panel.
 */
( function () {
	'use strict';

	const S = window.Strata;
	const { html, api, __ } = S;

	// What each level means, in words: the label is text, never a colour alone.
	const LEVELS = {
		stops: __( 'Stops an area', 'strata-site-audit' ),
		limits: __( 'Limits a result', 'strata-site-audit' ),
	};

	function Environment() {
		const q = S.useApi( () => api.get( '/environment' ), [] );
		const checks = ( q.data && q.data.checks ) || [];
		// Nothing while it loads, nothing when the request fails: the panel adds to the screen, the screen does
		// not wait for it.
		if ( ! checks.length ) return null;
		return html`<div className="strata-section strata-env">
			<h2 className="strata-section-title">
				${ __( 'On this server', 'strata-site-audit' ) }
				<small>${ __( 'What changes how Strata works here.', 'strata-site-audit' ) }</small>
			</h2>
			<ul className="strata-panel strata-env-list">
				${ checks.map( ( c ) => html`<li key=${ c.id } className=${ 'strata-env-row is-' + c.level }>
					<span className="strata-env-level">${ LEVELS[ c.level ] || c.level }</span>
					<div className="strata-env-main">
						<p className="strata-env-title">${ c.title }</p>
						<p className="strata-env-effect">${ c.effect }</p>
						<p className="strata-env-action">${ c.action }</p>
					</div>
				</li>` ) }
			</ul>
		</div>`;
	}

	Object.assign( S.components, { Environment } );
} )();
