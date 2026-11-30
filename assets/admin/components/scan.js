/**
 * Scan state store, header and scan controls.
 */
( function () {
	'use strict';

	const S = window.Strata;
	const { html, el, api, __, _n, sprintf } = S;
	const { useState, useEffect, useRef } = el;

	const MODULE_LABELS = {
		'code-inventory': __( 'Reading code', 'strata-site-audit' ),
		'builder-inventory': __( 'Mapping page builder content', 'strata-site-audit' ),
		shortcodes: __( 'Looking for leftover shortcodes', 'strata-site-audit' ),
		media: __( 'Checking media', 'strata-site-audit' ),
		links: __( 'Checking links', 'strata-site-audit' ),
		'css-analysis': __( 'Comparing CSS', 'strata-site-audit' ),
		conflicts: __( 'Looking for conflicts', 'strata-site-audit' ),
		'addon-usage': __( 'Checking plugin usage', 'strata-site-audit' ),
		'external-links': __( 'Checking external links', 'strata-site-audit' ),
		pages: __( 'Checking pages', 'strata-site-audit' ),
		'dead-selectors': __( 'Finding unused selectors', 'strata-site-audit' ),
	};

	/* A small store: the current scan, the latest scan, and a version that bumps when a scan finishes. */
	const store = {
		current: null,
		latest: null,
		loaded: false,
		version: 0,
		listeners: [],
		timer: null,
		emit() {
			this.listeners.forEach( ( l ) => l( this ) );
		},
		subscribe( fn ) {
			this.listeners.push( fn );
			return () => {
				this.listeners = this.listeners.filter( ( l ) => l !== fn );
			};
		},
		refresh() {
			// Every subscriber mounting at first paint asks for a refresh; one request serves them all.
			if ( ! this.inflight ) {
				this.inflight = this.load().finally( () => {
					this.inflight = null;
				} );
			}
			return this.inflight;
		},
		async load() {
			const wasRunning = !! this.current;
			let current;
			try {
				current = ( await api.get( '/scans/current' ) ) || null;
				this.failures = 0;
			} catch ( e ) {
				// A failed poll (offline, a 500, a lost nonce) says nothing about the scan: keep what we
				// know, say so once, and try again a little later.
				this.failures = ( this.failures || 0 ) + 1;
				if ( this.failures === 1 ) {
					S.toast( __( 'Could not reach the site to check on the scan. Trying again.', 'strata-site-audit' ), { error: true } );
				}
				this.loaded = true;
				this.emit();
				this.schedule();
				return;
			}
			this.current = current;
			if ( ! this.current || ! this.loaded || wasRunning ) {
				try {
					this.latest = await api.get( '/scans/latest' );
				} catch ( e ) {
					this.latest = null;
				}
			}
			if ( wasRunning && ! this.current ) {
				this.version++;
			}
			this.loaded = true;
			this.emit();
			this.schedule();
		},
		schedule() {
			clearTimeout( this.timer );
			const polling = this.current && [ 'running', 'queued' ].includes( this.current.status );
			if ( polling || this.failures ) {
				const delay = this.failures ? Math.min( 10000, 2000 * Math.pow( 2, this.failures - 1 ) ) : 2000;
				this.timer = setTimeout( () => this.refresh(), delay );
			}
		},
		// The action in flight ('start', 'pause', 'resume', 'cancel'): the header shows it the moment a
		// button is clicked, since a request costs a WordPress boot (seconds on a large site).
		pending: null,
		async start( modules = [] ) {
			if ( this.pending ) return;
			this.pending = 'start';
			this.emit();
			try {
				this.current = await api.post( '/scans', modules.length ? { modules } : {} );
			} catch ( e ) {
				S.toast( e.message || __( 'The scan could not start.', 'strata-site-audit' ), { error: true } );
				if ( e.code === 'strata_scan_running' ) {
					// Started elsewhere (another tab, a schedule): show that scan.
					this.pending = null;
					await this.refresh();
					return;
				}
			}
			this.pending = null;
			this.emit();
			this.schedule();
		},
		async control( action ) {
			if ( ! this.current || this.pending ) return;
			this.pending = action;
			this.emit();
			try {
				this.current = await api.post( '/scans/' + this.current.id + '/' + action, {} );
			} catch ( e ) {
				// The scan finished just before the click landed: say so plainly, it is not a failure.
				S.toast( e.message, e.code === 'strata_scan_finished' ? {} : { error: true } );
			}
			if ( this.current && [ 'cancelled', 'done' ].includes( this.current.status ) ) {
				this.current = null;
			}
			this.pending = null;
			this.emit();
			this.refresh();
		},
	};

	S.scan = store;
	S.scanVersion = () => store.version;

	function useScan() {
		const [ , force ] = useState( 0 );
		useEffect( () => {
			const off = store.subscribe( () => force( ( n ) => n + 1 ) );
			if ( ! store.loaded ) store.refresh();
			return off;
		}, [] );
		return store;
	}

	// "about 2 minutes left", from this stage's rate so far. Nothing until the rate has settled a little.
	function timeLeft( p, now, n, total ) {
		const started = p.started && p.started[ p.current ];
		if ( ! started || ! now || n < 10 ) return '';
		const elapsed = now - started;
		if ( elapsed < 30 ) return '';
		const seconds = Math.round( ( total - n ) / ( n / elapsed ) );
		if ( seconds < 60 ) return __( 'under a minute left', 'strata-site-audit' );
		const min = Math.round( seconds / 60 );
		if ( min < 60 ) return sprintf( /* translators: %d: minutes. */ _n( 'about %d minute left', 'about %d minutes left', min, 'strata-site-audit' ), min );
		const h = Math.round( min / 60 );
		return sprintf( /* translators: %d: hours. */ _n( 'about %d hour left', 'about %d hours left', h, 'strata-site-audit' ), h );
	}

	// Seconds of silence before the header says it is waiting on the host: above a normal step (60 seconds of
	// budget plus the round of crawl requests in flight when it runs out, at a crawl timeout of 60), since
	// progress is saved per step. See ScanRunner::RESUME_DEAD_SECONDS for the one rare longer case (a first URL with a redirect chain on a slow host).
	const QUIET_SECONDS = 150;

	function quiet( scan ) {
		const p = scan.progress || {};
		return !! ( scan.now && p.progress_at && scan.now - p.progress_at > QUIET_SECONDS );
	}

	function progressText( scan ) {
		const p = scan.progress || {};
		const mod = MODULE_LABELS[ p.current ] || __( 'Starting', 'strata-site-audit' );
		const n = ( p.counts && p.counts[ p.current ] ) || 0;
		// The live total is done plus still queued for this stage, since the crawl queues pages as it finds them.
		// Totals counted when discovery ended are only the fallback for a status without the queue count.
		const total = 'number' === typeof scan.remaining ? n + scan.remaining : ( p.totals && p.totals[ p.current ] ) || 0;
		let text = n > 0 ? sprintf( /* translators: 1: part of the scan running, 2: items done so far. */ __( '%1$s (%2$s)', 'strata-site-audit' ), mod, S.format.number( n ) ) : mod;
		// The "of" form only once something is done (during discovery the count is 0), and "so far" only while
		// the crawl still has pages queued that could add more.
		if ( n > 0 && total > 0 && n <= total ) {
			text = 'links' === p.current && ( 'number' !== typeof scan.remaining || scan.remaining > 0 )
				? sprintf( /* translators: 1: part of the scan running, 2: items done so far, 3: items found so far in this stage, which can still grow. */ __( '%1$s, %2$s of %3$s so far', 'strata-site-audit' ), mod, S.format.number( n ), S.format.number( total ) )
				: sprintf( /* translators: 1: part of the scan running, 2: items done so far, 3: items in this stage. */ __( '%1$s, %2$s of %3$s', 'strata-site-audit' ), mod, S.format.number( n ), S.format.number( total ) );
			const left = timeLeft( p, scan.now, n, total );
			if ( left ) text = sprintf( /* translators: 1: progress text, 2: time left, such as "about 2 minutes left". */ __( '%1$s, %2$s', 'strata-site-audit' ), text, left );
		}
		// Nothing has moved for a while: say so, rather than looking busy. The watchdog re-queues the step on its own.
		if ( quiet( scan ) ) {
			text = sprintf( /* translators: %s: progress text. */ __( '%s, waiting for the host to run the next step', 'strata-site-audit' ), text );
		}
		return text;
	}

	const PENDING_LABELS = {
		start: __( 'Starting...', 'strata-site-audit' ),
		pause: __( 'Pausing...', 'strata-site-audit' ),
		resume: __( 'Resuming...', 'strata-site-audit' ),
		cancel: __( 'Cancelling...', 'strata-site-audit' ),
	};

	// Status, then Report, then the scan buttons. Report keeps its place in every state, so it is never
	// unmounted (and focus never dropped) when a scan starts or ends: exports read the latest finished scans.
	function ScanControl() {
		const s = useScan();
		const { Button } = S.components;
		if ( ! s.loaded ) {
			return html`<div className="strata-scanbar"></div>`;
		}
		const cur = s.current;
		const last = s.latest && s.latest.status === 'done' ? s.latest : null;
		let status = null;
		let actions = null;
		if ( s.pending ) {
			status = html`<span className="strata-progress-text" aria-live="polite"><span className="strata-spinner" aria-hidden="true"></span>${ PENDING_LABELS[ s.pending ] }</span>`;
		} else if ( cur && cur.status === 'paused' ) {
			status = html`<span>${ __( 'Scan paused', 'strata-site-audit' ) }</span>`;
			actions = html`<${ Button } size="small" onClick=${ () => s.control( 'cancel' ) }>${ __( 'Cancel', 'strata-site-audit' ) }<//>
				<${ Button } variant="primary" size="small" onClick=${ () => s.control( 'resume' ) }>${ __( 'Resume', 'strata-site-audit' ) }<//>`;
		} else if ( cur && cur.stalled ) {
			status = html`<span>${ __( 'The scan stopped making progress. Background tasks may be blocked on this host.', 'strata-site-audit' ) }</span>`;
			actions = html`<${ Button } size="small" onClick=${ () => s.control( 'cancel' ) }>${ __( 'Cancel', 'strata-site-audit' ) }<//>
				<${ Button } variant="primary" size="small" onClick=${ () => s.control( 'resume' ) }>${ __( 'Resume', 'strata-site-audit' ) }<//>`;
		} else if ( cur ) {
			status = html`<span className="strata-progress-text"><span className="strata-spinner" aria-hidden="true"></span>${ progressText( cur ) }</span>`;
			actions = html`<${ Button } size="small" onClick=${ () => s.control( 'pause' ) }>${ __( 'Pause', 'strata-site-audit' ) }<//>
				<${ Button } size="small" onClick=${ () => s.control( 'cancel' ) }>${ __( 'Cancel', 'strata-site-audit' ) }<//>
				${ quiet( cur ) ? html`<${ Button } variant="primary" size="small" onClick=${ () => s.control( 'resume' ) }>${ __( 'Resume', 'strata-site-audit' ) }<//>` : null }`;
		} else {
			status = last ? html`<span className="strata-scan-status">${ sprintf( /* translators: %s: relative time, such as "2 hours ago". */ __( 'Last scan %s', 'strata-site-audit' ), S.format.relative( last.finished_at ) ) }</span>` : null;
			actions = html`<${ Button } variant="primary" onClick=${ () => s.start() }>${ last ? __( 'Scan again', 'strata-site-audit' ) : __( 'Run first scan', 'strata-site-audit' ) }<//>`;
		}
		return html`<div className="strata-scanbar">${ status }${ last ? html`<${ ReportMenu } />` : null }${ actions }</div>`;
	}

	// Report: CSV here; plans add more formats through the export.items slot. Exports cover the current
	// results (the latest run of each area), so no scan id is passed.
	function ReportMenu() {
		const { Menu, Tag } = S.components;
		const [ busy, setBusy ] = useState( false );
		const running = useRef( false );
		// The trigger stays enabled while a file is prepared, so keyboard focus is never dropped to the page;
		// a second choice made meanwhile is ignored.
		const run = ( path, fallbackName ) => {
			if ( running.current ) return Promise.resolve();
			running.current = true;
			setBusy( true );
			return api
				.download( S.exportPath ? S.exportPath( path ) : path, fallbackName ) // Plans may add report options (S.exportPath).
				.catch( ( e ) => {
					const status = e && /^strata_http_(\d+)$/.exec( e.code || '' );
					const text = ( e && e.message ) ||
						( status
							? sprintf( /* translators: %s: HTTP status code. */ __( 'Export failed (HTTP %s).', 'strata-site-audit' ), status[ 1 ] )
							: __( 'Export failed.', 'strata-site-audit' ) );
					S.toast( text, { error: true } );
				} )
				.finally( () => {
					running.current = false;
					setBusy( false );
				} );
		};
		const upgrade = S.boot.upgradeUrl;
		return html`<${ Menu } label=${ __( 'Report', 'strata-site-audit' ) } text=${ busy ? __( 'Preparing...', 'strata-site-audit' ) : __( 'Report', 'strata-site-audit' ) }>
			<button role="menuitem" type="button" tabIndex="-1" onClick=${ () => run( '/export/csv', 'strata-findings.csv' ) }>${ __( 'CSV export', 'strata-site-audit' ) }</button>
			<${ S.Slot }
				name="export.items"
				run=${ run }
				fallback=${ html`<${ el.Fragment }>${ [ __( 'PDF report', 'strata-site-audit' ), __( 'Handover report', 'strata-site-audit' ), __( 'Compare with another site', 'strata-site-audit' ) ].map( ( label ) => upgrade
					? html`<a key=${ label } role="menuitem" tabIndex="-1" className="strata-menu-note" href=${ upgrade }>${ label } <${ Tag } tone="accent">${ __( 'Pro', 'strata-site-audit' ) }<//></a>`
					: html`<div key=${ label } className="strata-menu-note">${ label } <${ Tag } tone="accent">${ __( 'Pro', 'strata-site-audit' ) }<//></div>` ) }<//>` }
			/>
		<//>`;
	}

	// One live region that exists from first paint. It announces a scan starting, moving to the next
	// module, and finishing; never the running item count, which would chatter every two seconds.
	function ScanAnnouncer() {
		const s = useScan();
		const cur = s.current;
		const phase = cur ? ( cur.status === 'paused' ? 'paused' : cur.stalled ? 'stalled' : ( cur.progress && cur.progress.current ) || 'start' ) : ( s.loaded ? 'idle' : '' );
		const [ text, setText ] = useState( '' );
		const last = useRef( null );
		useEffect( () => {
			if ( last.current === null ) {
				last.current = phase; // First paint: nothing to announce.
				return;
			}
			if ( phase === last.current ) return;
			const was = last.current;
			last.current = phase;
			if ( phase === 'idle' && was !== 'idle' && was !== '' ) setText( __( 'Scan finished.', 'strata-site-audit' ) );
			else if ( phase === 'paused' ) setText( __( 'Scan paused.', 'strata-site-audit' ) );
			else if ( phase === 'stalled' ) setText( __( 'The scan stopped making progress.', 'strata-site-audit' ) );
			else if ( phase && phase !== 'idle' ) setText( sprintf( /* translators: %s: part of the scan now running. */ __( 'Scanning: %s', 'strata-site-audit' ), MODULE_LABELS[ phase ] || __( 'Starting', 'strata-site-audit' ) ) );
		}, [ phase ] );
		return html`<div className="screen-reader-text" role="status" aria-live="polite">${ text }</div>`;
	}

	function Header() {
		return html`<header className="strata-header">
			<div className="strata-brand">Strata <span>${ __( 'Site audit', 'strata-site-audit' ) }</span></div>
			<${ S.Slot } name="header.extras" />
			<${ ScanControl } />
			<${ ScanAnnouncer } />
		</header>`;
	}

	/* True once a completed scan exists. */
	function useHasScan() {
		const s = useScan();
		return { loaded: s.loaded, has: !! ( s.latest && ( s.latest.status === 'done' || s.current ) ), running: !! s.current };
	}

	function NoScanYet() {
		const s = useScan();
		const { EmptyState, Button } = S.components;
		if ( s.current ) {
			return html`<div className="strata-panel"><${ EmptyState } title=${ __( 'Scanning your site', 'strata-site-audit' ) }>${ __( 'Results appear here when the scan finishes. You can leave this page; it keeps running.', 'strata-site-audit' ) }<//></div>`;
		}
		return html`<div className="strata-panel">
			<${ EmptyState }
				title=${ __( 'No scan yet', 'strata-site-audit' ) }
				action=${ html`<${ Button } variant="primary" onClick=${ () => s.start() }>${ __( 'Run first scan', 'strata-site-audit' ) }<//>` }
			>${ __( 'Strata reads your theme, snippets, CSS and page builder content, then checks every link. Nothing on the site changes during a scan.', 'strata-site-audit' ) }<//>
		</div>`;
	}

	Object.assign( S.components, { Header, ScanControl, ReportMenu, NoScanYet } );
	S.useScan = useScan;
	S.useHasScan = useHasScan;
} )();
