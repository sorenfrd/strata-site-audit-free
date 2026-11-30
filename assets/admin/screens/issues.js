/**
 * Issues: every finding in one list, most important first (the Prioritizer order), filtered by area,
 * severity, status, confidence, type and search. The filters live in the address (#issues?area=links&severity=critical),
 * updated in place, so a filtered list can be shared and the Overview area rows can link to one.
 */
( function () {
	'use strict';

	const S = window.Strata;
	const { html, api, __, sprintf } = S;
	const { _x } = window.wp.i18n;
	const { useState, useEffect, useRef } = S.el;

	// The health score areas, in the Overview order. Ids match the server's area filter.
	const AREAS = [
		{ key: 'content', label: __( 'Content', 'strata-site-audit' ) },
		{ key: 'code', label: __( 'Code', 'strata-site-audit' ) },
		{ key: 'css', label: __( 'CSS', 'strata-site-audit' ) },
		{ key: 'links', label: __( 'Links', 'strata-site-audit' ) },
		{ key: 'conflicts', label: __( 'Conflicts', 'strata-site-audit' ) },
	];
	const SEVERITIES = [ 'critical', 'warning', 'notice', 'info' ];
	const STATUSES = [ 'open', 'fixed', 'ignored', 'accepted', 'wrong', 'all' ];
	// How sure Strata is of a finding; the server filters on it (FindingRepository, Analysis\Confidence).
	const CONFIDENCES = [
		{ value: 'confirmed', label: __( 'Confirmed on the live site', 'strata-site-audit' ) },
		{ value: 'stored', label: __( 'Found in stored data', 'strata-site-audit' ) },
		{ value: 'unverified', label: __( 'Not checked', 'strata-site-audit' ) },
	];
	const DEFAULTS = { area: '', severity: 'all', status: 'open', confidence: '', type: '', search: '' };

	// Address params to filters; anything unknown falls back to the default. A type is a rule id
	// ("leftover-shortcode"); the server answers an unknown one with an empty list.
	function fromParams( p ) {
		return {
			area: AREAS.some( ( a ) => a.key === p.area ) ? p.area : '',
			severity: SEVERITIES.indexOf( p.severity ) >= 0 ? p.severity : 'all',
			status: STATUSES.indexOf( p.status ) >= 0 ? p.status : 'open',
			confidence: CONFIDENCES.some( ( c ) => c.value === p.confidence ) ? p.confidence : '',
			type: typeof p.type === 'string' && /^[a-z0-9-]+$/.test( p.type ) ? p.type : '',
			search: typeof p.q === 'string' ? p.q : '',
		};
	}

	// Filters to an address, leaving out defaults so the plain list stays "#issues".
	function toHash( f ) {
		const qs = new URLSearchParams();
		if ( f.area ) qs.set( 'area', f.area );
		if ( f.severity !== 'all' ) qs.set( 'severity', f.severity );
		if ( f.status !== 'open' ) qs.set( 'status', f.status );
		if ( f.confidence ) qs.set( 'confidence', f.confidence );
		if ( f.type ) qs.set( 'type', f.type );
		if ( f.search ) qs.set( 'q', f.search );
		const s = qs.toString();
		return '#issues' + ( s ? '?' + s : '' );
	}

	function openCount( counts ) {
		const c = counts || {};
		return ( c.critical || 0 ) + ( c.warning || 0 ) + ( c.notice || 0 );
	}

	function AreaChips( { value, onChange, areas } ) {
		// The count is part of the button's name ("Links, 6 open"); the visible number is hidden from it.
		const chip = ( key, label, n ) => html`<button
			key=${ key || 'all' }
			type="button"
			aria-pressed=${ value === key }
			aria-label=${ n === undefined ? undefined : sprintf( /* translators: 1: area name, 2: number of open issues. */ __( '%1$s, %2$s open', 'strata-site-audit' ), label, S.format.number( n ) ) }
			onClick=${ () => onChange( key ) }
		>
			${ label }${ n === undefined ? null : html`<b aria-hidden="true">${ S.format.number( n ) }</b>` }
		</button>`;
		const total = areas ? AREAS.reduce( ( sum, a ) => sum + openCount( areas[ a.key ] && areas[ a.key ].counts ), 0 ) : undefined;
		return html`<div className="strata-chips" role="group" aria-label=${ __( 'Area', 'strata-site-audit' ) }>
			${ chip( '', __( 'All areas', 'strata-site-audit' ), total ) }
			${ AREAS.map( ( a ) => chip( a.key, a.label, areas ? openCount( areas[ a.key ] && areas[ a.key ].counts ) : undefined ) ) }
		</div>`;
	}

	function ConfidenceFilter( { value, onChange } ) {
		// The label holds the select so the two wrap as one on a narrow filter bar.
		return html`<label htmlFor="strata-confidence">
			<span className="strata-filter-label" id="strata-confidence-label">${ __( 'Confidence', 'strata-site-audit' ) }</span>
			<select id="strata-confidence" className="strata-input" aria-labelledby="strata-confidence-label" value=${ value } onChange=${ ( e ) => onChange( e.target.value ) }>
				<option value="">${ __( 'All', 'strata-site-audit' ) }</option>
				${ CONFIDENCES.map( ( c ) => html`<option key=${ c.value } value=${ c.value }>${ c.label }</option>` ) }
			</select>
		</label>`;
	}

	// A number that goes up on every fix, ignore or undo made anywhere on the page, so counts can follow them.
	function useChanges() {
		const [ changes, setChanges ] = useState( 0 );
		useEffect( () => {
			const bump = () => setChanges( ( n ) => n + 1 );
			window.addEventListener( 'strata:changed', bump );
			return () => window.removeEventListener( 'strata:changed', bump );
		}, [] );
		return changes;
	}

	// A rule id in words, as the server's own fallback names it ("leftover-shortcode" reads "Leftover shortcode"): only
	// while no answer has named the type in the address, as when the Type list could not load.
	function ruleWords( rule ) {
		const words = rule.replace( /-/g, ' ' );
		return words.charAt( 0 ).toUpperCase() + words.slice( 1 );
	}

	// Each kind of finding the list's other filters hold, with its count (GET /findings/types, most first).
	// `params` are the filters the list sends apart from the type itself, so each count is what picking it lists.
	// The type in the address goes with them as `include` (only when there is one: the server refuses an empty one),
	// so the answer always holds it, with the server's name for it, at 0 when the other filters match none of it.
	// When the list cannot load, the select keeps working with "All types" and the chosen type, and a quiet line
	// under the filter bar says so, with Retry.
	function TypeFilter( { value, params, onChange } ) {
		const { Button } = S.components;
		const changes = useChanges();
		const query = value ? { ...params, include: value } : params;
		const types = S.useApi( () => api.get( '/findings/types', query ), [ JSON.stringify( query ), changes ] );
		// Names seen in earlier answers, so a chosen type keeps its name while the next answer loads.
		const seen = useRef( {} ).current;
		const rows = ( Array.isArray( types.data ) ? types.data : [] ).slice();
		rows.forEach( ( r ) => ( seen[ r.rule ] = r.label ) );
		// The chosen type stays listed, so the select never shows a blank.
		if ( value && ! rows.some( ( r ) => r.rule === value ) ) rows.push( { rule: value, label: seen[ value ] || ruleWords( value ), count: types.data ? 0 : null } );
		const option = ( r ) =>
			r.count === null
				? r.label
				: sprintf( /* translators: 1: kind of finding, such as "Leftover shortcodes", 2: how many the filters hold. */ __( '%1$s (%2$s)', 'strata-site-audit' ), r.label, S.format.number( r.count ) );
		return html`<${ S.el.Fragment }>
			<label htmlFor="strata-type">
				<span className="strata-filter-label" id="strata-type-label">${ _x( 'Type', 'kind of finding', 'strata-site-audit' ) }</span>
				<select id="strata-type" className="strata-input strata-type-select" aria-labelledby="strata-type-label" value=${ value } onChange=${ ( e ) => onChange( e.target.value ) }>
					<option value="">${ __( 'All types', 'strata-site-audit' ) }</option>
					${ rows.map( ( r ) => html`<option key=${ r.rule } value=${ r.rule }>${ option( r ) }</option>` ) }
				</select>
			</label>
			${ types.error && ! types.loading
				? html`<p className="strata-types-error" role="status">${ __( 'Types could not load.', 'strata-site-audit' ) } <${ Button } variant="link" size="small" onClick=${ types.reload }>${ __( 'Retry', 'strata-site-audit' ) }<//></p>`
				: null }
		<//>`;
	}

	function IssuesScreen( { params = {} } ) {
		const { FindingsTable, NoScanYet, Button, StaleNote } = S.components;
		const has = S.useHasScan();
		const scan = S.useScan();
		// Chip counts follow a finished scan and every fix, ignore or undo made anywhere on the page.
		const changes = useChanges();
		const health = S.useApi( () => api.get( '/health' ), [ scan.version, changes ] );
		const [ f, setF ] = useState( () => fromParams( params ) );
		// Any new address for this screen (the Issues tab, a link from Overview) replaces the filters.
		useEffect( () => {
			const onHash = () => {
				const loc = S.parseHash();
				if ( loc.route === 'issues' ) setF( fromParams( loc.params ) );
			};
			window.addEventListener( 'hashchange', onHash );
			return () => window.removeEventListener( 'hashchange', onHash );
		}, [] );
		const update = ( patch ) => setF( ( cur ) => ( { ...cur, ...patch } ) );
		// The address follows the filters in place: no new history entry per click.
		useEffect( () => {
			const hash = toHash( f );
			if ( window.location.hash !== hash ) window.history.replaceState( null, '', hash );
		}, [ f ] );
		const filtered = f.area || f.severity !== 'all' || f.status !== 'open' || f.confidence || f.type || f.search;
		const query = {};
		if ( f.area ) query.area = f.area;
		if ( f.confidence ) query.confidence = f.confidence;
		// The Type filter counts under what the list sends apart from the type: FindingsTable's severity
		// for "All" is the needs-attention set, not every severity.
		const typeParams = { ...query, severity: f.severity === 'all' ? S.NEEDS_ATTENTION : f.severity, status: f.status, search: f.search };
		if ( f.type ) query.rule = f.type;
		const areaLabel = f.area ? AREAS.find( ( a ) => a.key === f.area ).label : '';
		return html`<section>
			<div className="strata-screen-head">
				<div>
					<h1 className="strata-title">${ __( 'Issues', 'strata-site-audit' ) }</h1>
					<p className="strata-lede">${ __( 'Everything the last scans found, most important first, with what to do about each one.', 'strata-site-audit' ) }</p>
				</div>
			</div>
			${ has.loaded && ! has.has
				? html`<${ NoScanYet } />`
				: html`<${ AreaChips } value=${ f.area } onChange=${ ( area ) => update( { area } ) } areas=${ health.data && health.data.areas } />
					<${ StaleNote } area=${ f.area } />
					<${ FindingsTable }
						query=${ query }
						value=${ f }
						onFilter=${ update }
						extra=${ html`<${ ConfidenceFilter } value=${ f.confidence } onChange=${ ( confidence ) => update( { confidence } ) } />
							<${ TypeFilter } value=${ f.type } params=${ typeParams } onChange=${ ( type ) => update( { type } ) } />` }
						emptyTitle=${ filtered ? __( 'No issues match these filters', 'strata-site-audit' ) : __( 'Nothing needs attention', 'strata-site-audit' ) }
						emptyText=${ filtered
							? ( areaLabel
								? sprintf( /* translators: %s: audit area name, such as "CSS". */ __( 'Nothing in %s matches these filters.', 'strata-site-audit' ), areaLabel )
								: __( 'Nothing matches these filters.', 'strata-site-audit' ) )
							: __( 'No open critical, warning or notice issues. Scan again after you change the site.', 'strata-site-audit' ) }
						emptyAction=${ filtered ? html`<${ Button } onClick=${ () => update( DEFAULTS ) }>${ __( 'Clear filters', 'strata-site-audit' ) }<//>` : null }
					/>` }
		</section>`;
	}

	S.register( 'issues', __( 'Issues', 'strata-site-audit' ), IssuesScreen );
} )();
