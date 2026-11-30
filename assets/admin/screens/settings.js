/**
 * Settings.
 */
( function () {
	'use strict';

	const S = window.Strata;
	const { html, el, api, __ } = S;
	const { useState, useEffect, useRef } = el;

	const PRO = [
		__( 'Scheduled scans with email and Slack alerts', 'strata-site-audit' ),
		__( 'Crawls of up to 100,000 pages and external link checking', 'strata-site-audit' ),
		__( 'Visitor 404 log with suggested redirects', 'strata-site-audit' ),
		__( 'Unused CSS selector detection', 'strata-site-audit' ),
		__( 'What changed since the last scan', 'strata-site-audit' ),
		__( 'Bulk fixes and white-label PDF reports', 'strata-site-audit' ),
	];

	function Field( { title, help, children } ) {
		return html`<div className="strata-setting">
			<div><h3>${ title }</h3>${ help ? html`<p>${ help }</p>` : null }</div>
			<div>${ children }</div>
		</div>`;
	}

	S.components.SettingField = Field;

	// The free edition has no Activate License link (the SDK adds it to Pro only), so a person with a key is told
	// where Pro comes from. Shown only when the server says so (S.boot.licenseHelp: the free edition, Pro off).
	// The Plugins screen row links here with #settings?show=license, which scrolls to it and focuses its heading.
	function LicenseHelp( { show } ) {
		const title = useRef( null );
		useEffect( () => {
			if ( show && title.current ) {
				title.current.scrollIntoView( { block: 'center' } );
				title.current.focus( { preventScroll: true } );
			}
		}, [ show ] );
		/* translators: %s: a link to the person's Freemius account, with the text "your Freemius account". Keep %s exactly as it is (not %1$s): the text is split there. */
		const [ before, after ] = __( 'A key works only in Strata Pro, a separate download. Get it from %s, install it and activate it, then enter your key when it asks. Activating Pro turns off this free version. Your settings and scans stay.', 'strata-site-audit' ).split( '%s' );
		return html`<div className="strata-pro-key">
			<h3 ref=${ title } tabIndex="-1">${ __( 'Have a license key?', 'strata-site-audit' ) }</h3>
			<p>${ before }<a className="strata-pro-link" href="https://users.freemius.com" target="_blank" rel="noopener noreferrer">${ __( 'your Freemius account', 'strata-site-audit' ) }<span className="screen-reader-text"> ${ __( '(opens in a new tab)', 'strata-site-audit' ) }</span></a>${ after }</p>
		</div>`;
	}

	function SettingsScreen( { params } ) {
		const { Skeleton, Button, Tag, ErrorBox } = S.components;
		const q = S.useApi( () => api.get( '/settings' ), [] );
		const [ form, setForm ] = useState( null );
		const seedNext = useRef( false );
		// The last answer that arrived: a refetch that fails (after a save, a test alert, a scan finishing) empties
		// q.data, and the form on screen still needs the plan and the alert status it was drawn with.
		const last = useRef( null );
		if ( q.data ) last.current = q.data;
		const [ saving, setSaving ] = useState( false );
		useEffect( () => {
			// Seed the form once, and again after a save; a background refetch must not wipe what is being typed.
			if ( q.data && ( form === null || seedNext.current ) ) {
				seedNext.current = false;
				const s = q.data.settings;
				setForm( { ...s, excluded_paths: ( s.excluded_paths || [] ).join( '\n' ), ignored_params: ( s.ignored_params || [] ).join( '\n' ), js_class_allowlist: ( s.js_class_allowlist || [] ).join( '\n' ) } );
			}
		}, [ q.data ] );
		if ( ! form && q.error ) return html`<div className="strata-section"><${ ErrorBox } error=${ q.error } onRetry=${ q.reload } /></div>`;
		if ( ! form ) return html`<div className="strata-panel"><${ Skeleton } rows=${ 6 } /></div>`;
		const set = ( k ) => ( e ) => setForm( { ...form, [ k ]: e.target.value } );
		const update = ( k, v ) => setForm( ( f ) => ( { ...f, [ k ]: v } ) );
		const data = q.data || last.current || {};
		const pro = data.is_pro;
		const save = async ( e ) => {
			e.preventDefault();
			setSaving( true );
			try {
				const body = {
					...form,
					excluded_paths: form.excluded_paths.split( '\n' ).map( ( s ) => s.trim() ).filter( Boolean ),
					ignored_params: form.ignored_params.split( '\n' ).map( ( s ) => s.trim() ).filter( Boolean ),
					js_class_allowlist: form.js_class_allowlist.split( '\n' ).map( ( s ) => s.trim() ).filter( Boolean ),
				};
				// An empty page limit is stored as 0, which means as many pages as the plan allows (20,000 on Pro, 500 on Free).
				// The Free form shows 500 as a placeholder, so saving it untouched must not store 500 and cap a later Pro licence.
				body.crawl_limit = parseInt( form.crawl_limit, 10 ) > 0 ? parseInt( form.crawl_limit, 10 ) : 0;
				// The free crawl sends one request at a time, so its form leaves the stored request count alone.
				if ( ! pro ) delete body.crawl_concurrency;
				await api.post( '/settings', body );
				S.toast( __( 'Settings saved.', 'strata-site-audit' ) );
				seedNext.current = true;
				q.reload();
			} catch ( err ) {
				S.toast( err.message, { error: true } );
			}
			setSaving( false );
		};
		const savebar = html`<div className="strata-savebar">
			<${ Button } variant="primary" type="submit" disabled=${ saving }>${ saving ? __( 'Saving...', 'strata-site-audit' ) : __( 'Save settings', 'strata-site-audit' ) }<//>
		</div>`;
		return html`<section>
			<div className="strata-screen-head">
				<div>
					<h1 className="strata-title">${ __( 'Settings', 'strata-site-audit' ) }</h1>
					<p className="strata-lede">${ __( 'Defaults are gentle enough for shared hosting. Lower them if scans slow the site down.', 'strata-site-audit' ) }</p>
				</div>
			</div>
			<form onSubmit=${ save }>
				<div className="strata-section">
					<h2 className="strata-section-title">${ __( 'Scanning', 'strata-site-audit' ) }</h2>
					<div className="strata-panel strata-settings">
						<${ Field } title=${ __( 'Pages to crawl', 'strata-site-audit' ) } help=${ pro ? __( 'Up to 20,000 pages. Enter a number to change that.', 'strata-site-audit' ) : __( 'The free plan checks up to 500 pages per scan.', 'strata-site-audit' ) }>
							<input className="strata-input" type="number" min="0" max=${ pro ? 100000 : 500 } value=${ Number( form.crawl_limit ) > 0 ? form.crawl_limit : '' } placeholder=${ pro ? '20000' : '500' } onInput=${ set( 'crawl_limit' ) } aria-label=${ __( 'Pages to crawl', 'strata-site-audit' ) } />
							${ pro ? null : html` <${ Tag }>${ __( 'Up to 500 on Free', 'strata-site-audit' ) }<//>` }
						<//>
						<${ Field } title=${ __( 'Pause between requests', 'strata-site-audit' ) } help=${ __( 'Milliseconds to wait between rounds of requests.', 'strata-site-audit' ) }>
							<input className="strata-input" type="number" min="0" max="5000" value=${ form.crawl_delay_ms } onInput=${ set( 'crawl_delay_ms' ) } aria-label=${ __( 'Pause between requests', 'strata-site-audit' ) } />
						<//>
						<${ Field } title=${ __( 'Most requests at once', 'strata-site-audit' ) } help=${ pro ? __( 'Strata starts lower and adds requests while your site keeps up. It slows down on its own when the site does.', 'strata-site-audit' ) : __( 'The free crawl checks one page or file at a time. Pro sends several at once and paces itself to your site.', 'strata-site-audit' ) }>
							${ pro
								? html`<input className="strata-input" type="number" min="1" max="5" value=${ form.crawl_concurrency } onInput=${ set( 'crawl_concurrency' ) } aria-label=${ __( 'Most requests at once', 'strata-site-audit' ) } />`
								: html`<span className="strata-static">${ __( 'One at a time', 'strata-site-audit' ) }</span> <${ Tag } tone="accent">Pro<//>` }
						<//>
						<${ Field } title=${ __( 'Paths to skip', 'strata-site-audit' ) } help=${ __( 'One per line. Links under these paths are not crawled.', 'strata-site-audit' ) }>
							<textarea className="strata-input" rows="5" value=${ form.excluded_paths } onInput=${ set( 'excluded_paths' ) } aria-label=${ __( 'Paths to skip', 'strata-site-audit' ) }></textarea>
						<//>
						<${ Field } title=${ __( 'Parameters to ignore', 'strata-site-audit' ) } help=${ __( 'One per line; a name may end in *. A link with one of these in its address is checked and not read as a page of its own.', 'strata-site-audit' ) }>
							<textarea className="strata-input" rows="5" value=${ form.ignored_params } onInput=${ set( 'ignored_params' ) } aria-label=${ __( 'Parameters to ignore', 'strata-site-audit' ) }></textarea>
						<//>
						<${ Field } title=${ __( 'Nofollow links', 'strata-site-audit' ) } help=${ __( 'A link marked nofollow is checked and not followed, as a search engine treats it. Switch this on to read the pages behind such links too.', 'strata-site-audit' ) }>
							<label className="strata-switch">
								<input type="checkbox" role="switch" checked=${ !! form.follow_nofollow } onChange=${ ( e ) => update( 'follow_nofollow', e.target.checked ) } />
								<span className="strata-switch-track" aria-hidden="true"><span className="strata-switch-thumb"></span></span>
								<span className="strata-switch-label">${ __( 'Follow nofollow links', 'strata-site-audit' ) }</span>
							</label>
						<//>
						<${ Field } title=${ __( 'Scans to keep', 'strata-site-audit' ) } help=${ pro ? __( 'Older scans and their results are deleted automatically.', 'strata-site-audit' ) : __( 'Older scans are deleted automatically. Pro keeps up to 20 and shows what changed between them.', 'strata-site-audit' ) }>
							${ pro
								? html`<input className="strata-input" type="number" min="1" max="20" value=${ form.keep_scans } onInput=${ set( 'keep_scans' ) } aria-label=${ __( 'Scans to keep', 'strata-site-audit' ) } />`
								: html`<span className="strata-static">${ __( 'Latest scan and one previous', 'strata-site-audit' ) }</span> <${ Tag } tone="accent">Pro<//>` }
						<//>
						<${ Field } title=${ __( 'Time per background step', 'strata-site-audit' ) } help=${ __( 'Seconds each background step may run before handing off to the next.', 'strata-site-audit' ) }>
							<input className="strata-input" type="number" min="5" max="60" value=${ form.batch_seconds } onInput=${ set( 'batch_seconds' ) } aria-label=${ __( 'Time per background step', 'strata-site-audit' ) } />
						<//>
						${ pro ? null : savebar }
					</div>
				</div>
				<${ S.Slot }
					name="settings.pro"
					form=${ form }
					update=${ update }
					status=${ data }
					reload=${ q.reload }
					fallback=${ html`<div className="strata-section">
						<h2 className="strata-section-title">${ __( 'In Strata Pro', 'strata-site-audit' ) }</h2>
						<div className="strata-panel"><ul className="strata-pro-list">${ PRO.map( ( p ) => html`<li key=${ p }>${ p }</li>` ) }</ul>
						${ S.boot.upgradeUrl ? html`<p className="strata-pro-note"><a className="strata-pro-link" href=${ S.boot.upgradeUrl }>${ __( 'See Strata Pro plans', 'strata-site-audit' ) }</a></p>` : null }
						${ S.boot.licenseHelp ? html`<${ LicenseHelp } show=${ !! params && params.show === 'license' } />` : null }</div>
					</div>` }
				/>
				${ pro ? html`<div className="strata-panel strata-savebar-end">${ savebar }</div>` : null }
			</form>
		</section>`;
	}

	S.register( 'settings', __( 'Settings', 'strata-site-audit' ), SettingsScreen );
} )();
