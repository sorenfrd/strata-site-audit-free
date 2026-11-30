/**
 * Findings: the shared issue row, the guided detail drawer, the findings list and the fix and undo flow.
 */
( function () {
	'use strict';

	const S = window.Strata;
	const { html, el, api, __, _n, sprintf } = S;

	const lineLabel = ( n ) => sprintf( /* translators: %d: line number in a file. */ __( 'line %d', 'strata-site-audit' ), n );
	const STATUS_LABELS = {
		open: __( 'Open', 'strata-site-audit' ),
		fixed: __( 'Fixed', 'strata-site-audit' ),
		ignored: __( 'Ignored', 'strata-site-audit' ),
		accepted: __( 'Intentional', 'strata-site-audit' ),
		wrong: __( 'Reported as wrong', 'strata-site-audit' ),
	};
	// How sure Strata is of a finding: a quiet label, its meaning as a tooltip and as the drawer sentence.
	const CONFIDENCE = {
		confirmed: { label: __( 'Confirmed', 'strata-site-audit' ), text: __( 'Seen on the live site.', 'strata-site-audit' ) },
		stored: { label: __( 'Stored data', 'strata-site-audit' ), text: __( 'Found in stored data; not checked on the live page.', 'strata-site-audit' ) },
		unverified: { label: __( 'Not checked', 'strata-site-audit' ), text: __( 'Could not be checked.', 'strata-site-audit' ) },
	};
	const confidenceOf = ( f ) => CONFIDENCE[ f.confidence || ( f.evidence && f.evidence.confidence ) ] || null;
	// What the live check of a builder finding saw, after the confidence sentence.
	const LIVE_NOTES = {
		confirmed: __( 'Strata loaded a published page that uses it, logged out, and it was missing there.', 'strata-site-audit' ),
		not_published: __( 'No published page uses it, so Strata could not look for it on the live site.', 'strata-site-audit' ),
		not_checked: __( 'Strata could not load a published page that uses it, so it was not seen on the live site.', 'strata-site-audit' ),
	};
	const REASON_MAX = 200;
	// The finding whose drawer should open on the "Mark as intentional" form (set by the row menu).
	let pendingIntent = null;
	// The same for "This is wrong" chosen from a row's menu.
	let pendingWrong = null;
	function ConfidenceLabel( { finding } ) {
		const c = confidenceOf( finding );
		if ( ! c ) return null;
		// The label is visible text; the tooltip repeats the drawer's sentence for pointer users.
		return html`<span className=${ 'strata-conf strata-conf--' + ( finding.confidence || finding.evidence.confidence ) } title=${ c.text }>${ c.label }</span>`;
	}
	// Evidence keys shown in the details list, in words.
	const EVIDENCE_LABELS = {
		php_running: __( 'PHP on this site', 'strata-site-audit' ),
		php_from: __( 'First PHP version affected', 'strata-site-audit' ),
		php_fixed: __( 'First fixed PHP version', 'strata-site-audit' ),
		advisory: __( 'Advisory', 'strata-site-audit' ),
		status: __( 'Status', 'strata-site-audit' ),
		limit: __( 'Page limit', 'strata-site-audit' ),
		not_checked: __( 'Addresses not checked', 'strata-site-audit' ),
		final_url: __( 'Final address', 'strata-site-audit' ),
		error: __( 'Error', 'strata-site-audit' ),
		message: __( 'Message', 'strata-site-audit' ),
		stage: __( 'Stage', 'strata-site-audit' ),
		file: __( 'File', 'strata-site-audit' ),
		path: __( 'Path', 'strata-site-audit' ),
		selector: __( 'Selector', 'strata-site-audit' ),
		property: __( 'Property', 'strata-site-audit' ),
		value: __( 'Value', 'strata-site-audit' ),
		count: __( 'Count', 'strata-site-audit' ),
		width: __( 'Width', 'strata-site-audit' ),
		height: __( 'Height', 'strata-site-audit' ),
		bytes: __( 'Size in bytes', 'strata-site-audit' ),
		mime: __( 'Type', 'strata-site-audit' ),
		code: __( 'HTTP status', 'strata-site-audit' ),
		checked: __( 'What Strata saw', 'strata-site-audit' ),
		target: __( 'Target', 'strata-site-audit' ),
		source: __( 'Source', 'strata-site-audit' ),
		plugin: __( 'Plugin', 'strata-site-audit' ),
		version: __( 'Version', 'strata-site-audit' ),
		host: __( 'Other site', 'strata-site-audit' ),
		name: __( 'Field name', 'strata-site-audit' ),
	};
	const { useState, useEffect, useRef } = el;

	const FIX_LABELS = {
		'disable-snippet': __( 'Disable snippet', 'strata-site-audit' ),
		'trash-template': __( 'Move to trash', 'strata-site-audit' ),
		'remove-global': __( 'Remove global', 'strata-site-audit' ),
		'create-redirect': __( 'Add redirect', 'strata-site-audit' ),
		'collapse-chain': __( 'Collapse chain', 'strata-site-audit' ),
		'replace-link': __( 'Replace link', 'strata-site-audit' ),
		'set-alt-text': __( 'Add alt text', 'strata-site-audit' ),
		'merge-duplicates': __( 'Merge duplicates', 'strata-site-audit' ),
		'trash-media': __( 'Move to trash', 'strata-site-audit' ),
		'merge-and-trash': __( 'Merge and trash copies', 'strata-site-audit' ),
		'remove-shortcode': __( 'Remove shortcode', 'strata-site-audit' ),
		'remove-widget': __( 'Remove from all pages', 'strata-site-audit' ),
		'remove-block': __( 'Remove from all posts', 'strata-site-audit' ),
		'remove-element': __( 'Remove this widget', 'strata-site-audit' ),
		'remove-reference': __( 'Remove reference', 'strata-site-audit' ),
		recheck: __( 'Check again', 'strata-site-audit' ),
	};

	// The label for a fixer on this finding: the recommendation's own wording when it has one.
	function fixLabel( finding, type ) {
		const steps = ( finding.recommendation && finding.recommendation.steps ) || [];
		const step = steps.find( ( x ) => x.action && x.action.fixer === type );
		return ( step && step.action.label ) || FIX_LABELS[ type ] || type;
	}

	const NEEDS_INPUT = {
		'create-redirect': { arg: 'target', label: __( 'Send visitors to', 'strata-site-audit' ), help: __( 'A path on this site like /pricing/ or a full URL.', 'strata-site-audit' ) },
		'replace-link': { arg: 'new_url', label: __( 'Replace with', 'strata-site-audit' ), help: __( 'Strata changes this address wherever WordPress stores it. Posts keep a revision, and Undo puts back anything not edited since.', 'strata-site-audit' ) },
		'set-alt-text': { arg: 'alt', text: true, max: 250, placeholder: '', label: __( 'Alt text', 'strata-site-audit' ), help: __( 'Describe what the image shows for people who cannot see it. Up to 250 characters.', 'strata-site-audit' ) },
	};

	// Fixes that move files to the trash, or take a shortcode out of content, never run in one click from a row:
	// the drawer says what Strata can and cannot see, and asks first. `trash` adds the sentence about hidden
	// trashed files; `checks` lists every place Strata looked for uses, from the server (UseChecks).
	const CONFIRM = {
		'trash-media': {
			note: __( 'Strata checks the site again just before it moves the file, and keeps it if anything uses it.', 'strata-site-audit' ),
			// The same for a set of files (`S.trashCaveat( type, n )` with n over 1).
			noteMany: ( n ) =>
				/* translators: Said before a set of files is moved to the trash. The number of files picks the plural form and is not shown. */
				_n( 'Strata checks the site again just before it moves each file, and keeps any file that something uses.', 'Strata checks the site again just before it moves each file, and keeps any file that something uses.', n, 'strata-site-audit' ),
			ask: __( 'Move this file to the trash?', 'strata-site-audit' ),
			action: __( 'Move to trash', 'strata-site-audit' ),
			trash: true,
			checks: true,
		},
		'merge-and-trash': {
			checks: true,
			note: __( 'Strata points every use it can see (content, builder data, the site icon and the logo) at the kept copy, then moves the copies nothing uses to the trash.', 'strata-site-audit' ),
			ask: __( 'Point every use at the kept copy and move the other copies to the trash?', 'strata-site-audit' ),
			action: __( 'Merge and trash', 'strata-site-audit' ),
			trash: true,
		},
		'remove-shortcode': {
			note: __( 'Strata removes the shortcode tags and keeps the text between them. Layout the plugin added, such as rows and columns, is not rebuilt. Posts keep a revision, and Undo puts back every place not edited since.', 'strata-site-audit' ),
			ask: __( 'Remove this shortcode from every place that uses it?', 'strata-site-audit' ),
			action: __( 'Remove shortcode', 'strata-site-audit' ),
			trash: false,
		},
	};
	const TRASH_HIDDEN = __( 'WordPress hides trashed files while the Media Library trash is turned off, which is its default, so bring a file back with Undo here or in Strata\'s Activity.', 'strata-site-audit' );
	// Removals (widgets, blocks, templates, globals) ask in a dialog that lists every place first (confirm.js).
	const inDialog = ( type ) => !! ( S.asksInDialog && S.asksInDialog( type ) );
	// A step can say its fix needs no input now (`input: false`): Finish adding alt text carries on with the text
	// the first run saved, so it runs in one click and no form opens for it.
	const noInput = ( finding, type ) => ( ( finding && finding.recommendation && finding.recommendation.steps ) || [] ).some( ( st ) => st.action && st.action.fixer === type && st.action.input === false );
	const asksFirst = ( type, finding ) => !! ( ( NEEDS_INPUT[ type ] && ! noInput( finding, type ) ) || CONFIRM[ type ] || inDialog( type ) || type === 'remove-reference' || type === 'remove-code-block' );

	// "What is wrong" for rules whose scanner writes no explanation of its own. Only the problem: what to do
	// comes from the finding's recommendation.
	const WHAT_IS_WRONG = {
		'broken-internal-link': __( 'This address on your site returns an error, so visitors and search engines hit a dead end.', 'strata-site-audit' ),
		'broken-asset': __( 'An image, script or stylesheet on your site fails to load, which can break layout or features.', 'strata-site-audit' ),
		'link-unchecked': __( 'Your host was busy or did not answer each time Strata asked for this address, so Strata could not check it, or the links on it, in this scan. That says nothing about whether it works.', 'strata-site-audit' ),
		'redirect-chain': __( 'Each extra hop slows the page down. Pointing the first redirect straight at the final page removes the detour.', 'strata-site-audit' ),
		'redirect-loop': __( 'These redirects point at each other, so the page never loads.', 'strata-site-audit' ),
		'redirect-to-404': __( 'This redirect sends visitors to a page that does not exist.', 'strata-site-audit' ),
		'redirect-shadowed': __( 'This rule never runs because something else answers the same address first.', 'strata-site-audit' ),
		'duplicate-redirect': __( 'More than one plugin manages a redirect for the same address. Only one of them wins, which makes changes confusing.', 'strata-site-audit' ),
		'http-link-on-https': __( 'Insecure http:// references on an https site cause browser warnings or blocked files.', 'strata-site-audit' ),
		'links-unreadable': __( 'Strata could not load your own pages from the server. Password-protected staging sites and some firewalls block this. The other checks still ran.', 'strata-site-audit' ),
		'unused-template': __( 'Nothing on the site shows this, so it only adds clutter to your library.', 'strata-site-audit' ),
		'unused-global-color': __( 'No page, template or site setting uses this global color.', 'strata-site-audit' ),
		'unused-global-font': __( 'No page, template or site setting uses this global font.', 'strata-site-audit' ),
		'orphan-template-reference': __( 'A page includes a template that no longer exists, so that section renders empty.', 'strata-site-audit' ),
		'theme-builder-condition-overlap': __( 'Two templates are set to display on the same pages. Elementor shows only one of them.', 'strata-site-audit' ),
		'widget-from-inactive-plugin': __( 'The plugin that provides this widget is inactive, so the widget renders nothing where it is used.', 'strata-site-audit' ),
		'draft-only-usage': __( 'This is only used on content that is not published.', 'strata-site-audit' ),
		'unused-reusable-block': __( 'No content uses this synced pattern.', 'strata-site-audit' ),
		'missing-block-type': __( 'Content uses a block that no active plugin registers, so it shows as invalid in the editor.', 'strata-site-audit' ),
		'php-syntax-error': __( 'This code cannot run. If it is active, it may be breaking part of the site right now.', 'strata-site-audit' ),
		'php-removed': __( 'These lines use something newer PHP versions removed. On those versions the code stops with an error when it reaches them.', 'strata-site-audit' ),
		'php-deprecated': __( 'These lines still work, but newer PHP versions warn about them and a later version will remove them.', 'strata-site-audit' ),
		'php-security': __( 'Going by its version number, the PHP this site runs may be missing fixes for security holes that let an attacker run their own code on the server. Updating PHP closes them.', 'strata-site-audit' ),
		'risky-code': __( 'This code uses patterns often found in obfuscated or unsafe code. It is not necessarily malware, but it deserves a look.', 'strata-site-audit' ),
		'deprecated-function': __( 'These WordPress functions are deprecated and may be removed in a future release.', 'strata-site-audit' ),
		'disabled-snippet': __( 'This snippet is switched off, so it does nothing but still sits in your snippet list.', 'strata-site-audit' ),
		'theme-file-modified-parent': __( 'This file differs from the official release of the theme. Edits to a parent theme are lost on its next update.', 'strata-site-audit' ),
		'duplicate-rule': __( 'The same CSS rule is written in more than one place, so a change to one copy may not show.', 'strata-site-audit' ),
		'overridden-declaration': __( 'An !important rule elsewhere always wins, so this declaration never applies.', 'strata-site-audit' ),
		'important-heavy': __( 'Heavy use of !important makes styles hard to override and debug.', 'strata-site-audit' ),
		'dead-selector': __( 'No element on the pages Strata sampled matches this selector. It may be left over from old content, or used only on pages or states the sample did not include.', 'strata-site-audit' ),
		'invalid-css': __( 'Browsers skip rules they cannot parse, so part of this CSS never applies.', 'strata-site-audit' ),
		'scan-error': __( 'Strata could not read this item. The rest of the scan finished normally.', 'strata-site-audit' ),
		'oversized-image': __( 'Pages that show this image download far more than any screen can display, so they load slowly.', 'strata-site-audit' ),
		'missing-alt': __( 'Screen readers announce this image without a description, and search engines cannot tell what it shows.', 'strata-site-audit' ),
		'unused-media': __( 'Strata found no use of this file on the site, so it may only be taking up space.', 'strata-site-audit' ),
		'duplicate-media': __( 'The same file was uploaded more than once, so the extra copies only take up space.', 'strata-site-audit' ),
		'broken-external-link': __( 'A link to another site returns an error, so visitors who follow it hit a dead end.', 'strata-site-audit' ),
		'leftover-shortcode': __( 'Content uses a shortcode that no active plugin provides, so visitors see the raw tag.', 'strata-site-audit' ),
		'unused-addon-plugin': __( 'This add-on is active, but no page uses any of its widgets.', 'strata-site-audit' ),
		'inactive-plugin': __( 'This plugin is switched off, but its files are still on the server.', 'strata-site-audit' ),
		'search-engines-discouraged': __( 'The site tells search engines not to list it, so it may drop out of search results.', 'strata-site-audit' ),
		'page-noindex': __( 'These pages tell search engines not to list them, so people cannot find them by searching.', 'strata-site-audit' ),
		'canonical-other-host': __( 'These pages tell search engines that their real address is on another site, so search engines may list that site instead.', 'strata-site-audit' ),
		'title-missing': __( 'Pages without a title show a bare address in browser tabs and search results.', 'strata-site-audit' ),
		'title-duplicate': __( 'Pages with the same title look the same in search results and browser tabs.', 'strata-site-audit' ),
		'link-no-text': __( 'A screen reader announces this link as just "link", so people using one cannot tell where it goes.', 'strata-site-audit' ),
		'button-no-text': __( 'A screen reader announces this as just "button", so people using one cannot tell what it does.', 'strata-site-audit' ),
		'field-no-label': __( 'A screen reader cannot tell people what to type in this field.', 'strata-site-audit' ),
		'html-lang-missing': __( 'Without a language on the page, screen readers may read it with the wrong voice and browsers may offer the wrong translation.', 'strata-site-audit' ),
	};

	const SKIP_KEYS = [ 'key', 'found_on', 'sides', 'hops', 'explanation', 'rules', 'calls', 'risky', 'edit_url', 'winner', 'losers', 'conditions_a', 'conditions_b', 'overlap', 'units', 'posts', 'payload', 'rule', 'disable', 'unit_id', 'label', 'source', 'template_id', 'global_id', 'post_id', 'attachment_id', 'keep', 'duplicates', 'bytes', 'items', 'older_php', 'found_count', 'instances', 'statuses', 'start_line', 'end_line', 'code_hash', 'copies', 'confidence', 'intentional_reason', 'wrong_note', 'live', 'live_url', 'sample', 'widget', 'node_id', 'more', 'more_places', 'plugins_url', 'checked', 'adds', 'alt_left', 'php_state' ];
	// Page checks about one element: the drawer shows the element's opening tag above the pages it is on.
	const PAGE_ELEMENT_RULES = [ 'link-no-text', 'button-no-text', 'field-no-label' ];
	// Media findings link to the file through "Open where this lives"; their url detail would repeat it.
	const SKIP_MEDIA = [ 'url', 'file' ];

	// The short location under a row title: which file, page or address the finding is about.
	function locationOf( f ) {
		const e = f.evidence || {};
		switch ( f.rule ) {
			case 'broken-internal-link':
			case 'broken-asset':
			case 'link-unchecked':
			case 'http-link-on-https': {
				const from = ( e.found_on || [] ).map( ( w ) => S.format.path( w.url || '' ) ).filter( Boolean );
				if ( ! from.length ) return null;
				const more = from.length > 1 ? ' ' + S.format.count( from.length - 1, /* translators: %d: number of further items not listed. */ _n( 'and %d more', 'and %d more', from.length - 1, 'strata-site-audit' ) ) : '';
				return html`<span>${ __( 'Linked from', 'strata-site-audit' ) } <code>${ from[ 0 ] }</code>${ more }</span>`;
			}
			case 'redirect-chain':
			case 'redirect-loop':
				return html`<code>${ ( e.hops || [] ).map( ( h ) => S.format.path( h.url ) ).concat( e.final_url ? [ S.format.path( e.final_url ) ] : [] ).join( ' → ' ) }</code>`;
			case 'redirect-to-404':
			case 'redirect-shadowed':
				return html`<code>${ e.from } → ${ e.to }</code>`;
			case 'duplicate-redirect':
				return ( e.rules || [] ).map( ( r ) => S.sourceLabel( r.source ) ).join( ', ' );
			case 'php-syntax-error':
			case 'risky-code':
			case 'php-removed':
			case 'php-deprecated':
			case 'deprecated-function':
			case 'invalid-css':
				return html`<span>${ e.label } ${ e.line ? html`<span className="is-faint">${ lineLabel( e.line ) }</span>` : null }</span>`;
			case 'dead-selector':
				return html`<span>${ e.unit_label } ${ e.line ? html`<span className="is-faint">${ lineLabel( e.line ) }</span>` : null }</span>`;
			case 'unused-addon-plugin':
				return ( e.widgets || [] ).join( ', ' );
			case 'plugin-no-use-found':
			case 'inactive-plugin':
				return html`<code>${ e.plugin }</code>`;
			case 'unused-global-color':
				return html`<span><span className="strata-swatch" style=${ { background: e.value } }></span>${ e.value }</span>`;
			case 'unused-global-font':
				return e.value || e.title;
			case 'oversized-image':
			case 'missing-alt':
			case 'unused-media':
				return e.file || null;
			case 'duplicate-media':
				return ( e.duplicates || [] ).map( ( d ) => d.file ).join( ', ' );
			case 'unused-reusable-block':
				return e.title || null;
			case 'link-no-text':
			case 'button-no-text':
			case 'field-no-label':
				return e.sample ? html`<code>${ e.sample }</code>` : null;
			case 'canonical-other-host':
				return e.host || null;
			case 'title-duplicate':
				return e.title || null;
			case 'theme-file-modified-parent':
				return e.path ? html`<code>${ e.path }</code>` : null;
			case 'unused-template':
				return e.type ? sprintf( /* translators: %s: Elementor template type, such as Header or Popup. */ __( '%s template', 'strata-site-audit' ), e.type.charAt( 0 ).toUpperCase() + e.type.slice( 1 ) ) : null;
			default:
				if ( e.sides ) {
					return e.sides.map( ( s ) => s.label ).join( ', ' );
				}
				if ( e.label ) return e.label;
				return null;
		}
	}

	function editLink( entry ) {
		if ( ! entry.post_id ) return null;
		const elementor = String( entry.element || '' ).indexOf( 'elementor' ) === 0;
		return S.boot.adminUrl + 'post.php?post=' + entry.post_id + '&action=' + ( elementor ? 'elementor' : 'edit' );
	}

	function changed( onChanged ) {
		window.dispatchEvent( new Event( 'strata:changed' ) );
		onChanged();
	}

	// One request at a time for a set of controls that act on the same finding: `once( work )` runs `work` unless
	// one is already running, and `busy` is true meanwhile. A second click or Enter would otherwise send the fix
	// again and be answered "already resolved".
	function useOnce() {
		const [ busy, setBusy ] = useState( false );
		const inflight = useRef( false );
		const once = async ( work ) => {
			if ( inflight.current ) return undefined;
			inflight.current = true;
			setBusy( true );
			try {
				return await work();
			} finally {
				inflight.current = false;
				setBusy( false );
			}
		};
		return [ busy, once ];
	}

	async function applyFix( finding, type, args, onChangedRaw ) {
		const onChanged = () => changed( onChangedRaw );
		try {
			const r = await api.post( '/fixes', { finding_id: finding.id, fix_type: type, args: args || {} } );
			S.toast( r.message, {
				action: {
					label: __( 'Undo', 'strata-site-audit' ),
					onClick: async () => {
						try {
							const u = await api.post( '/actions/' + r.action_id + '/undo', {} );
							S.toast( u.message );
						} catch ( e ) {
							S.toast( e.message, { error: true } );
						}
						onChanged();
					},
				},
			} );
			onChanged();
			return true;
		} catch ( e ) {
			S.toast( errorText( e ), { error: true } );
			// 409: already resolved elsewhere. action_id: the fix stopped half way and left an undoable entry in Activity.
			if ( e.code === 'strata_fix_failed' && e.data && ( e.data.status === 409 || e.data.action_id ) ) onChanged();
			return false;
		}
	}

	// Check again: Strata requests the finding's address now. A finding whose address loads is marked resolved
	// (Undo opens it again); otherwise the toast says what Strata saw. The list refreshes either way.
	const RECHECK_RULES = [ 'broken-internal-link', 'broken-asset', 'link-unchecked', 'redirect-to-404', 'broken-external-link' ];
	async function recheckFinding( finding, onChangedRaw ) {
		const onChanged = () => changed( onChangedRaw );
		try {
			const r = await api.post( '/findings/' + finding.id + '/recheck', {} );
			const undo = r.resolved && r.action_id
				? {
						label: __( 'Undo', 'strata-site-audit' ),
						onClick: async () => {
							try {
								S.toast( ( await api.post( '/actions/' + r.action_id + '/undo', {} ) ).message );
							} catch ( e ) {
								S.toast( errorText( e ), { error: true } );
							}
							onChanged();
						},
					}
				: undefined;
			S.toast( r.message, undo ? { action: undo } : {} );
			onChanged();
			return !! r.resolved;
		} catch ( e ) {
			S.toast( errorText( e ), { error: true } );
			return false;
		}
	}

	// Words for a failed request. apiFetch errors carry a message, or only a code (strata_http_502 from rawFetch,
	// invalid_json when a host answers with an HTML error page) and sometimes data.status.
	function errorText( e, bare = false ) {
		const err = e || {};
		const fromCode = /^strata_http_(\d+)$/.exec( err.code || '' );
		const status = ( err.data && err.data.status ) || ( typeof err.status === 'number' ? err.status : 0 ) || ( fromCode ? parseInt( fromCode[ 1 ], 10 ) : 0 );
		if ( err.message && err.code !== 'invalid_json' ) return err.message;
		if ( [ 502, 503, 504 ].includes( status ) ) {
			return sprintf( /* translators: %d: HTTP status code, such as 502. */ __( 'The server did not answer in time (HTTP %d). Try again; a second try is usually faster.', 'strata-site-audit' ), status );
		}
		// Strata's own errors always carry a code and a message. An answer with neither is the host's gateway
		// page (WP Engine answers a timeout with a JSON body that has no message), so say what it most likely is.
		if ( err.code === 'invalid_json' || ( ! err.message && ! err.code && ! status ) ) return __( 'The server did not answer in time. Try again; a second try is usually faster.', 'strata-site-audit' );
		if ( bare && status ) return sprintf( /* translators: %d: HTTP status code. */ __( 'HTTP %d', 'strata-site-audit' ), status );
		return status
			? sprintf( /* translators: %d: HTTP status code. */ __( 'The change could not be made (HTTP %d).', 'strata-site-audit' ), status )
			: __( 'The change could not be made.', 'strata-site-audit' );
	}

	// Where Replace link will change the address, shown before its button. On an error the button stays: the
	// server still checks on submit.
	const PLACES_SHOWN = 8;
	function LinkPlaces( { q } ) {
		if ( q.loading ) {
			return html`<div className="strata-places" role="status">
				<p className="strata-places-more">${ __( 'Looking for every place this link is stored...', 'strata-site-audit' ) }</p>
				<${ S.components.Skeleton } rows=${ 2 } />
			</div>`;
		}
		if ( q.error ) {
			return html`<p className="strata-places-more strata-places-error" role="alert">${ sprintf( /* translators: %s: the error, such as a server message or an HTTP status. */ __( 'Strata could not list the places: %s', 'strata-site-audit' ), errorText( q.error, true ) ) }</p>`;
		}
		if ( ! q.data ) return null;
		const { total, places = [], capped } = q.data;
		const more = total - Math.min( total, PLACES_SHOWN );
		return html`<div className="strata-places">
			<p className="strata-places-title">${ sprintf( /* translators: %d: number of places a link is stored in. */ _n( 'Will change %d place', 'Will change %d places', total, 'strata-site-audit' ), total ) }</p>
			<ul>${ places.slice( 0, PLACES_SHOWN ).map( ( p, i ) => html`<li key=${ i }>${ p.label }</li>` ) }</ul>
			${ more > 0 ? html`<p className="strata-places-more">${ sprintf( /* translators: %d: number of places not listed. */ __( 'and %d more', 'strata-site-audit' ), more ) }</p>` : null }
			${ capped ? html`<p className="strata-places-more">${ __( 'There may be more. The next scan finds any that are left.', 'strata-site-audit' ) }</p>` : null }
		</div>`;
	}

	// The input takes focus when the form opens, unless `autoFocus` is false (a form shown from the start).
	function FixForm( { finding, type, onDone, onChanged, autoFocus = true } ) {
		const spec = NEEDS_INPUT[ type ];
		const [ value, setValue ] = useState( '' );
		const [ busy, setBusy ] = useState( false );
		const [ err, setErr ] = useState( '' );
		const ref = useRef( null );
		useEffect( () => {
			if ( autoFocus && ref.current ) ref.current.focus();
		}, [] );
		const submit = async ( e ) => {
			e.preventDefault();
			const v = value.trim();
			if ( spec.text ? ! v || v.length > spec.max : ! /^(\/|https?:\/\/)/i.test( v ) ) {
				setErr( spec.text ? __( 'Enter alt text of up to 250 characters.', 'strata-site-audit' ) : __( 'Start with / for a page on this site, or with http.', 'strata-site-audit' ) );
				return;
			}
			setErr( '' );
			setBusy( true );
			const ok = await applyFix( finding, type, { [ spec.arg ]: v }, onChanged );
			setBusy( false );
			if ( ok ) onDone();
		};
		const id = 'strata-fix-' + finding.id;
		const places = S.useApi( () => ( type === 'replace-link' ? api.get( '/findings/' + finding.id + '/link-places' ) : null ), [ finding.id, type ] );
		if ( type === 'replace-link' && places.data && places.data.total === 0 ) {
			const none = places.data.capped
				? __( 'Strata could not search everywhere this link may be stored in the time it has, and the part it searched does not hold it. Edit the pages under Where to find it, or try again later.', 'strata-site-audit' )
				: __( 'Strata could not find where this link is stored. It may be written in theme or plugin code, which Strata never edits.', 'strata-site-audit' );
			return html`<p className="strata-places-none" role="status">${ none }</p>`;
		}
		return html`<form className="strata-form" onSubmit=${ submit }>
			<label htmlFor=${ id }>${ spec.label }</label>
			<input id=${ id } ref=${ ref } className="strata-input" type="text" value=${ value } onInput=${ ( e ) => {
				setValue( e.target.value );
				setErr( '' );
			} } placeholder=${ spec.text ? spec.placeholder : '/new-page/' } maxLength=${ spec.max || undefined } aria-describedby=${ id + '-help' } />
			${ err ? html`<p className="strata-field-error" role="alert">${ err }</p>` : null }
			<p className="strata-help" id=${ id + '-help' }>${ spec.help }</p>
			${ type === 'replace-link' ? html`<${ LinkPlaces } q=${ places } />` : null }
			<div><${ S.components.Button } variant="primary" type="submit" disabled=${ busy }>${ fixLabel( finding, type ) }<//></div>
		</form>`;
	}

	// The caveat and the question before a trash fix runs. The question takes focus, so a keyboard user hears it.
	function ConfirmTrash( { finding, type, onDone, onCancel, onChanged } ) {
		const { Button } = S.components;
		const spec = CONFIRM[ type ];
		const [ busy, setBusy ] = useState( false );
		const box = useRef( null );
		const id = 'strata-confirm-' + finding.id;
		// Opened from a step inside the drawer, the question takes focus too.
		useEffect( () => {
			if ( box.current ) box.current.focus();
		}, [] );
		const run = async () => {
			setBusy( true );
			const ok = await applyFix( finding, type, {}, onChanged );
			setBusy( false );
			if ( ok ) onDone();
		};
		// Where Strata looked for uses, from the same checks the fix runs.
		const pre = S.useApi( () => ( spec.checks ? api.get( '/findings/' + finding.id + '/fix-preview', { fix_type: type } ) : Promise.resolve( null ) ), [ finding.id, type ] );
		const refusal = pre.data && pre.data.refusal;
		let checks = null;
		if ( spec.checks && pre.loading && ! pre.data ) checks = html`<${ S.components.Skeleton } rows=${ 3 } />`;
		else if ( pre.error ) checks = html`<p className="strata-places-error" role="alert">${ __( 'Strata could not load the list of places it checks. It still checks them all before anything moves.', 'strata-site-audit' ) }</p>`;
		else if ( pre.data && pre.data.checks ) checks = html`<${ S.components.WhereChecked } checks=${ pre.data.checks } />`;
		return html`<div className="strata-trash-confirm" ref=${ box } tabIndex="-1" role="group" aria-labelledby=${ id }>
			<p>${ spec.note }</p>
			${ checks }
			${ refusal ? html`<p className="strata-places-error" role="alert">${ refusal }</p>` : null }
			${ spec.trash ? html`<p>${ TRASH_HIDDEN }</p>` : null }
			<p className="strata-trash-ask" id=${ id }>${ spec.ask }</p>
			<div className="strata-step-actions">
				${ refusal ? null : html`<${ Button } variant="primary" size="small" disabled=${ busy || ( spec.checks && pre.loading && ! pre.data ) } onClick=${ run }>${ spec.action }<//>` }
				<${ Button } variant="quiet" size="small" disabled=${ busy } onClick=${ onCancel }>${ __( 'Cancel', 'strata-site-audit' ) }<//>
			</div>
		</div>`;
	}

	// Remove reference: lists every place first, then asks in a dialog naming what goes and how many places.
	const IMAGE_FILE = /\.(jpe?g|png|gif|webp|avif|svg|ico|bmp|tiff?|heic)(\?|#|$)/i;
	const MEDIA_FILE = /\.(mp4|m4v|mov|webm|avi|wmv|mp3|wav|ogg|m4a)(\?|#|$)/i;
	function removeAsk( finding, n ) {
		const url = ( finding.evidence && finding.evidence.url ) || '';
		if ( finding.rule === 'broken-internal-link' ) return sprintf( /* translators: %d: number of places. */ _n( 'Remove the link from %d place?', 'Remove the link from %d places?', n, 'strata-site-audit' ), n );
		if ( IMAGE_FILE.test( url ) ) return sprintf( /* translators: %d: number of places. */ _n( 'Remove the image from %d place?', 'Remove the image from %d places?', n, 'strata-site-audit' ), n );
		if ( MEDIA_FILE.test( url ) ) return sprintf( /* translators: %d: number of places. */ _n( 'Remove the video or audio from %d place?', 'Remove the video or audio from %d places?', n, 'strata-site-audit' ), n );
		return sprintf( /* translators: %d: number of places. */ _n( 'Remove the file from %d place?', 'Remove the file from %d places?', n, 'strata-site-audit' ), n );
	}
	function RemoveReference( { finding, onDone, onCancel, onChanged } ) {
		const { Button } = S.components;
		const [ asking, setAsking ] = useState( false );
		const [ busy, setBusy ] = useState( false );
		const places = S.useApi( () => api.get( '/findings/' + finding.id + '/link-places', { for: 'remove-reference' } ), [ finding.id ] );
		const total = places.data ? places.data.total : 0;
		const note = finding.rule === 'broken-internal-link'
			? __( 'Strata takes the link off its text in each place, so the text stays, and empties any setting that holds only this address. No page is deleted. Posts keep a revision, and Undo puts back every place not edited since.', 'strata-site-audit' )
			: __( 'Strata removes only the missing file from each place. An image, video or audio goes, and a block caption under it stays as a paragraph. A cover block keeps its content and loses only its background. An image box or call to action keeps its title and text and loses only the image. A file block for it goes, a link to it keeps its text, and a setting that holds only this address is emptied. No page or file is deleted. Posts keep a revision, and Undo puts back every place not edited since.', 'strata-site-audit' );
		const run = async () => {
			setBusy( true );
			const ok = await applyFix( finding, 'remove-reference', {}, onChanged );
			setBusy( false );
			if ( ok ) onDone();
		};
		let body;
		if ( places.data && total === 0 ) {
			body = html`<p className="strata-places-none" role="status">${ places.data.capped
				? __( 'Strata could not search everywhere this address may be used in the time it has, and the part it searched does not use it. Edit the pages under Where, or try again later.', 'strata-site-audit' )
				: __( 'Strata found no reference to this address that it can remove. It may be written in theme or plugin code, which Strata never edits.', 'strata-site-audit' ) }</p>`;
		} else {
			body = html`<p>${ note }</p><${ LinkPlaces } q=${ places } />
				<div className="strata-step-actions">
					<${ Button } variant="primary" size="small" disabled=${ ! total } onClick=${ () => setAsking( true ) }>${ fixLabel( finding, 'remove-reference' ) }<//>
					<${ Button } variant="quiet" size="small" onClick=${ onCancel }>${ __( 'Cancel', 'strata-site-audit' ) }<//>
				</div>`;
		}
		const Dialog = S.components.ConfirmDialog;
		return html`<div className="strata-fixbox">${ body }
			${ asking && Dialog
				? html`<${ Dialog }
						title=${ removeAsk( finding, total ) }
						onCancel=${ busy ? () => {} : () => setAsking( false ) }
						footer=${ html`<${ Button } variant="primary" disabled=${ busy } onClick=${ run }>${ fixLabel( finding, 'remove-reference' ) }<//>
							<${ Button } variant="quiet" className="strata-modal-cancel" disabled=${ busy } onClick=${ () => setAsking( false ) }>${ __( 'Cancel', 'strata-site-audit' ) }<//>` }
					><p className="strata-modal-note">${ note }</p><${ LinkPlaces } q=${ places } /><//>`
				: null }
			${ asking && ! Dialog
				? html`<div className="strata-trash-confirm" role="group"><p className="strata-trash-ask">${ removeAsk( finding, total ) }</p>
						<div className="strata-step-actions">
							<${ Button } variant="primary" size="small" disabled=${ busy } onClick=${ run }>${ fixLabel( finding, 'remove-reference' ) }<//>
							<${ Button } variant="quiet" size="small" disabled=${ busy } onClick=${ () => setAsking( false ) }>${ __( 'Cancel', 'strata-site-audit' ) }<//>
						</div></div>`
				: null }
		</div>`;
	}

	// The form or the question an action opens in place.
	function InPlace( { finding, type, args, onDone, onCancel, onChanged } ) {
		// Deleting lines of code asks in a dialog that shows the exact lines and where they are (code.js).
		if ( type === 'remove-code-block' ) {
			return html`<${ S.components.DeleteBlockDialog } finding=${ finding } args=${ args } onDone=${ onDone } onCancel=${ onCancel } onChanged=${ onChanged } />`;
		}
		if ( type === 'remove-reference' ) {
			return html`<${ RemoveReference } finding=${ finding } onDone=${ onDone } onCancel=${ onCancel } onChanged=${ onChanged } />`;
		}
		if ( inDialog( type ) ) {
			return html`<${ S.components.FindingFixDialog } finding=${ finding } type=${ type } onDone=${ onDone } onCancel=${ onCancel } onChanged=${ onChanged } />`;
		}
		return html`<div className="strata-fixbox">
			${ CONFIRM[ type ]
				? html`<${ ConfirmTrash } finding=${ finding } type=${ type } onDone=${ onDone } onCancel=${ onCancel } onChanged=${ onChanged } />`
				: html`<${ FixForm } finding=${ finding } type=${ type } onDone=${ onDone } onChanged=${ onChanged } />` }
		</div>`;
	}

	// The sources a conflict involves. With a recommendation each side says whether to keep or remove it;
	// without one, the side that wins today is marked. A side whose place a step already links to gets no
	// second Open link (`linked` holds the step URLs).
	function Sides( { finding, linked } ) {
		const e = finding.evidence || {};
		const rec = finding.recommendation || {};
		const same = ( a, s ) => a && a.label === s.label && ( ! a.source || a.source === s.source );
		const verdict = ( s ) => {
			if ( rec.keep ) {
				if ( same( rec.keep, s ) ) return html`<${ S.components.Tag } tone="accent">${ __( 'Keep', 'strata-site-audit' ) }<//>`;
				if ( ( rec.remove || [] ).some( ( r ) => same( r, s ) ) ) return html`<${ S.components.Tag }>${ __( 'Remove', 'strata-site-audit' ) }<//>`;
				return null;
			}
			return e.winner && e.winner === s.unit_id ? html`<${ S.components.Tag } tone="accent">${ __( 'Wins', 'strata-site-audit' ) }<//>` : null;
		};
		return html`<div className="strata-sides">
			${ ( e.sides || [] ).map( ( s, i ) => {
				const tag = verdict( s );
				const kept = rec.keep ? same( rec.keep, s ) : e.winner && e.winner === s.unit_id;
				return html`<div key=${ i } className=${ S.cx( 'strata-side', kept && 'is-winner' ) }>
					<div className="strata-side-top">
						<span className="strata-side-label">${ s.label }</span>
						${ tag }
					</div>
					<div className="strata-side-meta">
						${ S.sourceLabel( s.source ) }${ s.line ? ', ' + lineLabel( s.line ) : '' }${ s.detail ? ', ' + s.detail : '' }
						${ s.edit_url && ! linked.includes( s.edit_url ) ? html` <a href=${ S.format.safeUrl( s.edit_url ) } target="_blank" rel="noopener noreferrer">${ __( 'Open', 'strata-site-audit' ) }</a>` : null }
					</div>
				</div>`;
			} ) }
		</div>`;
	}

	// Rules whose places are always the asset's usages.
	const USAGE_WHERE = [ 'widget-from-inactive-plugin', 'missing-block-type', 'draft-only-usage' ];

	// Where an asset is used, from the scan's usages, one page at a time: title, path, kind, Edit and View.
	function UsageWhere( { assetId } ) {
		const [ page, setPage ] = useState( 1 );
		const q = S.useApi( () => api.getPaged( '/inventory/assets/' + assetId + '/usages', { page, per_page: 25 } ), [ assetId, page ] );
		if ( q.loading && ! q.data ) return html`<${ S.components.Skeleton } rows=${ 2 } />`;
		if ( q.error ) return html`<${ S.components.ErrorBox } error=${ q.error } onRetry=${ q.reload } />`;
		const rows = ( q.data && q.data.items ) || [];
		if ( ! rows.length ) return html`<p className="strata-where-line">${ __( 'The last scan found no place that uses it.', 'strata-site-audit' ) }</p>`;
		const entries = rows.map( ( u ) => ( {
			title: u.title || '#' + u.object_id,
			url: u.status === 'publish' && u.object_type === 'post' ? u.view_url : '',
			edit_url: u.object_type === 'kit' ? '' : u.edit_url,
			element: [ u.kind, u.instances > 1 ? sprintf( /* translators: %d: number of instances. */ _n( '%d instance', '%d instances', u.instances, 'strata-site-audit' ), u.instances ) : '' ].filter( Boolean ).join( ', ' ),
		} ) );
		return html`<${ el.Fragment }><${ Where } entries=${ entries } />${ q.data.pages > 1 ? html`<${ S.components.Pagination } page=${ page } pages=${ q.data.pages } total=${ q.data.total } onChange=${ setPage } />` : null }<//>`;
	}

	// One declaration of an override as written: its value, with !important when it has it.
	function declared( d ) {
		return ( d.value || '' ) + ( d.important ? ' !important' : '' );
	}

	// The one line that stands in for the value of a declaration in code this user may not read (the server
	// sends the entry without its value and with the reason in `restriction`), or '' when the value is there.
	function heldBack( d ) {
		if ( d.value || ! d.restriction ) return '';
		return ( S.code && S.code.refusalNote( d.restriction ) ) || __( 'Your account is not allowed to see this code.', 'strata-site-audit' );
	}

	function Where( { entries } ) {
		return html`<ul className="strata-where">
			${ entries.map( ( w, i ) => {
				const edit = editLink( w );
				// Builder places carry a title and their own edit link: title, address, kind, then Edit and View.
				if ( w.title ) {
					return html`<li key=${ i }>
						<span>${ w.title } ${ w.url ? html`<code>${ S.format.path( w.url ) }</code>` : null } <span className="is-faint">${ w.element || '' }</span></span>
						<span className="strata-where-links">
							${ w.edit_url ? html`<a href=${ S.format.safeUrl( w.edit_url ) } target="_blank" rel="noopener noreferrer">${ __( 'Edit', 'strata-site-audit' ) }</a>` : null }
							${ w.url ? html`<a href=${ S.format.safeUrl( w.url ) } target="_blank" rel="noopener noreferrer">${ __( 'View', 'strata-site-audit' ) }</a>` : null }
						</span>
					</li>`;
				}
				return html`<li key=${ i }>
					<span><code>${ w.url ? S.format.path( w.url ) : w.label || '' }</code> <span className="is-faint">${ w.element || '' }</span></span>
					${ edit ? html`<a href=${ S.format.safeUrl( edit ) } target="_blank" rel="noopener noreferrer">${ __( 'Edit', 'strata-site-audit' ) }</a>` : w.url ? html`<a href=${ S.format.safeUrl( w.url ) } target="_blank" rel="noopener noreferrer">${ __( 'View', 'strata-site-audit' ) }</a>` : null }
				</li>`;
			} ) }
		</ul>`;
	}

	const PLUGIN_ADDS = {
		widgets: __( 'Elementor widgets', 'strata-site-audit' ),
		blocks: __( 'Blocks', 'strata-site-audit' ),
		shortcodes: __( 'Shortcodes', 'strata-site-audit' ),
		sidebar_widgets: __( 'Sidebar widgets', 'strata-site-audit' ),
		post_types: __( 'Post types', 'strata-site-audit' ),
	};
	const PLUGIN_CHECKS = {
		widgets: __( 'Elementor widgets in content', 'strata-site-audit' ),
		blocks: __( 'Blocks in content and sidebars', 'strata-site-audit' ),
		shortcodes: __( 'Shortcodes in content', 'strata-site-audit' ),
		sidebar_widgets: __( 'Widgets in sidebars', 'strata-site-audit' ),
		code: __( 'Theme files and snippets', 'strata-site-audit' ),
		post_types: __( 'Posts of its post types', 'strata-site-audit' ),
		related: __( 'Plugins that need it', 'strata-site-audit' ),
	};

	// A plugin with no use found: what it adds and every place Strata looked.
	function PluginUsage( { evidence } ) {
		const adds = evidence.adds || {};
		const kinds = Object.keys( PLUGIN_ADDS ).filter( ( k ) => adds[ k ] && ( adds[ k ].names || [] ).length );
		const checked = ( evidence.checked || [] ).filter( ( c ) => PLUGIN_CHECKS[ c ] );
		return html`<${ el.Fragment }>
			${ kinds.length
				? html`<h3>${ __( 'What it adds', 'strata-site-audit' ) }</h3>
					<ul className="strata-where">
						${ kinds.map( ( k ) => {
							const names = adds[ k ].names.map( ( n ) => ( k === 'shortcodes' ? '[' + n + ']' : n ) ).join( ', ' );
							const rest = ( adds[ k ].count || 0 ) - adds[ k ].names.length;
							return html`<li key=${ k }>
								<span>${ PLUGIN_ADDS[ k ] } <code>${ names }</code>${ rest > 0 ? ' ' + S.format.count( rest, /* translators: %d: number of further items not listed. */ _n( 'and %d more', 'and %d more', rest, 'strata-site-audit' ) ) : '' }</span>
							</li>`;
						} ) }
					</ul>`
				: null }
			${ checked.length
				? html`<h3>${ __( 'What Strata checked', 'strata-site-audit' ) }</h3>
					<ul className="strata-where">
						${ checked.map( ( c ) => html`<li key=${ c }><span>${ PLUGIN_CHECKS[ c ] }</span></li>` ) }
					</ul>`
				: null }
		<//>`;
	}

	// Every copy in a duplicate group, the kept one first and marked.
	function Copies( { keep, duplicates } ) {
		const uses = ( c ) => ( c.posts || [] ).length + ( c.options || [] ).length;
		return html`<ul className="strata-where">
			${ [ keep ].concat( duplicates ).map(
				( c, i ) => html`<li key=${ c.id }>
					<span><code>${ c.file }</code> <span className="is-faint">${ S.format.count( uses( c ), /* translators: %d: number of places a file is used. */ _n( '%d use', '%d uses', uses( c ), 'strata-site-audit' ) ) }</span></span>
					${ i === 0 ? html`<${ S.components.Tag } tone="accent">${ __( 'Kept', 'strata-site-audit' ) }<//>` : html`<a href=${ S.format.safeUrl( c.url ) } target="_blank" rel="noopener noreferrer">${ __( 'View', 'strata-site-audit' ) }</a>` }
				</li>`
			) }
		</ul>`;
	}

	// The lines a finding says to delete, or the whole file with its line marked when it names no block.
	function CodePreview( { finding, assetId, line, onChanged, onDone } ) {
		if ( finding && S.code && S.code.hasBlocks( finding.evidence ) ) {
			return html`<${ S.components.CodeBlocks } finding=${ finding } onChanged=${ onChanged } onDone=${ onDone } />`;
		}
		return html`<${ FilePreview } assetId=${ assetId } line=${ line } />`;
	}

	function FilePreview( { assetId, line } ) {
		const { useApi } = S;
		const q = useApi( () => api.get( '/code-units/' + assetId ), [ assetId ] );
		if ( q.loading ) return html`<${ S.components.Skeleton } rows=${ 3 } />`;
		if ( q.error || ! q.data ) return null;
		if ( q.data.restricted && S.code ) return html`<p className="strata-block-note">${ S.code.refusalNote( q.data.restriction ) || S.code.restrictedNote() }</p>`;
		const m = q.data.meta || {};
		if ( ! m.code ) return null;
		return html`<${ S.components.CodeView } code=${ m.code } highlightLine=${ line } truncated=${ m.truncated } />`;
	}

	// Words for a step's link, from where it goes. Links inside Strata stay in this tab.
	function stepLink( url ) {
		const inside = /[?&]page=strata(&|#|$)/.test( url );
		let label = __( 'Open', 'strata-site-audit' );
		// A link Strata built to open the code's own editor with the lines selected (src/Admin/EditorJump.php).
		const jump = /[?&]strata_line=(\d+)&strata_end=(\d+)/.exec( url );
		if ( inside ) label = __( 'Open in Strata', 'strata-site-audit' );
		else if ( jump && S.code ) label = S.code.openLabel( Number( jump[ 1 ] ), Number( jump[ 2 ] ) );
		else if ( /theme-editor\.php/.test( url ) ) label = __( 'View in the Theme File Editor', 'strata-site-audit' );
		else if ( /[?&]page=(edit-snippet|wpcode)/.test( url ) ) label = __( 'Open the snippet', 'strata-site-audit' );
		else if ( /customize\.php/.test( url ) ) label = __( 'Open the Customizer', 'strata-site-audit' );
		else if ( /[?&]action=elementor/.test( url ) ) label = __( 'Edit in Elementor', 'strata-site-audit' );
		else if ( /post\.php/.test( url ) ) label = __( 'Edit', 'strata-site-audit' );
		return inside ? html`<a href=${ S.format.safeUrl( url ) }>${ label }</a>` : html`<a href=${ S.format.safeUrl( url ) } target="_blank" rel="noopener noreferrer">${ label }</a>`;
	}

	// "What to do": the recommendation's steps in order, each with its link and its one-click action.
	// An action that needs input (a new address, alt text) opens its form under the step; a trash action
	// opens its caveat and question there.
	function Steps( { finding, steps, fixing, setFixing, onChanged, onDone, busy, once } ) {
		const { Button } = S.components;
		const open = finding.status === 'open';
		// Several steps can carry the same fixer for different blocks of code: the args tell them apart.
		const keyOf = ( st ) => st.action.fixer + ( st.action.args ? '#' + JSON.stringify( st.action.args ) : '' );
		const run = async ( type, key ) => {
			if ( asksFirst( type, finding ) ) {
				setFixing( key || type );
				return;
			}
			if ( await once( () => applyFix( finding, type, {}, onChanged ) ) ) onDone();
		};
		// A step marked `alt` is another way to do what the step before it does: one of them, never both. It is
		// shown under that step without a number of its own. Only the first action in the list is the filled
		// button (the one Strata recommends); every other way is a plain one.
		const groups = [];
		steps.forEach( ( st ) => {
			if ( st.alt && groups.length ) groups[ groups.length - 1 ].alts.push( st );
			else groups.push( { step: st, alts: [] } );
		} );
		let first = true;
		const part = ( st ) => {
			const type = st.action && open ? st.action.fixer : null;
			const key = type ? keyOf( st ) : null;
			const variant = type && first ? 'primary' : 'default';
			if ( type ) first = false;
			// A link alone reads as part of the sentence; with an action it sits next to the button.
			return html`<p>${ st.text }${ st.url && ! type ? html` ${ stepLink( st.url ) }` : null }</p>
				${ type && fixing !== key
					? html`<div className="strata-step-actions">
							<${ Button } variant=${ variant } size="small" busy=${ busy } onClick=${ () => run( type, key ) }>${ st.action.label || fixLabel( finding, type ) }<//>
							${ st.url ? stepLink( st.url ) : null }
						</div>`
					: null }
				${ type && fixing === key ? html`<${ InPlace } finding=${ finding } type=${ type } args=${ st.action.args } onDone=${ onDone } onCancel=${ () => setFixing( null ) } onChanged=${ onChanged } />` : null }`;
		};
		return html`<ol className=${ 'strata-steps' + ( groups.length === 1 ? ' is-single' : '' ) }>
			${ groups.map( ( g, i ) => html`<li key=${ i }>
				${ part( g.step ) }
				${ g.alts.map( ( st, j ) => html`<div key=${ j } className="strata-step-alt">${ part( st ) }</div>` ) }
			</li>` ) }
		</ol>`;
	}

	function copyDetails( finding ) {
		const text = finding.title + '\n' + JSON.stringify( finding.evidence, null, 2 );
		const done = () => S.toast( __( 'Details copied.', 'strata-site-audit' ) );
		const fail = () => S.toast( __( 'Could not copy. Select the details and copy them by hand.', 'strata-site-audit' ), { error: true } );
		// navigator.clipboard is missing on http:// admin sites; fall back to the legacy command.
		const legacy = () => {
			const ta = document.createElement( 'textarea' );
			ta.value = text;
			ta.setAttribute( 'readonly', '' );
			ta.style.position = 'fixed';
			ta.style.opacity = '0';
			document.body.appendChild( ta );
			ta.select();
			let ok = false;
			try {
				ok = document.execCommand( 'copy' );
			} catch ( e ) {
				ok = false;
			}
			ta.remove();
			( ok ? done : fail )();
		};
		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( text ).then( done ).catch( legacy );
		} else {
			legacy();
		}
	}

	// The mail a person can write to the Strata team about a finding that is wrong. It opens in their own mail
	// program: the plugin sends nothing itself. The body names the check and the versions, never the site, the
	// finding's title or its evidence, which can hold addresses and names of the site; the person adds what they
	// want to share. The mail is in English on purpose, whatever the language of the admin: the team reads it.
	function wrongMail( finding, note ) {
		const conf = finding.confidence || ( finding.evidence && finding.evidence.confidence ) || '';
		const lines = [
			'What is wrong about this finding:',
			note || '',
			'',
			'---',
			'Check: ' + finding.rule + ' (' + finding.scanner + ')',
			'Severity: ' + finding.severity + ( conf ? ', confidence: ' + conf : '' ),
			'Strata ' + ( S.boot.version || '' ) + ( S.boot.isPro ? ' Pro' : '' ) + ', WordPress ' + ( S.boot.wp || '' ) + ', PHP ' + ( S.boot.php || '' ),
		];
		return 'mailto:' + ( S.boot.supportEmail || '' ) + '?subject=' + encodeURIComponent( 'Wrong finding: ' + finding.rule ) + '&body=' + encodeURIComponent( lines.join( '\n' ) );
	}

	// The line that offers that mail.
	function WrongMailLine( { finding, note } ) {
		return html`<p className="strata-help strata-wrong-mail">${ __( 'Tell the Strata team, so the check can be fixed for everyone.', 'strata-site-audit' ) } <a href=${ wrongMail( finding, note ) }>${ __( 'Write an email', 'strata-site-audit' ) }</a></p>`;
	}

	// "This is wrong": the person says the finding is mistaken. It leaves the open issues and the scores, keeps
	// their note, stays marked in later scans, and Undo in the toast or in Activity opens it again.
	function WrongForm( { finding, onDone, onCancel, onSaved, onChanged, once } ) {
		const { Button } = S.components;
		const [ note, setNote ] = useState( '' );
		const [ busy, setBusy ] = useState( false );
		const [ saved, setSaved ] = useState( false );
		const box = useRef( null );
		const input = useRef( null );
		const done = useRef( null );
		useEffect( () => {
			if ( box.current && box.current.scrollIntoView ) box.current.scrollIntoView( { block: 'nearest' } );
			if ( input.current ) input.current.focus();
		}, [] );
		useEffect( () => {
			if ( saved && done.current ) done.current.focus();
		}, [ saved ] );
		const id = 'strata-wrong-' + finding.id;
		const submit = async ( ev ) => {
			ev.preventDefault();
			// One request at a time with the drawer's other buttons (Ignore, the fix): `once` answers undefined when
			// one is already running.
			setBusy( true );
			const ok = await once( () => applyFix( finding, 'ignore', { wrong: true, note: note.trim() }, onChanged ) );
			setBusy( false );
			if ( ok ) {
				setSaved( true );
				if ( onSaved ) onSaved();
			}
		};
		if ( saved ) {
			return html`<div className="strata-fixbox strata-wrong" ref=${ box }>
				<p>${ __( 'Marked as wrong. It no longer counts as an issue here.', 'strata-site-audit' ) }</p>
				<${ WrongMailLine } finding=${ finding } note=${ note.trim() } />
				<div className="strata-step-actions">
					<${ Button } ref=${ done } size="small" onClick=${ onDone }>${ __( 'Done', 'strata-site-audit' ) }<//>
				</div>
			</div>`;
		}
		return html`<div className="strata-fixbox strata-wrong" ref=${ box }>
			<form className="strata-form" onSubmit=${ submit }>
				<label htmlFor=${ id }>${ __( 'What is wrong about it?', 'strata-site-audit' ) }</label>
				<input id=${ id } ref=${ input } className="strata-input" type="text" value=${ note } maxLength=${ REASON_MAX } autoComplete="off" aria-describedby=${ id + '-help' } onInput=${ ( e ) => setNote( e.target.value ) } />
				<p className="strata-help" id=${ id + '-help' }>${ sprintf( /* translators: 1: characters typed, 2: most characters allowed. */ __( 'Optional. Kept with the finding. %1$d of %2$d characters.', 'strata-site-audit' ), note.length, REASON_MAX ) }</p>
				<div className="strata-step-actions">
					<${ Button } variant="primary" size="small" type="submit" disabled=${ busy }>${ __( 'Mark as wrong', 'strata-site-audit' ) }<//>
					<${ Button } variant="quiet" size="small" disabled=${ busy } onClick=${ onCancel }>${ __( 'Cancel', 'strata-site-audit' ) }<//>
				</div>
			</form>
		</div>`;
	}

	// One drawer for every finding: what is wrong, what to do, where, then the technical details collapsed.
	// Mark as intentional: the finding is kept on purpose, with a short reason shown with it, in later scans
	// and in client reports. Undo in the toast or in Activity opens it again.
	function IntentForm( { finding, onDone, onCancel, onChanged } ) {
		const { Button } = S.components;
		const [ reason, setReason ] = useState( '' );
		const [ err, setErr ] = useState( '' );
		const [ busy, setBusy ] = useState( false );
		const box = useRef( null );
		const input = useRef( null );
		useEffect( () => {
			if ( box.current && box.current.scrollIntoView ) box.current.scrollIntoView( { block: 'nearest' } );
			if ( input.current ) input.current.focus();
		}, [] );
		const id = 'strata-intent-' + finding.id;
		const submit = async ( ev ) => {
			ev.preventDefault();
			const v = reason.trim();
			if ( ! v || v.length > REASON_MAX ) {
				setErr( __( 'Add a reason of up to 200 characters.', 'strata-site-audit' ) );
				return;
			}
			setBusy( true );
			const ok = await applyFix( finding, 'ignore', { intentional: true, reason: v }, onChanged );
			setBusy( false );
			if ( ok ) onDone();
		};
		return html`<div className="strata-fixbox strata-intent" ref=${ box }>
			<form className="strata-form" onSubmit=${ submit }>
				<label htmlFor=${ id }>${ __( 'Why is this intentional?', 'strata-site-audit' ) }</label>
				<input id=${ id } ref=${ input } className="strata-input" type="text" value=${ reason } maxLength=${ REASON_MAX } autoComplete="off" aria-describedby=${ id + '-help' } aria-invalid=${ err ? 'true' : undefined } onInput=${ ( e ) => {
					setReason( e.target.value );
					setErr( '' );
				} } />
				${ err ? html`<p className="strata-field-error" role="alert">${ err }</p>` : null }
				<p className="strata-help" id=${ id + '-help' }>${ sprintf( /* translators: 1: characters typed, 2: most characters allowed. */ __( 'Shown with the finding and in client reports. %1$d of %2$d characters.', 'strata-site-audit' ), reason.length, REASON_MAX ) }</p>
				<div className="strata-step-actions">
					<${ Button } variant="primary" size="small" type="submit" disabled=${ busy }>${ __( 'Mark as intentional', 'strata-site-audit' ) }<//>
					<${ Button } variant="quiet" size="small" disabled=${ busy } onClick=${ onCancel }>${ __( 'Cancel', 'strata-site-audit' ) }<//>
				</div>
			</form>
		</div>`;
	}

	function Drawer( { finding, onClose, onChanged, startFix, startIntent } ) {
		const { Button, SeverityTag } = S.components;
		const ref = useRef( null );
		const e = finding.evidence || {};
		const rec = finding.recommendation;
		const steps = ( rec && rec.steps ) || [];
		// A step link that opens an editor at some lines still links the same place as the plain edit link.
		const linked = steps.map( ( st ) => st.url ).filter( Boolean ).map( ( u ) => u.replace( /&strata_line=\d+&strata_end=\d+/, '' ) );
		// Marked as wrong from this drawer: the finding in hand still says open until the list is read again.
		const [ marked, setMarked ] = useState( false );
		const open = finding.status === 'open' && ! marked;
		const hasFix = finding.fix_type && open;
		// The finding's fix is offered once: inside its step when a step carries it, else in the footer.
		const inSteps = steps.some( ( st ) => st.action && st.action.fixer === finding.fix_type );
		const [ fixing, setFixing ] = useState( startFix && hasFix && asksFirst( finding.fix_type, finding ) ? finding.fix_type : null );
		const [ intent, setIntent ] = useState( () => {
			const asked = !! startIntent || pendingIntent === finding.id;
			pendingIntent = null;
			return asked && open;
		} );
		const [ saysWrong, setSaysWrong ] = useState( () => {
			const asked = pendingWrong === finding.id;
			pendingWrong = null;
			return asked && open;
		} );
		S.components.useDialog( ref, onClose, { initialFocus: intent ? '.strata-intent input' : saysWrong ? '.strata-wrong input' : startFix ? '.strata-fixbox input, .strata-trash-confirm' : undefined } );
		const conf = confidenceOf( finding );
		const liveNote = finding.scanner === 'builder-inventory' && e.live ? LIVE_NOTES[ e.live ] : '';

		const addon = [ 'unused-addon-plugin', 'plugin-no-use-found', 'inactive-plugin' ].includes( finding.rule );
		const wrong = e.explanation || WHAT_IS_WRONG[ finding.rule ] || ( rec ? '' : e.advice ) || '';
		const loc = locationOf( finding );
		const found = e.found_on || [];
		// Places the finding counts but does not list in its evidence come from its asset's usages, paged.
		const fromUsages = !! finding.asset_id && finding.scanner === 'builder-inventory' && ! e.sides && ( found.length ? e.found_count > found.length : finding.reach > 1 || USAGE_WHERE.includes( finding.rule ) );
		// CSS declarations that fight each other: every place the property is set.
		let pairs = finding.rule === 'overridden-declaration' && e.winner && e.losers ? [ e.winner ].concat( e.losers ).map( ( d ) => ( { label: d.label || d.unit_id, element: heldBack( d ) || declared( d ) } ) ) : [];
		// The same CSS rule in several sources: each source by name.
		if ( finding.rule === 'duplicate-rule' && Array.isArray( e.units ) ) {
			pairs = e.units.map( ( u ) => {
				const i = String( u ).indexOf( ':' );
				return i > 0 ? { label: S.sourceLabel( String( u ).slice( 0, i ) ), element: String( u ).slice( i + 1 ) } : { label: String( u ) };
			} );
		}
		const extra = Object.keys( e ).filter( ( k ) => ! SKIP_KEYS.includes( k ) && ! ( finding.scanner === 'media' && SKIP_MEDIA.includes( k ) ) && ! ( addon && ( k === 'name' || k === 'advice' ) ) && e[ k ] !== null && e[ k ] !== '' && typeof e[ k ] !== 'object' );
		const code = finding.asset_id && ( e.line || [ 'php-syntax-error', 'risky-code', 'invalid-css' ].includes( finding.rule ) ) && finding.scanner !== 'conflicts';
		// Findings that name blocks of code show those lines, to keep or delete, outside the technical details.
		const blocks = [ 'code-inventory', 'css-analysis', 'conflicts' ].includes( finding.scanner ) && S.code && S.code.hasBlocks( e );
		const technical = ( addon && e.widgets && e.widgets.length ) || e.calls || e.risky || ( e.winner && e.losers ) || ( code && ! blocks ) || extra.length;
		// The footer fix, Ignore and the step buttons share one request at a time.
		const [ acting, once ] = useOnce();
		const runFooter = async () => {
			if ( asksFirst( finding.fix_type, finding ) ) {
				setFixing( finding.fix_type );
				return;
			}
			if ( await once( () => applyFix( finding, finding.fix_type, {}, onChanged ) ) ) onClose();
		};
		const [ checking, setChecking ] = useState( false );
		const recheckable = open && RECHECK_RULES.includes( finding.rule );
		const recheck = async () => {
			setChecking( true );
			const resolved = await recheckFinding( finding, onChanged );
			setChecking( false );
			if ( resolved ) onClose();
		};
		const ignore = async () => {
			if ( await once( () => applyFix( finding, 'ignore', {}, onChanged ) ) ) onClose();
		};

		return html`<div>
			<div className="strata-drawer-backdrop" onClick=${ onClose }></div>
			<aside className="strata-drawer" ref=${ ref } role="dialog" aria-modal="true" aria-labelledby="strata-drawer-title">
				<div className="strata-drawer-head">
					<div><${ SeverityTag } severity=${ finding.severity } />${ ! open ? html`<${ S.components.Tag }>${ STATUS_LABELS[ finding.status ] || finding.status }<//>` : null }<${ ConfidenceLabel } finding=${ finding } /></div>
					<${ Button } variant="quiet" className="strata-icon-btn" icon="close" aria-label=${ __( 'Close', 'strata-site-audit' ) } onClick=${ onClose } />
					<h2 id="strata-drawer-title" tabIndex="-1">${ finding.title }</h2>
					${ conf ? html`<p className="strata-conf-line">${ conf.text }${ liveNote ? ' ' + liveNote : '' }</p>` : null }
				</div>
				<div className="strata-drawer-body">
					${ finding.status === 'wrong' && ! saysWrong
						? html`<h3>${ __( 'Reported as wrong', 'strata-site-audit' ) }</h3><p className="strata-explain">${ e.wrong_note || __( 'No note was added.', 'strata-site-audit' ) }</p><${ WrongMailLine } finding=${ finding } note=${ e.wrong_note || '' } />`
						: null }
					${ finding.status === 'accepted' ? html`<h3>${ __( 'Why it is intentional', 'strata-site-audit' ) }</h3><p className="strata-explain">${ e.intentional_reason || __( 'No reason was given.', 'strata-site-audit' ) }</p>` : null }
					${ wrong ? html`<h3>${ __( 'What is wrong', 'strata-site-audit' ) }</h3><p className="strata-explain">${ wrong }</p>` : null }

					${ steps.length || ( fixing && ! inSteps )
						? html`<h3>${ __( 'What to do', 'strata-site-audit' ) }</h3>
							${ steps.length ? html`<${ Steps } finding=${ finding } steps=${ steps } fixing=${ fixing } setFixing=${ setFixing } busy=${ acting } once=${ once } onChanged=${ onChanged } onDone=${ onClose } />` : null }
							${ fixing && ! inSteps ? html`<${ InPlace } finding=${ finding } type=${ finding.fix_type } onDone=${ onClose } onCancel=${ () => setFixing( null ) } onChanged=${ onChanged } />` : null }`
						: rec === undefined && e.advice && wrong !== e.advice
							? html`<h3>${ __( 'What to do', 'strata-site-audit' ) }</h3><p className="strata-explain">${ e.advice }</p>`
							: null }

					<h3>${ __( 'Where', 'strata-site-audit' ) }</h3>
					${ e.sample && PAGE_ELEMENT_RULES.includes( finding.rule ) ? html`<p className="strata-where-line strata-where-sample">${ __( 'The element:', 'strata-site-audit' ) } <code>${ e.sample }</code></p>` : null }
					${ e.sides ? html`<${ Sides } finding=${ finding } linked=${ linked } />` : null }
					${ e.hops && e.hops.length
						? html`<div className="strata-hops">
								${ e.hops.map( ( h, i ) => html`<span key=${ i }>${ S.format.path( h.url ) } <span className="code">${ h.status }</span> →</span>` ) }
								${ e.final_url ? html`<span>${ S.format.path( e.final_url ) }</span>` : null }
							</div>`
						: null }
					${ e.keep && e.duplicates ? html`<${ Copies } keep=${ e.keep } duplicates=${ e.duplicates } />` : null }
					${ found.length && ! fromUsages ? html`<${ Where } entries=${ found } />` : null }
					${ found.length && ! fromUsages && e.found_count > found.length ? html`<p className="strata-places-more">${ sprintf( /* translators: %d: number of places not listed. */ __( 'and %d more', 'strata-site-audit' ), e.found_count - found.length ) }</p>` : null }
					${ fromUsages ? html`<${ UsageWhere } assetId=${ finding.asset_id } />` : null }
					${ pairs.length ? html`<${ Where } entries=${ pairs } />` : null }
					${ e.rules ? html`<${ Where } entries=${ e.rules.map( ( r ) => ( { url: r.to, element: S.sourceLabel( r.source ) } ) ) } />` : null }
					${ ! e.sides && ! ( e.hops && e.hops.length ) && ! ( e.keep && e.duplicates ) && ! found.length && ! e.rules && ! fromUsages && ! pairs.length
						? html`<p className="strata-where-line">${ loc || __( 'No single place: this is about the site as a whole.', 'strata-site-audit' ) }</p>`
						: null }
					${ e.edit_url && ! linked.includes( e.edit_url ) ? html`<p className="strata-where-open"><a href=${ S.format.safeUrl( e.edit_url ) } target="_blank" rel="noopener noreferrer">${ __( 'Open where this lives', 'strata-site-audit' ) }</a></p>` : null }
					${ finding.rule === 'plugin-no-use-found' ? html`<${ PluginUsage } evidence=${ e } />` : null }
					${ blocks ? html`<h3>${ __( 'Lines to delete', 'strata-site-audit' ) }</h3><${ CodePreview } finding=${ finding } onChanged=${ onChanged } onDone=${ onClose } />` : null }

					${ technical
						? html`<details className="strata-details">
								<summary><${ S.components.Icon } name="chevron-right" size="small" />${ __( 'Technical details', 'strata-site-audit' ) }</summary>
								<div className="strata-details-body">
									${ addon && e.widgets && e.widgets.length ? html`<h4>${ __( 'Widgets it adds', 'strata-site-audit' ) }</h4><p><code>${ e.widgets.join( ', ' ) }</code>${ e.widget_count > e.widgets.length ? ' ' + S.format.count( e.widget_count - e.widgets.length, /* translators: %d: number of further items not listed. */ _n( 'and %d more', 'and %d more', e.widget_count - e.widgets.length, 'strata-site-audit' ) ) : '' }</p>` : null }
									${ e.calls ? html`<h4>${ __( 'Calls', 'strata-site-audit' ) }</h4><ul className="strata-where">${ e.calls.map( ( c, i ) => html`<li key=${ i }><code>${ c.name }()</code><span className="is-faint">${ lineLabel( c.line ) }</span></li>` ) }</ul>` : null }
									${ e.risky ? html`<h4>${ __( 'Patterns', 'strata-site-audit' ) }</h4><ul className="strata-where">${ e.risky.map( ( c, i ) => html`<li key=${ i }><code>${ c.kind }</code><span className="is-faint">${ lineLabel( c.line ) }</span></li>` ) }</ul>` : null }
									${ e.winner && e.losers
										? html`<h4>${ __( 'Declarations', 'strata-site-audit' ) }</h4><ul className="strata-where">
												${ [ e.winner ].concat( e.losers ).map( ( d, i ) => html`<li key=${ i }><span>${ heldBack( d ) ? html`<span>${ heldBack( d ) }</span>` : html`<code>${ declared( d ) }</code>` } <span className="is-faint">${ d.label || d.unit_id }</span></span>${ i === 0 ? html`<${ S.components.Tag } tone="accent">${ __( 'Wins', 'strata-site-audit' ) }<//>` : null }</li>` ) }
											</ul>`
										: null }
									${ code && ! blocks ? html`<h4>${ __( 'Code', 'strata-site-audit' ) }</h4><${ CodePreview } assetId=${ finding.asset_id } line=${ e.line } />` : null }
									${ extra.length
										? html`<h4>${ __( 'Evidence', 'strata-site-audit' ) }</h4>
											<dl className="strata-dl">${ extra.map( ( k ) => html`<dt key=${ k + 't' }>${ EVIDENCE_LABELS[ k ] || k.replace( /_/g, ' ' ) }</dt><dd key=${ k + 'd' }>${ String( e[ k ] ) }</dd>` ) }</dl>`
										: null }
								</div>
							</details>`
						: null }
					${ saysWrong ? html`<h3>${ __( 'This is wrong', 'strata-site-audit' ) }</h3><${ WrongForm } finding=${ finding } onDone=${ onClose } onCancel=${ () => setSaysWrong( false ) } onSaved=${ () => setMarked( true ) } onChanged=${ onChanged } once=${ once } />` : null }
					${ intent && open ? html`<h3>${ __( 'Mark as intentional', 'strata-site-audit' ) }</h3><${ IntentForm } finding=${ finding } onDone=${ onClose } onCancel=${ () => setIntent( false ) } onChanged=${ onChanged } />` : null }
				</div>
				<div className="strata-drawer-foot">
					${ hasFix && ! inSteps && ! fixing ? html`<${ Button } variant="primary" busy=${ acting } onClick=${ runFooter }>${ fixLabel( finding, finding.fix_type ) }<//>` : null }
					${ recheckable ? html`<${ Button } disabled=${ checking } onClick=${ recheck }>${ checking ? __( 'Checking...', 'strata-site-audit' ) : FIX_LABELS.recheck }<//>` : null }
					${ open ? html`<${ Button } busy=${ acting } onClick=${ ignore }>${ __( 'Ignore', 'strata-site-audit' ) }<//>` : null }
					${ open && ! intent && ! saysWrong ? html`<${ Button } onClick=${ () => setIntent( true ) }>${ __( 'Mark intentional', 'strata-site-audit' ) }<//>` : null }
					${ open && ! intent && ! saysWrong ? html`<${ Button } onClick=${ () => setSaysWrong( true ) }>${ __( 'This is wrong', 'strata-site-audit' ) }<//>` : null }
					<${ Button } variant="quiet" onClick=${ () => copyDetails( finding ) }>${ __( 'Copy details', 'strata-site-audit' ) }<//>
				</div>
			</aside>
		</div>`;
	}

	// Leading cell of a selectable row: a checkbox for open findings, an empty cell otherwise. `outside`: the box
	// is off because a selected set is held that this row is not in; it says so on hover and to screen readers.
	function RowCheck( { finding, checked, onSelect, disabled, outside } ) {
		if ( finding.status !== 'open' ) return html`<span></span>`;
		const why = outside ? S.notInSet() : '';
		const descId = why ? 'strata-not-in-set-' + finding.id : undefined;
		return html`<label className="strata-row-check" onClick=${ ( e ) => e.stopPropagation() }>
			<input type="checkbox" disabled=${ !! disabled } checked=${ !! checked } title=${ why || undefined } aria-describedby=${ descId } onChange=${ ( e ) => onSelect( finding, e.target.checked ) } aria-label=${ sprintf( /* translators: %s: finding title. */ __( 'Select %s', 'strata-site-audit' ), finding.title ) } />
			${ why ? html`<span className="screen-reader-text" id=${ descId }>${ why }</span>` : null }
		</label>`;
	}

	// Why a row's box is off while a selected set is held that it is not in.
	S.notInSet = () => __( 'Not in the selected set', 'strata-site-audit' );

	// After Ignore from a row's menu the row leaves the Open list, and the menu button that had the focus goes with it:
	// the focus goes to the title of the row after it (else the one before), else to the screen's heading. It waits
	// for the list to reload, and only acts while the focus is lost, for at most three seconds.
	function focusAfterIgnore( li ) {
		const near = li && ( li.nextElementSibling || li.previousElementSibling );
		const next = near ? near.querySelector( '.strata-row-title' ) : null;
		let ticks = 0;
		const tick = () => {
			if ( S.focusLost() ) {
				const to = next && S.focusable( next ) ? next : document.querySelector( '.strata-main h1, .strata h1' );
				if ( to ) {
					if ( to !== next && ! to.hasAttribute( 'tabindex' ) ) to.setAttribute( 'tabindex', '-1' );
					to.focus();
					return;
				}
			}
			if ( ticks++ < 30 ) setTimeout( tick, 100 );
		};
		setTimeout( tick, 100 );
	}

	// The one issue row every list uses: severity, title, what to do in one line, where, and on the right
	// the one-click fix (or "How to fix", which opens the drawer) and the "..." menu.
	function IssueRow( { finding, onOpen, onChanged, selectable, selectDisabled, selectOutside, selected, onSelect } ) {
		const { SeverityTag, Button, Menu, Tag } = S.components;
		const loc = locationOf( finding );
		const todo = finding.recommendation && finding.recommendation.summary;
		const open = finding.status === 'open';
		const fixable = finding.fix_type && open;
		// One fix request at a time per row: a second click while the first runs would be answered "already resolved".
		const [ busy, setBusy ] = useState( false );
		const inflight = useRef( false );
		const rowRef = useRef( null );
		const once = async ( type ) => {
			if ( inflight.current ) return;
			inflight.current = true;
			setBusy( true );
			try {
				await applyFix( finding, type, {}, onChanged );
			} finally {
				inflight.current = false;
				setBusy( false );
			}
		};
		const quick = async ( ev ) => {
			ev.stopPropagation();
			if ( asksFirst( finding.fix_type, finding ) ) {
				onOpen( finding, true );
				return;
			}
			await once( finding.fix_type );
		};
		const items = [
			{ label: __( 'View details', 'strata-site-audit' ), onClick: () => onOpen( finding ) },
			// Busy while this row's request runs (the ignore itself or its one-click fix), as the button beside it is.
			open
				? {
						label: __( 'Ignore', 'strata-site-audit' ),
						busy,
						onClick: () => {
							if ( ! inflight.current ) focusAfterIgnore( rowRef.current );
							once( 'ignore' );
						},
					}
				: null,
			open
				? {
						label: __( 'Mark intentional', 'strata-site-audit' ),
						onClick: () => {
							// Every list opens the shared drawer its own way; the drawer picks this up and opens the reason form.
							pendingIntent = finding.id;
							onOpen( finding );
						},
					}
				: null,
			open
				? {
						label: __( 'This is wrong', 'strata-site-audit' ),
						onClick: () => {
							pendingWrong = finding.id;
							onOpen( finding );
						},
					}
				: null,
		].filter( Boolean );
		const reason = finding.status === 'accepted' && finding.evidence ? finding.evidence.intentional_reason : '';
		const wrongNote = finding.status === 'wrong' && finding.evidence ? finding.evidence.wrong_note : '';
		let action = null;
		if ( fixable ) {
			action = html`<${ Button } size="small" busy=${ busy } onClick=${ quick }>${ fixLabel( finding, finding.fix_type ) }<//>`;
		} else if ( open ) {
			action = html`<${ Button } variant="link" size="small" onClick=${ ( ev ) => {
				ev.stopPropagation();
				onOpen( finding );
			} }>${ __( 'How to fix', 'strata-site-audit' ) }<//>`;
		} else {
			action = html`<${ Tag }>${ STATUS_LABELS[ finding.status ] || finding.status }<//>`;
		}
		// The whole row stays clickable with a mouse; the keyboard and screen readers get a real button on the title.
		return html`<li
			ref=${ rowRef }
			className=${ S.cx( 'strata-row', ! open && 'is-muted', selectable && 'is-selectable', selected && 'is-selected' ) }
			onClick=${ ( e ) => {
				if ( e.target === e.currentTarget || e.target.closest( '.strata-row-main, .strata-row-sev' ) ) onOpen( finding );
			} }
		>
			${ selectable ? html`<${ RowCheck } finding=${ finding } checked=${ selected } disabled=${ selectDisabled } outside=${ selectOutside } onSelect=${ onSelect } />` : null }
			<div className="strata-row-sev"><${ SeverityTag } severity=${ finding.severity } /></div>
			<div className="strata-row-main">
				<button type="button" className="strata-row-title" onClick=${ ( e ) => {
					e.stopPropagation();
					onOpen( finding );
				} }>${ finding.title }</button>
				${ reason
					? html`<div className="strata-row-rec">${ sprintf( /* translators: %s: the reason a finding was accepted as intentional. */ __( 'Intentional: %s', 'strata-site-audit' ), reason ) }</div>`
					: wrongNote
						? html`<div className="strata-row-rec">${ sprintf( /* translators: %s: what the person wrote about a finding they marked as wrong. */ __( 'Reported as wrong: %s', 'strata-site-audit' ), wrongNote ) }</div>`
					: todo ? html`<div className="strata-row-rec">${ todo }</div>` : null }
				${ loc || finding.reach > 1 || confidenceOf( finding )
					? html`<div className="strata-row-sub">
							<${ ConfidenceLabel } finding=${ finding } />
							${ loc ? html`<span className="strata-row-loc">${ loc }</span>` : null }
							${ finding.reach > 1 ? html`<span className="strata-row-reach">${ finding.evidence && finding.evidence.more_places
								? S.format.count( finding.reach, /* translators: %d: number of places Strata kept; it was seen in more. */ _n( 'more than %d place', 'more than %d places', finding.reach, 'strata-site-audit' ) )
								: S.format.count( finding.reach, /* translators: %d: number of places the finding appears. */ _n( '%d place', '%d places', finding.reach, 'strata-site-audit' ) ) }</span>` : null }
						</div>`
					: null }
			</div>
			<div className="strata-row-action">${ action }</div>
			<${ Menu } label=${ __( 'More actions', 'strata-site-audit' ) } items=${ items } />
		</li>`;
	}

	// The "All" segment means the severities that need attention, the set every count uses; Info lists info
	// findings alone. A table without the severity control lists whatever its query asks for.
	const NEEDS_ATTENTION = 'critical,warning,notice';

	// Each findings table on a screen gets its own field ids, so labels point at the right control.
	let tableSeq = 0;

	// Filters live inside the table unless `value` and `onFilter` are passed: then the caller owns severity,
	// status and the search term (the Issues screen keeps them in the address), and the table reports changes.
	// `extra` is a control the caller adds to the filter bar (the Issues screen's confidence and type filters).
	// `name` tells two full tables on one screen apart (the CSS screen has two); it stays the same across remounts.
	function FindingsTable( { query = {}, compact, limit, emptyTitle, emptyText, emptyAction, filters = true, value, onFilter, extra, name } ) {
		const [ uid ] = useState( () => ++tableSeq );
		const { Segmented, Skeleton, ErrorBox, EmptyState, Pagination } = S.components;
		const controlled = !! ( value && onFilter );
		const [ ownSeverity, setOwnSeverity ] = useState( 'all' );
		const [ ownStatus, setOwnStatus ] = useState( 'open' );
		const [ ownTerm, setOwnTerm ] = useState( '' );
		const severity = controlled ? value.severity || 'all' : ownSeverity;
		const status = controlled ? value.status || 'open' : ownStatus;
		const term = controlled ? value.search || '' : ownTerm;
		const setSeverity = controlled ? ( v ) => onFilter( { severity: v } ) : setOwnSeverity;
		const setStatus = controlled ? ( v ) => onFilter( { status: v } ) : setOwnStatus;
		const [ search, setSearch ] = useState( term );
		// A page number belongs to the filters it was picked under, so a new filter asks for page 1 straight
		// away: one request per filter change, never one for the old page and another for page 1.
		const filterKey = JSON.stringify( [ query, severity, status, term ] );
		const [ paged, setPaged ] = useState( { key: filterKey, page: 1 } );
		const page = paged.key === filterKey ? paged.page : 1;
		const setPage = ( p ) => setPaged( { key: filterKey, page: p } );
		const [ open, setOpen ] = useState( null );
		const perPage = limit || 25;
		// The box follows the term when it changes from outside (Clear filters, a new address).
		useEffect( () => setSearch( term ), [ term ] );
		useEffect( () => {
			if ( search === term ) return undefined;
			const t = setTimeout( () => ( controlled ? onFilter( { search } ) : setOwnTerm( search ) ), 250 );
			return () => clearTimeout( t );
		}, [ search ] );
		const requestKey = filterKey + '|' + page + '|' + perPage;
		// What the list asks GET /findings for, page aside: the bulk slot asks the ids route with the same.
		// The same object while its content is unchanged, so the slot can use it in effect dependencies.
		const params = { ...query, severity: severity === 'all' ? query.severity || ( filters && ! compact ? NEEDS_ATTENTION : '' ) : severity, status, search: term };
		const paramsRef = useRef( null );
		const paramsJson = JSON.stringify( params );
		if ( ! paramsRef.current || paramsRef.current.json !== paramsJson ) paramsRef.current = { json: paramsJson, value: params };
		const listParams = paramsRef.current.value;
		const q = S.useApi(
			() =>
				api
					.getPaged( '/findings', { ...listParams, page, per_page: perPage } )
					.then( ( res ) => ( { ...res, key: requestKey, status } ) ),
			[ requestKey ]
		);
		const items = ( q.data && q.data.items ) || [];
		// While another filter or page loads, the list on screen is the old one: it stays visible but cannot be
		// selected, so a bulk action never runs on rows the new filter would not show.
		const current = !! q.data && q.data.key === requestKey && ! q.loading;
		// A page past the end (the last row of the last page was fixed or ignored) moves back to the new last page,
		// and shows the placeholder rows meanwhile instead of saying the list is empty.
		const pastEnd = current && ! items.length && page > 1 && q.data.pages < page;
		useEffect( () => {
			if ( pastEnd ) setPage( Math.max( 1, q.data.pages ) );
		}, [ pastEnd ] );
		// Selection exists only when a Pro component is registered for the toolbar slot.
		const bulk = ! compact && S.hasSlot( 'findings.toolbar' );
		// Without it, an open list of more than one page says once, where the bar would be, what Pro would do there
		// (only open findings: the ones Pro picks). It follows the answer on screen, which stays while a new filter,
		// page, status or search loads, so it changes only together with the list under it and never moves it on its
		// own: the status it reads is the one the answer was asked for.
		const proNote = ! compact && ! S.hasSlot( 'findings.toolbar' ) && !! q.data && q.data.status === 'open' && q.data.pages > 1;
		const [ selected, setSelected ] = useState( {} );
		// Everything the filters match, when the bulk slot fetched it (`onSelectWhole`): `{ whole: true, items }`,
		// with `off` the ids unticked since. It belongs to the filters and the page it was picked on, as the
		// page's own selection does.
		const [ wholeSet, setWholeSet ] = useState( null );
		// A finished scan is a new list as much as a new filter is: the list reloads (useApi) and the selection goes.
		const scanVersion = S.useScanVersion();
		useEffect( () => {
			setSelected( {} );
			setWholeSet( null );
		}, [ JSON.stringify( query ), severity, status, term, page, scanVersion ] );
		// While the slot says so (`onLock( true )`: a run of its bar goes), no box can change, so the rows sent are the
		// rows shown ticked.
		const [ locked, setLocked ] = useState( false );
		const pickable = items.filter( ( f ) => f.status === 'open' );
		// A held row this page shows as no longer open (fixed or ignored from its own menu) leaves the set.
		const gone = new Set( items.filter( ( f ) => f.status !== 'open' ).map( ( f ) => f.id ) );
		const held = wholeSet ? wholeSet.items.filter( ( f ) => ! wholeSet.off[ f.id ] && ! gone.has( f.id ) ) : [];
		const heldIds = new Set( held.map( ( f ) => f.id ) );
		const isPicked = ( f ) => ( wholeSet ? heldIds.has( f.id ) : !! selected[ f.id ] );
		// Whether a row can be ticked while a whole set is held: only rows the set holds (unticked ones included).
		const inSet = ( f ) => !! wholeSet && wholeSet.items.some( ( x ) => x.id === f.id );
		// With a whole set held, a row unticked leaves it and stays out until ticked again; the set stays whole,
		// so the count the slot shows is still every match but those. A row the set does not hold cannot join it.
		const select = ( f, on ) => {
			if ( wholeSet ) {
				setWholeSet( ( cur ) => {
					if ( ! cur || ! cur.items.some( ( x ) => x.id === f.id ) ) return cur;
					const off = { ...cur.off };
					if ( on ) delete off[ f.id ];
					else off[ f.id ] = true;
					return { ...cur, off };
				} );
				return;
			}
			setSelected( ( cur ) => {
				const next = { ...cur };
				if ( on ) next[ f.id ] = f;
				else delete next[ f.id ];
				return next;
			} );
		};
		// The selection belongs to the filters and the page: a setter handed out under other ones (an ids request
		// that was still on its way when the filter changed) is ignored. Taking or dropping a whole set also
		// drops the page's own ticks.
		const selectionKey = filterKey + '|' + page + '|' + scanVersion;
		// Each change of key is a new generation, so a filter changed and changed back still turns a late call away.
		const selection = useRef( { key: selectionKey, gen: 0 } );
		if ( selection.current.key !== selectionKey ) selection.current = { key: selectionKey, gen: selection.current.gen + 1 };
		const selectWhole = ( ( gen ) => ( list ) => {
			if ( selection.current.gen !== gen ) return;
			setSelected( {} );
			setWholeSet( list ? { whole: true, items: list, off: {} } : null );
		} )( selection.current.gen );
		// On the Open list a row fixed or ignored from its own menu is not shown as closed, it leaves the page:
		// a held id that was on this page and is gone after a reload of the same filters leaves the set too.
		const shown = useRef( null );
		useEffect( () => {
			if ( ! current ) return;
			const before = shown.current;
			shown.current = { key: requestKey, ids: items.map( ( f ) => f.id ) };
			if ( ! wholeSet || ! before || before.key !== requestKey ) return;
			const now = new Set( shown.current.ids );
			const left = before.ids.filter( ( id ) => ! now.has( id ) );
			if ( ! left.length ) return;
			setWholeSet( ( cur ) => {
				if ( ! cur ) return cur;
				const off = { ...cur.off };
				left.forEach( ( id ) => ( off[ id ] = true ) );
				return { ...cur, off };
			} );
		}, [ q.data, current ] );
		// Only rows still listed and still open: a ticked row that was ignored or fixed from its own menu since
		// is gone from the list, and must not be sent with the next bulk action.
		const picked = pickable.filter( ( f ) => selected[ f.id ] );
		// The page box tells the truth about the page: checked when every pickable row of it is ticked (held, for a
		// whole set), mixed when some are, clear when none are.
		const onPage = pickable.filter( ( f ) => isPicked( f ) ).length;
		const allPicked = pickable.length > 0 && onPage === pickable.length;
		const somePicked = onPage > 0 && ! allPicked;
		// Rows of this page a held set does not hold: their boxes are off, and the slot can say why.
		const outside = wholeSet ? pickable.filter( ( f ) => ! inSet( f ) ).length : 0;
		// Unticking "Select all on this page" lets go of everything, a whole set included.
		const selectAll = ( on ) => {
			const next = {};
			if ( on ) pickable.forEach( ( f ) => ( next[ f.id ] = f ) );
			setWholeSet( null );
			setSelected( next );
		};
		const afterBulk = () => {
			setSelected( {} );
			setWholeSet( null );
			changed( q.reload );
		};

		// What the toolbar slot gets. `selected`: what a bulk run acts on, the page's ticked rows, or while a whole
		// set is held (`whole`) the items `onSelectWhole( items )` handed over, in their ids-route shape, minus rows
		// unticked since and rows that left the list. Rows the set holds can be unticked and ticked again; a row it
		// does not hold cannot be ticked meanwhile (its box is disabled, X skips it). `onSelectWhole( items | null )`
		// works only while the filters and page are the ones it was rendered with, unchanged since. `listParams`:
		// what GET /findings is sent, page and per_page aside, the same object while unchanged. `current`: the list
		// shown is the one asked for and no reload is landing. `listId`: the table's `name`, given where a screen draws
		// more than one full table (the CSS screen), else undefined; the same on every mount, so the slot can keep their
		// state apart and find it again after the screen is left and opened again. Also `total`,
		// `pages`, `page` and `onChanged`. `outside`: how many rows of this page a held set does not hold (their boxes
		// are off). `onLock( bool )`: the slot says when the selection must not change (a run of
		// its bar goes) and when it may again.

		// Keys for going through a full list (not the short lists on other screens): J and K move between
		// issues, X ticks the one in focus where rows can be ticked, / goes to the search field. Enter on a
		// title opens it, as a button does. The keys rest while a field has the focus, while a drawer or a
		// dialog is open, and with Ctrl, Alt or the Command key held.
		const root = useRef( null );
		const keyed = filters && ! compact;
		useEffect( () => {
			if ( ! keyed ) return undefined;
			const onKey = ( e ) => {
				if ( e.defaultPrevented || e.ctrlKey || e.metaKey || e.altKey || ! root.current ) return;
				const at = document.activeElement;
				const tag = ( at && at.tagName ) || '';
				if ( tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || ( at && at.isContentEditable ) ) {
					// A tick box is no text field: X on the one in focus is the space bar's job, the other keys work.
					if ( ! ( tag === 'INPUT' && at.type === 'checkbox' ) ) return;
				}
				if ( document.querySelector( '.strata-drawer, .strata-modal' ) ) return;
				const key = e.key.toLowerCase();
				if ( key === '/' ) {
					const field = root.current.querySelector( 'input.strata-search' );
					if ( field ) {
						e.preventDefault();
						field.focus();
					}
					return;
				}
				if ( key !== 'j' && key !== 'k' && key !== 'x' ) return;
				const titles = Array.from( root.current.querySelectorAll( '.strata-list > .strata-row .strata-row-title' ) );
				if ( ! titles.length ) return;
				const row = at && at.closest ? at.closest( '.strata-row' ) : null;
				const i = row ? titles.indexOf( row.querySelector( '.strata-row-title' ) ) : -1;
				if ( key === 'x' ) {
					const box = row ? row.querySelector( '.strata-row-check input:not([disabled])' ) : null;
					if ( box ) {
						e.preventDefault();
						box.click();
					}
					return;
				}
				e.preventDefault();
				const next = key === 'j' ? Math.min( titles.length - 1, i + 1 ) : Math.max( 0, i < 0 ? 0 : i - 1 );
				titles[ next ].focus();
			};
			document.addEventListener( 'keydown', onKey );
			return () => document.removeEventListener( 'keydown', onKey );
		}, [ keyed ] );

		return html`<div className="strata-panel" ref=${ root }>
			${ filters && ! compact
				? html`<div className="strata-filters strata-findings-filters">
						<${ Segmented }
							label=${ __( 'Severity', 'strata-site-audit' ) }
							value=${ severity }
							onChange=${ setSeverity }
							options=${ [
								{ value: 'all', label: __( 'All', 'strata-site-audit' ) },
								{ value: 'critical', label: S.SEVERITY_LABELS.critical },
								{ value: 'warning', label: S.SEVERITY_LABELS.warning },
								{ value: 'notice', label: S.SEVERITY_LABELS.notice },
								{ value: 'info', label: S.SEVERITY_LABELS.info },
							] }
						/>
						<span className="strata-spacer"></span>
						${ extra || null }
						<label htmlFor=${ 'strata-status-' + uid }>
							<span className="strata-filter-label" id=${ 'strata-status-label-' + uid }>${ __( 'Status', 'strata-site-audit' ) }</span>
							<select id=${ 'strata-status-' + uid } className="strata-input" aria-labelledby=${ 'strata-status-label-' + uid } value=${ status } onChange=${ ( e ) => setStatus( e.target.value ) }>
								<option value="open">${ __( 'Open', 'strata-site-audit' ) }</option>
								<option value="ignored">${ __( 'Ignored', 'strata-site-audit' ) }</option>
								<option value="accepted">${ __( 'Intentional', 'strata-site-audit' ) }</option>
								<option value="wrong">${ __( 'Reported as wrong', 'strata-site-audit' ) }</option>
								<option value="fixed">${ __( 'Fixed', 'strata-site-audit' ) }</option>
								<option value="all">${ __( 'All', 'strata-site-audit' ) }</option>
							</select>
						</label>
						<label className="screen-reader-text" htmlFor=${ 'strata-search-' + uid }>${ __( 'Search findings', 'strata-site-audit' ) }</label>
						<input id=${ 'strata-search-' + uid } className="strata-input strata-search" type="search" placeholder=${ __( 'Search', 'strata-site-audit' ) } value=${ search } onInput=${ ( e ) => setSearch( e.target.value ) } />
					</div>`
				: null }
			${ bulk && pickable.length
				? html`<div className=${ S.cx( 'strata-bulkbar', ( wholeSet ? held : picked ).length && 'is-active' ) }>
						<label className="strata-bulkbar-all">
							<input
								type="checkbox"
								disabled=${ ! current || locked }
								checked=${ allPicked }
								ref=${ ( node ) => {
									if ( node ) node.indeterminate = somePicked;
								} }
								onChange=${ ( e ) => selectAll( ! wholeSet && e.target.checked ) }
							/>
							${ __( 'Select all on this page', 'strata-site-audit' ) }
						</label>
						<${ S.Slot }
							name="findings.toolbar"
							selected=${ wholeSet ? held : picked }
							whole=${ !! wholeSet }
							total=${ q.data ? q.data.total : 0 }
							pages=${ q.data ? q.data.pages : 0 }
							page=${ page }
							listParams=${ listParams }
							listId=${ name }
							current=${ current }
							onSelectWhole=${ selectWhole }
							onChanged=${ afterBulk }
							onLock=${ setLocked }
							outside=${ outside }
						/>
					</div>`
				: null }
			${ proNote ? html`<${ BulkProNote }>${ __( 'Strata Pro can act on many findings at once, with one Undo.', 'strata-site-audit' ) }<//>` : null }
			${ ( q.loading && ! q.data ) || pastEnd
				? html`<${ Skeleton } rows=${ 5 } />`
				: q.error
					? html`<div className="strata-panel-error"><${ ErrorBox } error=${ q.error } onRetry=${ q.reload } /></div>`
					: items.length
						? html`<ul className="strata-list">${ items.map( ( f ) => html`<${ IssueRow } key=${ f.id } finding=${ f } onOpen=${ ( x, fix ) => setOpen( { finding: x, fix: !! fix } ) } onChanged=${ q.reload } selectable=${ bulk } selectDisabled=${ ! current || locked || ( !! wholeSet && ! inSet( f ) ) } selectOutside=${ !! wholeSet && ! inSet( f ) } selected=${ isPicked( f ) } onSelect=${ select } />` ) }</ul>`
						: html`<${ EmptyState } title=${ emptyTitle || __( 'Nothing to fix here', 'strata-site-audit' ) } action=${ emptyAction }>${ emptyText || ( severity !== 'all' || term || status !== 'open' ? __( 'No findings match these filters.', 'strata-site-audit' ) : __( 'This part of the site looks clean.', 'strata-site-audit' ) ) }<//>` }
			${ ! compact && q.data ? html`<${ Pagination } page=${ page } pages=${ q.data.pages } total=${ q.data.total } onChange=${ setPage } />` : null }
			${ keyed && items.length
				? html`<p className="strata-keys">${ bulk
					? __( 'Keys: J and K move between issues, Enter opens one, X ticks it, / goes to search.', 'strata-site-audit' )
					: __( 'Keys: J and K move between issues, Enter opens one, / goes to search.', 'strata-site-audit' ) }</p>`
				: null }
			${ open ? html`<${ Drawer } finding=${ open.finding } startFix=${ open.fix } onClose=${ () => setOpen( null ) } onChanged=${ q.reload } />` : null }
		</div>`;
	}

	// Free, where Pro's bulk bar would be on a list of more than one page: one quiet line saying what Pro does
	// there, with the link to the plans. Not sticky and no controls, so it never reads as a locked bar.
	// `children`: the sentence, from the list it sits on.
	function BulkProNote( { children } ) {
		return html`<div className="strata-bulkbar is-note"><${ S.components.ProNote }>${ children }<//></div>`;
	}

	// FindingRow stays as an alias for code written before the shared row had its name.
	Object.assign( S.components, { FindingsTable, IssueRow, FindingRow: IssueRow, FindingDrawer: Drawer, FixForm, BulkProNote } );
	S.FIX_LABELS = FIX_LABELS;
	// The severities the "All" segment lists, for counts that must match the list (the Issues Type filter).
	S.NEEDS_ATTENTION = NEEDS_ATTENTION;
	// The one fix flow (POST /fixes, toast with Undo, Activity entry), for screens that offer fixes outside a row.
	S.applyFix = applyFix;
	// The caveat a trash fix shows before it runs, for the bulk tools: [what Strata can and cannot see, how to get files back].
	// `n`, optional: how many the confirm runs on; over 1, a fix that has set wording uses it.
	S.trashCaveat = ( type, n ) => {
		const spec = CONFIRM[ type ];
		if ( ! spec ) return null;
		return [ n > 1 && spec.noteMany ? spec.noteMany( n ) : spec.note ].concat( spec.trash ? [ TRASH_HIDDEN ] : [] );
	};
} )();
