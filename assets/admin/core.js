/**
 * Strata admin core: namespace, templating, REST client, screen registry.
 * No build step: uses WordPress's bundled wp.element (React) with htm tagged templates.
 */
( function () {
	'use strict';

	const el = window.wp.element;
	const boot = window.strataBoot || {};
	const html = window.strataHtm.bind( el.createElement );
	const { __, _n, sprintf } = window.wp.i18n;

	function withNs( path ) {
		return '/' + ( boot.restNamespace || 'strata/v1' ) + path;
	}

	function query( params ) {
		const out = {};
		Object.keys( params || {} ).forEach( ( k ) => {
			const v = params[ k ];
			if ( v !== undefined && v !== null && v !== '' ) out[ k ] = v;
		} );
		return out;
	}

	// What a request says when the session is gone: the nonce was refreshed and the server refused it again.
	const SESSION_ENDED = __( 'Your session ended. Reload the page and log in again.', 'strata-site-audit' );

	// apiFetch answers a refused nonce by refreshing it and sending the same request again, with no limit: once
	// logged out, the refreshed nonce is refused too and it would ask for ever. Each request may be sent twice (the
	// first time and once with a refreshed nonce); a third try is refused here, before it leaves. apiFetch sends its
	// retry with the same options object, which this middleware, the outermost (registered last), sees first.
	const tries = new WeakMap();
	let capped = false;
	function capRetries() {
		const f = window.wp.apiFetch;
		if ( capped || ! f || typeof f.use !== 'function' ) return;
		capped = true;
		f.use( ( options, next ) => {
			const n = ( tries.get( options ) || 0 ) + 1;
			tries.set( options, n );
			if ( n > 2 ) return Promise.reject( { code: 'strata_session_ended', message: SESSION_ENDED } );
			return next( options );
		} );
	}

	// apiFetch refreshes an expired nonce only for parsed requests. Raw (parse: false) requests get the
	// same treatment here: one refresh through apiFetch's own nonce endpoint, then one retry.
	let refreshingNonce = null;
	function refreshNonce() {
		const f = window.wp.apiFetch;
		if ( ! f.nonceEndpoint || ! f.nonceMiddleware ) return Promise.reject( new Error( 'no nonce endpoint' ) );
		if ( ! refreshingNonce ) {
			refreshingNonce = window.fetch( f.nonceEndpoint, { credentials: 'same-origin' } )
				.then( ( r ) => ( r.ok ? r.text() : Promise.reject( new Error( 'nonce ' + r.status ) ) ) )
				.then( ( nonce ) => {
					f.nonceMiddleware.nonce = nonce;
				} )
				.finally( () => {
					refreshingNonce = null;
				} );
		}
		return refreshingNonce;
	}
	function rawFetch( options, retried ) {
		capRetries();
		return window.wp.apiFetch( { ...options, parse: false } ).catch( ( err ) => {
			if ( retried || ! err || err.status !== 403 || typeof err.clone !== 'function' ) throw err;
			return err.clone().json().then(
				( body ) => ( body && body.code === 'rest_cookie_invalid_nonce' ? refreshNonce().then( () => rawFetch( options, true ) ) : Promise.reject( err ) ),
				() => Promise.reject( err )
			);
		} );
	}

	// Without parsing, apiFetch rejects with the raw Response: surface the server's error body instead,
	// or { code: 'strata_http_<status>' } when the body is not a WordPress error.
	function responseError( err ) {
		if ( ! err || typeof err.json !== 'function' ) throw err;
		return err.json().then(
			( body ) => {
				throw body && body.message ? body : { code: 'strata_http_' + err.status };
			},
			() => {
				throw { code: 'strata_http_' + err.status };
			}
		);
	}

	const api = {
		get( path, params ) {
			capRetries();
			return window.wp.apiFetch( { path: window.wp.url.addQueryArgs( withNs( path ), query( params ) ) } );
		},
		getPaged( path, params ) {
			return rawFetch( { path: window.wp.url.addQueryArgs( withNs( path ), query( params ) ) } )
				.then( ( res ) =>
					res.json().then( ( items ) => ( {
						items: items || [],
						total: parseInt( res.headers.get( 'X-WP-Total' ) || '0', 10 ),
						pages: parseInt( res.headers.get( 'X-WP-TotalPages' ) || '1', 10 ),
					} ) )
				)
				.catch( responseError );
		},
		// What a failed request whose session is gone says (see capRetries), for callers that word such a failure.
		SESSION_ENDED,
		download( path, fallbackName ) {
			return rawFetch( { path: withNs( path ) } ).catch( responseError ).then( ( res ) =>
				res.blob().then( ( blob ) => {
					const m = /filename="?([^";]+)"?/.exec( res.headers.get( 'Content-Disposition' ) || '' );
					const url = URL.createObjectURL( blob );
					const a = document.createElement( 'a' );
					a.href = url;
					a.download = m ? m[ 1 ] : fallbackName;
					document.body.appendChild( a );
					a.click();
					a.remove();
					setTimeout( () => URL.revokeObjectURL( url ), 1000 );
				} )
			);
		},
		post( path, body ) {
			capRetries();
			return window.wp.apiFetch( { path: withNs( path ), method: 'POST', data: body || {} } );
		},
		del( path ) {
			capRetries();
			return window.wp.apiFetch( { path: withNs( path ), method: 'DELETE' } );
		},
		// Undoes one Activity entry. A long record (a queue of images) is put back a part per request: the answer
		// says how many are left in `remaining`, and the same request is sent again while each one leaves less.
		// Resolves with the last answer, whose message counts everything put back.
		async undo( id ) {
			let left = Infinity;
			let r;
			for ( ;; ) {
				r = await api.post( '/actions/' + id + '/undo', {} );
				const now = ( r && r.remaining ) || 0;
				if ( now <= 0 || now >= left ) return r;
				left = now;
			}
		},
	};

	const screens = [];
	const slots = {};

	// Addresses from before the guided redesign, kept working for bookmarks and the readme.
	const REDIRECTS = { inventory: 'assets', css: 'code/css', conflicts: 'code/conflicts' };
	// Old Inventory tab values (asset kinds) and the sub-route names themselves, to the Assets sub-route.
	const ASSET_SUBS = {
		media: 'media',
		widget_type: 'widgets',
		template: 'templates',
		popup: 'popups',
		global_color: 'colors',
		global_font: 'fonts',
		custom_html: 'html',
		block: 'blocks',
		reusable_block: 'patterns',
	};
	[ 'widgets', 'templates', 'popups', 'colors', 'fonts', 'html', 'blocks', 'patterns' ].forEach( ( v ) => ( ASSET_SUBS[ v ] = v ) );

	// Own keys only: "#constructor" or "?kind=toString" must not match something Object.prototype has.
	const own = ( map, key ) => ( Object.prototype.hasOwnProperty.call( map, key ) ? map[ key ] : undefined );

	// "#code/css?severity=critical" -> { route: 'code', sub: 'css', params: { severity: 'critical' } }.
	// An old address is rewritten in place (no new history entry), keeping its query.
	function parseHash() {
		const raw = window.location.hash.replace( /^#/, '' );
		const q = raw.indexOf( '?' );
		const path = q < 0 ? raw : raw.slice( 0, q );
		const qs = q < 0 ? '' : raw.slice( q + 1 );
		if ( own( REDIRECTS, path ) ) {
			window.history.replaceState( null, '', '#' + own( REDIRECTS, path ) + ( qs ? '?' + qs : '' ) );
			return parseHash();
		}
		const parts = path.split( '/' );
		const params = Object.fromEntries( new URLSearchParams( qs ) );
		// Inventory picked its tab with ?kind= (or ?tab=); each tab is now its own Assets sub-route.
		const kind = parts[ 0 ] === 'assets' && parts.length === 1 && own( ASSET_SUBS, params.kind || params.tab );
		if ( kind ) {
			const rest = new URLSearchParams( qs );
			rest.delete( 'kind' );
			rest.delete( 'tab' );
			const left = rest.toString();
			window.history.replaceState( null, '', '#assets/' + kind + ( left ? '?' + left : '' ) );
			return parseHash();
		}
		return { route: parts[ 0 ], sub: parts.slice( 1 ).join( '/' ), params };
	}

	// Renders every component registered for a named slot, or `fallback` when none are registered.
	function Slot( props ) {
		const { name, fallback, ...rest } = props;
		const list = slots[ name ] || [];
		if ( ! list.length ) {
			return fallback === undefined ? null : fallback;
		}
		return html`<${ el.Fragment }>${ list.map( ( C, i ) => html`<${ C } key=${ i } ...${ rest } />` ) }<//>`;
	}

	const SOURCE_LABELS = {
		theme: __( 'Theme', 'strata-site-audit' ),
		customizer: __( 'Customizer', 'strata-site-audit' ),
		wpcode: 'WPCode',
		'code-snippets': 'Code Snippets',
		'simple-css-js': 'Simple Custom CSS and JS',
		'elementor-custom-code': __( 'Elementor Custom Code', 'strata-site-audit' ),
		'elementor-css': __( 'Elementor CSS', 'strata-site-audit' ),
		'elementor-html': __( 'Elementor widget', 'strata-site-audit' ),
		'astra-hooks': __( 'Astra Custom Layouts', 'strata-site-audit' ),
		redirection: 'Redirection',
		'rank-math': 'Rank Math',
		yoast: 'Yoast SEO Premium',
		srm: 'Safe Redirect Manager',
		strata: 'Strata',
	};

	window.Strata = {
		sourceLabel( id ) {
			return SOURCE_LABELS[ id ] || id;
		},
		boot,
		html,
		el,
		api,
		__,
		_n,
		sprintf,
		components: {},
		screens,
		register( route, title, component ) {
			screens.push( { route, title, component } );
		},
		registerSlot( name, component ) {
			( slots[ name ] = slots[ name ] || [] ).push( component );
		},
		hasSlot( name ) {
			return !! ( slots[ name ] && slots[ name ].length );
		},
		Slot,
		parseHash,
		format: {
			number( n ) {
				return new Intl.NumberFormat().format( n || 0 );
			},
			date( mysqlUtc ) {
				if ( ! mysqlUtc ) return '';
				const d = new Date( mysqlUtc.replace( ' ', 'T' ) + 'Z' );
				return d.toLocaleString( undefined, { dateStyle: 'medium', timeStyle: 'short' } );
			},
			plural( n, one, many ) {
				return ( n === 1 ? one : many ).replace( '%d', window.Strata.format.number( n ) );
			},
			// Puts a formatted number into a string chosen with _n(), so translators get real plural forms.
			count( n, text ) {
				// Accepts %d and a translator's positional %1$d.
				return text.replace( /%(?:1\$)?d/, window.Strata.format.number( n ) );
			},
			// An address from scanned data, safe for an href: http(s) or a path on this site, else undefined (no
			// link). A javascript:, data: or protocol-relative address found on the site never becomes a link.
			safeUrl( url ) {
				if ( typeof url !== 'string' ) return undefined;
				const u = url.trim();
				if ( /^https?:\/\/[^\s\\]/i.test( u ) ) return u;
				if ( u.charAt( 0 ) === '/' && u.charAt( 1 ) !== '/' && u.charAt( 1 ) !== '\\' ) return u;
				if ( u.charAt( 0 ) === '#' ) return u; // A screen of this admin page.
				return undefined;
			},
		},
	};
} )();
