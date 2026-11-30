/**
 * Mounts the Strata admin app with hash routing.
 */
( function () {
	'use strict';

	const S = window.Strata;
	const { html, el, screens, api } = S;
	const { useState, useEffect, useRef } = el;
	const ORDER = [ 'overview', 'issues', 'assets', 'links', 'code', 'database', 'activity', 'settings' ];
	// Health areas counted on each tab (and on the Code sub-tabs).
	const AREAS_FOR = {
		issues: [ 'content', 'code', 'css', 'links', 'conflicts' ],
		assets: [ 'content' ],
		links: [ 'links' ],
		code: [ 'code', 'css', 'conflicts' ],
		'code/': [ 'code' ],
		'code/css': [ 'css' ],
		'code/conflicts': [ 'conflicts' ],
	};

	screens.sort( ( a, b ) => ORDER.indexOf( a.route ) - ORDER.indexOf( b.route ) );

	function parseHash() {
		const loc = S.parseHash();
		return screens.some( ( s ) => s.route === loc.route ) ? loc : { route: 'overview', sub: '', params: loc.params };
	}

	function useNavCounts( version ) {
		const [ counts, setCounts ] = useState( {} );
		useEffect( () => {
			// Only the newest request may set the counts: cleanup runs before the next request starts.
			let live = true;
			api.get( '/health' )
				.then( ( h ) => {
					if ( ! live ) return;
					// The lists say which areas show older results (StaleNote) from this same answer.
					S.stale.set( h.stale );
					const out = {};
					Object.keys( AREAS_FOR ).forEach( ( route ) => {
						// Open findings that need attention (critical, warning, notice), the set every count uses.
						const sum = { critical: 0, warning: 0, notice: 0 };
						AREAS_FOR[ route ].forEach( ( area ) => {
							const c = ( h.areas && h.areas[ area ] && h.areas[ area ].counts ) || {};
							Object.keys( sum ).forEach( ( k ) => ( sum[ k ] += c[ k ] || 0 ) );
						} );
						out[ route ] = sum;
					} );
					setCounts( out );
				} )
				// A request that fails changes nothing: the nav keeps the counts of the last answer, and before any
				// answer it shows none (a zero would be a claim). The next scan or change asks again.
				.catch( () => {} );
			return () => {
				live = false;
			};
		}, [ version ] );
		return counts;
	}

	function App() {
		const [ loc, setLoc ] = useState( parseHash );
		const scan = S.useScan();
		const [ nudge, setNudge ] = useState( 0 );
		const counts = useNavCounts( scan.version + ':' + nudge );
		useEffect( () => {
			const onHash = () => setLoc( parseHash() );
			const onChange = () => setNudge( ( n ) => n + 1 );
			window.addEventListener( 'hashchange', onHash );
			window.addEventListener( 'strata:changed', onChange );
			document.getElementById( 'strata-app' ).setAttribute( 'data-ready', '1' );
			return () => {
				window.removeEventListener( 'hashchange', onHash );
				window.removeEventListener( 'strata:changed', onChange );
			};
		}, [] );
		useEffect( () => {
			const main = document.querySelector( '.strata-main' );
			if ( main ) main.focus( { preventScroll: true } );
		}, [ loc.route, loc.sub ] );

		const screen = screens.find( ( s ) => s.route === loc.route ) || screens[ 0 ];
		const Screen = screen.component;
		const { Header, Toasts, Count } = S.components;
		const nav = useRef( null );
		S.components.useScrollHint( nav, screen.route );

		return html`
			<div className="strata-shell">
				<${ Header } />
				<nav className="strata-nav" ref=${ nav } aria-label="Strata">
					${ screens.map(
						( s ) => html`<a key=${ s.route } href=${ '#' + s.route } aria-current=${ s.route === screen.route ? 'page' : undefined }>
							${ s.title }<${ Count } counts=${ counts[ s.route ] } />
						</a>`
					) }
				</nav>
				<main className="strata-main" tabIndex="-1">
					<${ Screen } key=${ screen.route } params=${ loc.params } route=${ screen.route } sub=${ loc.sub } counts=${ counts } />
				</main>
				<${ Toasts } />
			</div>
		`;
	}

	const root = document.getElementById( 'strata-app' );
	if ( root ) {
		root.classList.add( 'strata-app' );
		el.createRoot( root ).render( html`<${ App } />` );
	}
} )();
