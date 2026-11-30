/**
 * Assets > Media: the thumbnail grid with filter chips, the preview drawer and the duplicates view.
 */
( function () {
	'use strict';

	const S = window.Strata;
	const { html, el, api, __, _n, sprintf } = S;
	const { useState, useEffect, useRef } = el;

	const FILTERS = [
		{ value: 'all', label: __( 'All', 'strata-site-audit' ) },
		{ value: 'unused', label: __( 'Unused', 'strata-site-audit' ) },
		{ value: 'duplicates', label: __( 'Duplicates', 'strata-site-audit' ) },
		{ value: 'oversized', label: __( 'Oversized', 'strata-site-audit' ) },
		{ value: 'no_alt', label: __( 'No alt text', 'strata-site-audit' ) },
	];
	const FILTER_IDS = FILTERS.map( ( f ) => f.value );

	// Status labels on a file, colored like the severity of the finding behind each (text always says it).
	const FLAGS = {
		missing: { label: __( 'File not found', 'strata-site-audit' ), tone: 'missing' },
		trashed: { label: __( 'Trashed', 'strata-site-audit' ), tone: 'trashed' },
		unused: { label: __( 'Unused', 'strata-site-audit' ), tone: 'info' },
		duplicate: { label: __( 'Duplicate', 'strata-site-audit' ), tone: 'notice' },
		oversized: { label: __( 'Oversized', 'strata-site-audit' ), tone: 'notice' },
		no_alt: { label: __( 'No alt text', 'strata-site-audit' ), tone: 'notice' },
	};

	const PER_PAGE = 48;
	const GROUPS_PER_PAGE = 12;

	function fileName( item ) {
		const file = ( item.meta && item.meta.file ) || '';
		return file ? file.split( '/' ).pop() : item.label;
	}

	function extension( item ) {
		const m = /\.([a-z0-9]{1,5})$/i.exec( fileName( item ) );
		if ( m ) return m[ 1 ].toUpperCase();
		return String( item.mime || '' ).split( '/' ).pop().toUpperCase() || __( 'File', 'strata-site-audit' );
	}

	function kindWord( mime ) {
		const m = String( mime || '' );
		if ( m.indexOf( 'video/' ) === 0 ) return __( 'Video', 'strata-site-audit' );
		if ( m.indexOf( 'audio/' ) === 0 ) return __( 'Audio', 'strata-site-audit' );
		if ( m.indexOf( 'image/' ) === 0 ) return __( 'Image', 'strata-site-audit' );
		return __( 'Document', 'strata-site-audit' );
	}

	// Images (SVG included) preview as an <img>; never a file of another type.
	function imageSrc( item, large ) {
		if ( item.missing || String( item.mime || '' ).indexOf( 'image/' ) !== 0 ) return '';
		return ( large ? item.full_url : item.thumb_url ) || item.full_url || '';
	}

	function fileSize( bytes ) {
		const n = bytes || 0;
		/* translators: %s: file size in megabytes. */
		if ( n >= 1048576 ) return sprintf( __( '%s MB', 'strata-site-audit' ), ( n / 1048576 ).toFixed( 1 ) );
		/* translators: %s: file size in kilobytes. */
		if ( n >= 1024 ) return sprintf( __( '%s KB', 'strata-site-audit' ), Math.round( n / 1024 ) );
		/* translators: %d: file size in bytes. */
		return S.format.count( n, _n( '%d byte', '%d bytes', n, 'strata-site-audit' ) );
	}

	function dimensions( item ) {
		const m = item.meta || {};
		return m.width && m.height ? m.width + ' × ' + m.height : '';
	}

	function flagsOf( item ) {
		if ( item.missing ) return [ 'missing' ];
		if ( item.trashed ) return [ 'trashed' ];
		return ( item.flags || [] ).filter( ( f ) => FLAGS[ f ] );
	}

	function uses( n ) {
		/* translators: %d: number of places a file is used. */
		return n ? S.format.count( n, _n( '%d use', '%d uses', n, 'strata-site-audit' ) ) : __( 'Not used', 'strata-site-audit' );
	}

	function Flags( { item } ) {
		const list = flagsOf( item );
		if ( ! list.length ) return null;
		return html`<span className="strata-media-flags">${ list.map( ( f ) => html`<span key=${ f } className=${ 'strata-media-flag is-' + FLAGS[ f ].tone }>${ FLAGS[ f ].label }</span>` ) }</span>`;
	}

	// The square that stands for a file that is not shown as an image: its extension and kind.
	function FileType( { item } ) {
		return html`<span className=${ S.cx( 'strata-filetype', item.missing && 'is-missing' ) }>
			<b>${ extension( item ) }</b>
			<span>${ item.missing ? __( 'Missing', 'strata-site-audit' ) : kindWord( item.mime ) }</span>
		</span>`;
	}

	function Thumb( { item } ) {
		const src = imageSrc( item, false );
		return html`<span className="strata-tile-thumb">
			${ src ? html`<img src=${ src } alt="" loading="lazy" decoding="async" width="160" height="160" />` : html`<${ FileType } item=${ item } />` }
		</span>`;
	}

	// `selectOutside`: the box is off because a selected set is held that this file is not in; it says so.
	function Tile( { item, note, onOpen, selectable, selectDisabled, selectOutside, selected, onSelect } ) {
		const name = fileName( item );
		const why = selectOutside ? S.notInSet() : '';
		const descId = why ? 'strata-not-in-set-media-' + item.id : undefined;
		const facts = [ dimensions( item ), item.missing ? '' : fileSize( item.filesize ) ].filter( Boolean ).join( ', ' );
		return html`<li className=${ S.cx( selected && 'is-selected' ) }>
			${ selectable
				? html`<label className="strata-tile-check">
						<input type="checkbox" disabled=${ !! selectDisabled } checked=${ !! selected } title=${ why || undefined } aria-describedby=${ descId } onChange=${ ( e ) => onSelect( item, e.target.checked ) } aria-label=${ sprintf( /* translators: %s: file name. */ __( 'Select %s', 'strata-site-audit' ), name ) } />
						${ why ? html`<span className="screen-reader-text" id=${ descId }>${ why }</span>` : null }
					</label>`
				: null }
			<button type="button" className="strata-tile" onClick=${ () => onOpen( item ) }>
				<${ Thumb } item=${ item } />
				<span className="strata-tile-name" title=${ name }>${ name }</span>
				${ facts ? html`<span className="strata-tile-meta">${ facts }</span>` : null }
				${ note ? html`<span className="strata-tile-meta">${ note }</span>` : null }
				<${ Flags } item=${ item } />
			</button>
		</li>`;
	}

	function GridSkeleton( { n = 12 } ) {
		return html`<ul className="strata-media-grid is-loading" aria-hidden="true">
			${ Array.from( { length: n }, ( _, i ) => html`<li key=${ i }><span className="strata-tile-thumb"></span><i></i><i></i></li>` ) }
		</ul>`;
	}

	const POST_STATUS = {
		draft: __( 'Draft', 'strata-site-audit' ),
		pending: __( 'Pending review', 'strata-site-audit' ),
		private: __( 'Private', 'strata-site-audit' ),
		future: __( 'Scheduled', 'strata-site-audit' ),
		trash: __( 'Trash', 'strata-site-audit' ),
	};

	// Every place an asset is used, with links to view the page and to edit it, 50 at a time.
	function Usages( { id, version, emptyText } ) {
		const [ page, setPage ] = useState( 1 );
		useEffect( () => setPage( 1 ), [ id ] );
		const q = S.useApi( () => api.getPaged( '/inventory/assets/' + id + '/usages', { page, per_page: 50 } ), [ id, version, page ] );
		// Fewer uses after a fix can leave this page empty: step back to the last one.
		useEffect( () => {
			if ( q.data && page > 1 && page > q.data.pages ) setPage( q.data.pages );
		}, [ q.data, page ] );
		if ( q.loading && ! q.data ) return html`<${ S.components.Skeleton } rows=${ 2 } />`;
		if ( q.error ) return html`<${ S.components.ErrorBox } error=${ q.error } onRetry=${ q.reload } />`;
		const rows = q.data ? q.data.items : [];
		if ( ! rows.length ) return html`<ul className="strata-usages"><li className="is-muted">${ emptyText || __( 'Not used anywhere.', 'strata-site-audit' ) }</li></ul>`;
		return html`<${ el.Fragment }><ul className="strata-usages">
			${ rows.map(
				// Several uses of one file can share a type and id (the site icon and the logo are both option 0).
				( u, i ) => html`<li key=${ i }>
					<span>${ u.title || '#' + u.object_id }</span>
					${ u.status && u.status !== 'publish' ? html`<${ S.components.Tag }>${ POST_STATUS[ u.status ] || u.status }<//>` : null }
					${ u.view_url && u.status === 'publish' ? html`<a href=${ S.format.safeUrl( u.view_url ) } target="_blank" rel="noopener noreferrer">${ __( 'View', 'strata-site-audit' ) }</a>` : null }
					${ u.object_type !== 'kit' && u.edit_url ? html`<a href=${ S.format.safeUrl( u.edit_url ) } target="_blank" rel="noopener noreferrer">${ __( 'Edit', 'strata-site-audit' ) }</a>` : null }
				</li>`
			) }
		</ul>
		<${ S.components.Pagination } page=${ page } pages=${ q.data.pages } total=${ q.data.total } onChange=${ setPage } /><//>`;
	}

	function uploadedOn( iso ) {
		if ( ! iso ) return '';
		const d = new Date( iso );
		return isNaN( d.getTime() ) ? '' : d.toLocaleDateString( undefined, { dateStyle: 'medium' } );
	}

	// Alt text: shown when set; when the scan asked for it, edited in place through the Add alt text fix. A half
	// done image (a run saved the text and stopped with pages left) shows its text and, under it, the same Finish
	// button as its issue row: the open finding's step says so (`input: false`), and it runs with no text.
	function AltText( { item, findings, onChanged } ) {
		const fid = ( item.finding_ids || {} )[ 'missing-alt' ];
		const [ busy, setBusy ] = useState( false );
		const inflight = useRef( false );
		if ( item.alt ) {
			const open = fid ? findings.find( ( f ) => f.id === fid ) : null;
			const step = open ? ( ( open.recommendation && open.recommendation.steps ) || [] ).find( ( st ) => st.action && st.action.fixer === 'set-alt-text' && st.action.input === false ) : null;
			// One request at a time: a second click while the first runs would be answered "already resolved".
			const finish = async () => {
				if ( inflight.current ) return;
				inflight.current = true;
				setBusy( true );
				try {
					await S.applyFix( open, 'set-alt-text', {}, onChanged );
				} finally {
					inflight.current = false;
					setBusy( false );
				}
			};
			return html`<p className="strata-media-alt">${ item.alt }</p>
				${ step
					? html`<p className="strata-media-sub">${ step.text }</p>
						<div className="strata-step-actions"><${ S.components.Button } variant="primary" size="small" busy=${ busy } onClick=${ finish }>${ step.action.label }<//></div>`
					: null }`;
		}
		if ( fid ) {
			return html`<p className="strata-media-why">${ __( 'Screen readers announce this image without a description, and search engines cannot tell what it shows.', 'strata-site-audit' ) }</p>
				<div className="strata-fixbox strata-media-altform"><${ S.components.FixForm } finding=${ { id: fid, status: 'open' } } type="set-alt-text" autoFocus=${ false } onDone=${ () => {} } onChanged=${ onChanged } /></div>`;
		}
		return html`<p className="strata-media-sub is-muted">${ __( 'No alt text. It is only needed where the image shows on a page.', 'strata-site-audit' ) }</p>`;
	}

	// The file's open findings as issue rows (`q` is the drawer's request for them). Missing alt text is left out
	// only while the Alt text field above asks for the text.
	function Issues( { item, q, onOpenFinding, onChanged } ) {
		if ( q.loading && ! q.data ) return html`<${ S.components.Skeleton } rows=${ 1 } />`;
		if ( q.error ) return html`<${ S.components.ErrorBox } error=${ q.error } onRetry=${ q.reload } />`;
		const askingAlt = ! item.alt && ( item.finding_ids || {} )[ 'missing-alt' ];
		const items = ( ( q.data && q.data.items ) || [] ).filter( ( f ) => ! ( askingAlt && f.rule === 'missing-alt' ) );
		if ( ! items.length ) return html`<p className="strata-media-sub is-muted">${ askingAlt ? __( 'No other open issues.', 'strata-site-audit' ) : __( 'No open issues.', 'strata-site-audit' ) }</p>`;
		const { IssueRow } = S.components;
		return html`<ul className="strata-list strata-media-issues">${ items.map( ( f ) => html`<${ IssueRow } key=${ f.id } finding=${ f } onOpen=${ ( x, fix ) => onOpenFinding( x, fix ) } onChanged=${ onChanged } />` ) }</ul>`;
	}

	function MediaDrawer( { item, version, onClose, onChanged, onOpenFinding } ) {
		const { Button } = S.components;
		const ref = useRef( null );
		S.components.useDialog( ref, onClose );
		const name = fileName( item );
		const src = imageSrc( item, true );
		const image = String( item.mime || '' ).indexOf( 'image/' ) === 0;
		const flags = item.flags || [];
		const unused = ! item.missing && ! item.usage_count;
		const stem = name.replace( /\.[^.]+$/, '' );
		// The file's open findings, read once for the Issues list and for the Alt text section.
		const issues = S.useApi( () => api.getPaged( '/findings', { asset_id: item.id, status: 'open', severity: 'critical,warning,notice,info', per_page: 20 } ), [ item.id, version ] );
		const facts = [
			[ __( 'Dimensions', 'strata-site-audit' ), dimensions( item ) ],
			[ __( 'File size', 'strata-site-audit' ), item.missing ? '' : fileSize( item.filesize ) ],
			[ __( 'Type', 'strata-site-audit' ), extension( item ) ],
			[ __( 'Uploaded', 'strata-site-audit' ), uploadedOn( item.uploaded ) ],
			[ __( 'File', 'strata-site-audit' ), html`<code>${ ( item.meta && item.meta.file ) || name }</code>` ],
		].filter( ( f ) => f[ 1 ] );
		return html`<div>
			<div className="strata-drawer-backdrop" onClick=${ onClose }></div>
			<aside className="strata-drawer strata-media-drawer" ref=${ ref } role="dialog" aria-modal="true" aria-labelledby="strata-media-title">
				<div className="strata-drawer-head">
					<div>${ flagsOf( item ).length ? html`<${ Flags } item=${ item } />` : html`<span className="is-faint">${ kindWord( item.mime ) }</span>` }</div>
					<${ Button } variant="quiet" className="strata-icon-btn" icon="close" aria-label=${ __( 'Close', 'strata-site-audit' ) } onClick=${ onClose } />
					<h2 id="strata-media-title" tabIndex="-1">${ name }</h2>
				</div>
				<div className="strata-drawer-body">
					<div className=${ S.cx( 'strata-media-preview', ! src && 'is-file' ) }>
						${ src
							? html`<img src=${ src } alt=${ item.alt || '' } width=${ ( item.meta && item.meta.width ) || undefined } height=${ ( item.meta && item.meta.height ) || undefined } />`
							: html`<${ FileType } item=${ item } />` }
					</div>
					${ item.missing
						? html`<p className="strata-media-note">${ __( 'This file was deleted after the last scan. Scan again to update the list.', 'strata-site-audit' ) }</p>`
						: ! src && item.full_url
							? html`<p className="strata-media-open"><a href=${ S.format.safeUrl( item.full_url ) } target="_blank" rel="noopener noreferrer">${ __( 'Open file', 'strata-site-audit' ) }</a></p>`
							: null }

					<h3>${ __( 'Details', 'strata-site-audit' ) }</h3>
					<dl className="strata-dl">${ facts.map( ( f ) => [ html`<dt key=${ f[ 0 ] + 't' }>${ f[ 0 ] }</dt>`, html`<dd key=${ f[ 0 ] + 'd' }>${ f[ 1 ] }</dd>` ] ) }</dl>

					${ image && ! item.missing
						? html`<h3>${ __( 'Alt text', 'strata-site-audit' ) }</h3><${ AltText } item=${ item } findings=${ ( issues.data && issues.data.items ) || [] } onChanged=${ onChanged } />`
						: null }

					<h3>${ __( 'Used on', 'strata-site-audit' ) }</h3>
					<${ Usages } id=${ item.id } version=${ version } emptyText=${ __( 'No use found.', 'strata-site-audit' ) } />
					${ unused
						? html`<p className="strata-media-note">${ __( '"Likely unused" means Strata found no use of this file in post content (images, links, media blocks, inline styles), featured images, WooCommerce product galleries and category images, Elementor data and page settings, ACF image, file and gallery fields, menus, widgets, the site icon, logo and header image, or custom CSS. It cannot see files used from theme or plugin code, another site or an email.', 'strata-site-audit' ) }</p>`
						: null }

					<h3>${ __( 'Issues', 'strata-site-audit' ) }</h3>
					<${ Issues } item=${ item } q=${ issues } onOpenFinding=${ onOpenFinding } onChanged=${ onChanged } />
					${ flags.includes( 'duplicate' )
						? html`<p className="strata-media-sub">${ __( 'Identical copies of this file are in the library.', 'strata-site-audit' ) } <a href=${ '#assets/media?filter=duplicates&q=' + encodeURIComponent( stem ) }>${ __( 'See the copies side by side', 'strata-site-audit' ) }</a></p>`
						: null }
					${ ! item.trash_available && item.trash_off_message && ( unused || flags.includes( 'duplicate' ) ) ? html`<p className="strata-media-note">${ item.trash_off_message }</p>` : null }
				</div>
				${ item.missing
					? null
					: html`<div className="strata-drawer-foot">
							${ src ? html`<a className="strata-btn" href=${ S.format.safeUrl( item.full_url ) } target="_blank" rel="noopener noreferrer">${ __( 'Open file', 'strata-site-audit' ) }</a>` : null }
							${ item.meta && item.meta.edit_url ? html`<a className="strata-btn is-quiet" href=${ S.format.safeUrl( item.meta.edit_url ) } target="_blank" rel="noopener noreferrer">${ __( 'Edit in the Media Library', 'strata-site-audit' ) }</a>` : null }
						</div>` }
			</aside>
		</div>`;
	}

	// Free: the merge is a Pro feature, so the group says so and shows how to do it by hand. With the trash on,
	// the copies go to the trash through Strata (with an Undo), never through "Delete permanently".
	function MergeByHand( { trash } ) {
		const url = S.boot.upgradeUrl;
		const label = html`${ trash ? __( 'Merge and trash copies', 'strata-site-audit' ) : __( 'Merge duplicates', 'strata-site-audit' ) }<${ S.components.Tag } tone="accent">${ __( 'Pro', 'strata-site-audit' ) }<//>`;
		return html`<div className="strata-dupe-free">
			${ url ? html`<a className="strata-dupe-pro" href=${ url }>${ label }</a>` : html`<span className="strata-dupe-pro">${ label }</span>` }
			<details className="strata-details">
				<summary><${ S.components.Icon } name="chevron-right" size="small" />${ __( 'How to do it by hand', 'strata-site-audit' ) }</summary>
				<div className="strata-details-body">
					<ol className="strata-dupe-steps">
						<li>${ __( 'Open each page that uses a copy and switch it to the kept file.', 'strata-site-audit' ) }</li>
						${ trash
							? html`<li>${ __( 'Scan Media again. Copies nothing uses then show as Unused: move each one to the trash from its preview, and Strata keeps an Undo in Activity.', 'strata-site-audit' ) }</li>`
							: null }
						<li>${ trash
							? __( 'Avoid "Delete permanently" in the Media Library: it cannot be undone.', 'strata-site-audit' )
							: __( '"Delete permanently" in the Media Library cannot be undone, so only use it on copies you are sure nothing needs.', 'strata-site-audit' ) }</li>
					</ol>
				</div>
			</details>
		</div>`;
	}

	function DuplicateGroups( { groups, trashAvailable, trashOff, onOpen, onChanged } ) {
		return html`<ul className="strata-dupe-list">
			${ groups.map( ( g ) => {
				const kept = g.items.find( ( i ) => i.is_keep ) || g.items[ 0 ];
				const copies = [ kept ].concat( g.items.filter( ( i ) => i !== kept ) );
				const extra = copies.slice( 1 ).filter( ( i ) => ! i.trashed && ! i.missing );
				return html`<li key=${ g.hash } className="strata-dupe-group">
					<div className="strata-dupe-head">
						<h2 className="strata-dupe-title">${ fileName( kept ) }</h2>
						<span className="strata-dupe-meta">${ S.format.count( copies.length, /* translators: %d: number of identical files. */ _n( '%d identical file', '%d identical files', copies.length, 'strata-site-audit' ) ) }${ kept.missing ? '' : ', ' + fileSize( kept.filesize ) + ' ' + __( 'each', 'strata-site-audit' ) }. ${ __( 'Strata keeps the most used copy.', 'strata-site-audit' ) }</span>
					</div>
					<ul className="strata-dupe-copies">
						${ copies.map(
							( c ) => html`<li key=${ c.id } className="strata-dupe-copy">
								<button type="button" className="strata-tile" onClick=${ () => onOpen( c ) }>
									<${ Thumb } item=${ c } />
									<span className="strata-tile-name" title=${ fileName( c ) }>${ fileName( c ) }</span>
									<span className="strata-tile-meta">${ uses( c.usage_count ) }</span>
									${ c === kept ? html`<span className="strata-media-flags"><${ S.components.Tag } tone="accent">${ __( 'Kept', 'strata-site-audit' ) }<//></span>` : c.trashed || c.missing ? html`<${ Flags } item=${ c } />` : null }
								</button>
							</li>`
						) }
					</ul>
					<div className="strata-dupe-action">
						${ g.finding_id && extra.length
							? html`<${ S.Slot } name="media.merge" group=${ g } keptName=${ fileName( kept ) } copies=${ extra.length } trash=${ trashAvailable } onChanged=${ onChanged } fallback=${ html`<${ MergeByHand } trash=${ trashAvailable } />` } />`
							: html`<p className="strata-media-sub is-muted">${ __( 'Nothing left to merge. Scan again to update this group.', 'strata-site-audit' ) }</p>` }
						${ ! trashAvailable && trashOff ? html`<p className="strata-media-note">${ trashOff }</p>` : null }
					</div>
				</li>`;
			} ) }
		</ul>`;
	}

	const EMPTY = {
		all: [ __( 'No media files', 'strata-site-audit' ), __( 'The last scan found no files in the Media Library.', 'strata-site-audit' ) ],
		unused: [ __( 'No unused files', 'strata-site-audit' ), __( 'Every file is used somewhere on the site.', 'strata-site-audit' ) ],
		duplicates: [ __( 'No duplicate files', 'strata-site-audit' ), __( 'No file in the library has an identical copy.', 'strata-site-audit' ) ],
		oversized: [ __( 'No oversized images', 'strata-site-audit' ), __( 'Every image is a sensible size for the web.', 'strata-site-audit' ) ],
		no_alt: [ __( 'Every image has alt text', 'strata-site-audit' ), __( 'Images that show on a page all describe themselves.', 'strata-site-audit' ) ],
	};

	function hashFor( filter, term ) {
		const qs = new URLSearchParams();
		if ( filter !== 'all' ) qs.set( 'filter', filter );
		if ( term ) qs.set( 'q', term );
		const s = qs.toString();
		return '#assets/media' + ( s ? '?' + s : '' );
	}

	// The Media sub-tab. Filter and search live in the address (#assets/media?filter=unused&q=logo).
	function MediaScreen( { params = {} } ) {
		const { Skeleton, ErrorBox, EmptyState, Pagination, Button, FindingDrawer } = S.components;
		const fromParams = () => ( FILTER_IDS.includes( params.filter ) ? params.filter : 'all' );
		const [ filter, setFilterRaw ] = useState( fromParams );
		const [ term, setTerm ] = useState( params.q || '' );
		const [ search, setSearch ] = useState( params.q || '' );
		const [ page, setPage ] = useState( 1 );
		const [ version, setVersion ] = useState( 0 );
		const [ openId, setOpenId ] = useState( null );
		const [ opened, setOpened ] = useState( null );
		const [ finding, setFinding ] = useState( null );
		const [ selected, setSelected ] = useState( {} );
		// Every file the filter and search match, when the bulk slot fetched it (`onSelectWhole`):
		// `{ whole: true, items }`, with `off` the ids unticked since. It clears whenever the page selection does.
		const [ wholeSet, setWholeSet ] = useState( null );
		const touched = useRef( false );

		// A new address from outside (a link, the back button) replaces the filters. The router hands over a
		// new params object on every hashchange, and only then: chips and search rewrite the address with
		// replaceState, which fires no hashchange, so a link back to the address the screen opened with
		// carries equal values and must still apply.
		useEffect( () => {
			setFilterRaw( fromParams() );
			setTerm( params.q || '' );
			setSearch( params.q || '' );
			setOpenId( null );
		}, [ params ] );
		useEffect( () => {
			if ( search === term ) return undefined;
			const t = setTimeout( () => {
				touched.current = true;
				setTerm( search );
			}, 250 );
			return () => clearTimeout( t );
		}, [ search ] );
		useEffect( () => {
			if ( ! touched.current ) return;
			const want = hashFor( filter, term );
			if ( window.location.hash !== want ) window.history.replaceState( null, '', want );
		}, [ filter, term ] );
		useEffect( () => {
			setPage( 1 );
			setSelected( {} );
			setWholeSet( null );
		}, [ filter, term ] );
		// A finished scan is a new list: the files reload (useApi) and the selection goes, as for a new page.
		const scanVersion = S.useScanVersion();
		useEffect( () => {
			setSelected( {} );
			setWholeSet( null );
		}, [ page, version, scanVersion ] );
		// While the slot says so (`onLock( true )`: a run of its bar goes), no box can change.
		const [ locked, setLocked ] = useState( false );

		const setFilter = ( f ) => {
			touched.current = true;
			setFilterRaw( f );
		};
		const groups = filter === 'duplicates';
		// Each answer says what it was asked for, so the bulk slot is told `current` only once the answer on
		// screen is the one for this filter, search and page.
		const requestKey = JSON.stringify( [ filter, term, page ] );
		const q = S.useApi(
			() => api.getPaged( '/inventory/media', { filter: filter === 'all' ? '' : filter, search: term, page, per_page: groups ? GROUPS_PER_PAGE : PER_PAGE } ).then( ( r ) => ( { ...r, filter, term, key: requestKey } ) ),
			[ filter, term, page, version ]
		);
		// Right after a filter change the previous answer is still in hand until the new one arrives, and the
		// Duplicates answer (groups) has another shape than a file list: only an answer for this filter is used.
		const answer = q.data && q.data.filter === filter ? q.data : null;
		// Fewer files after a fix can leave this page past the last one: step back to it, and show the list as
		// loading meanwhile, never "nothing here" for a filter that still has files.
		const past = !! answer && page > 1 && page > answer.pages;
		useEffect( () => {
			if ( past ) setPage( Math.max( 1, answer.pages ) );
		}, [ past ] );
		const data = past ? null : answer;
		// Every chip count in one request.
		const counts = S.useApi( () => api.get( '/inventory/media/counts' ), [ version ] );
		const changed = () => {
			window.dispatchEvent( new Event( 'strata:changed' ) );
			setVersion( ( v ) => v + 1 );
		};

		const body = data ? data.items : null;
		const items = groups ? ( body && Array.isArray( body.groups ) ? body.groups : [] ) : Array.isArray( body ) ? body : [];
		const all = groups ? items.reduce( ( a, g ) => a.concat( g.items ), [] ) : items;
		// The drawer shows the file as it is now: from the list, or, once a fix took it off this filter
		// (alt text added on No alt text), from a search for its own name.
		const listed = openId ? all.find( ( i ) => i.id === openId ) : null;
		const own = S.useApi(
			() => ( openId && ! listed && opened ? api.getPaged( '/inventory/media', { search: fileName( opened ), per_page: 100 } ) : Promise.resolve( null ) ),
			[ openId, version, !! listed ]
		);
		const found = own.data && Array.isArray( own.data.items ) ? own.data.items.find( ( i ) => i.id === openId ) : null;
		const current = openId ? listed || found || ( opened && opened.id === openId ? opened : null ) : null;
		const open = ( item ) => {
			setOpened( item );
			setOpenId( item.id );
		};

		// Pro picks unused files on the Unused filter and trashes them together.
		// Pro also picks large images on the Oversized filter and resizes them together.
		const bulkSlot = filter === 'oversized' ? 'media.bulk.oversized' : 'media.bulk';
		const bulk = ( filter === 'unused' || filter === 'oversized' ) && S.hasSlot( bulkSlot );
		// Without Pro, an Unused list of more than one page says once, where the bar would be, what Pro would do there:
		// only where Pro could (the site's media trash takes files, as each file on screen says). It follows the answer
		// on screen, which stays while a new search or page loads, so it never moves the grid on its own.
		const proNote = filter === 'unused' && ! S.hasSlot( 'media.bulk' ) && !! data && data.filter === filter && data.pages > 1 && items.some( ( i ) => i.trash_available );
		const pickable = bulk
			? items.filter( ( i ) => ! i.trashed && ! i.missing && ( filter === 'oversized' ? ( i.finding_ids || {} )[ 'oversized-image' ] : i.trash_available && ( i.finding_ids || {} )[ 'unused-media' ] ) )
			: [];
		// Only files still listed and still pickable: one trashed or gone since it was ticked is never sent.
		const picked = pickable.filter( ( i ) => selected[ i.id ] );
		// A held file this page shows as no longer pickable (trashed, missing, its finding gone) leaves the set.
		const gone = new Set( items.filter( ( i ) => ! pickable.includes( i ) ).map( ( i ) => i.id ) );
		const held = wholeSet ? wholeSet.items.filter( ( i ) => ! wholeSet.off[ i.id ] && ! gone.has( i.id ) ) : [];
		const heldIds = new Set( held.map( ( i ) => i.id ) );
		// The page box tells the truth about the page: checked when every pickable file of it is ticked (held, for a
		// whole set), mixed when some are, clear when none are.
		const onPage = pickable.filter( ( i ) => ( wholeSet ? heldIds.has( i.id ) : !! selected[ i.id ] ) ).length;
		const allPicked = pickable.length > 0 && onPage === pickable.length;
		const somePicked = onPage > 0 && ! allPicked;
		// Whether a file can be ticked while a whole set is held: only files the set holds (unticked ones included).
		const inSet = ( item ) => !! wholeSet && wholeSet.items.some( ( x ) => x.id === item.id );
		// With a whole set held, a file unticked leaves it and stays out until ticked again; the set stays whole.
		// A file the set does not hold cannot join it.
		const select = ( item, on ) => {
			if ( wholeSet ) {
				setWholeSet( ( cur ) => {
					if ( ! cur || ! cur.items.some( ( x ) => x.id === item.id ) ) return cur;
					const off = { ...cur.off };
					if ( on ) delete off[ item.id ];
					else off[ item.id ] = true;
					return { ...cur, off };
				} );
				return;
			}
			setSelected( ( cur ) => {
				const next = { ...cur };
				if ( on ) next[ item.id ] = item;
				else delete next[ item.id ];
				return next;
			} );
		};
		// The selection belongs to the filter, search, page and version: a setter handed out under other ones (an ids
		// request still on its way when the search changed) is ignored. Taking or dropping a whole set also drops the
		// page's own ticks.
		const selectionKey = JSON.stringify( [ filter, term, page, version, scanVersion ] );
		// Each change of key is a new generation, so a filter changed and changed back still turns a late call away.
		const selection = useRef( { key: selectionKey, gen: 0 } );
		if ( selection.current.key !== selectionKey ) selection.current = { key: selectionKey, gen: selection.current.gen + 1 };
		const selectWhole = ( ( gen ) => ( list ) => {
			if ( selection.current.gen !== gen ) return;
			setSelected( {} );
			setWholeSet( list ? { whole: true, items: list, off: {} } : null );
		} )( selection.current.gen );
		// The same object while its content is unchanged, so the slot can use it in effect dependencies.
		const paramsRef = useRef( null );
		if ( ! paramsRef.current || paramsRef.current.filter !== filter || paramsRef.current.search !== term ) paramsRef.current = { filter, search: term };
		const listParams = paramsRef.current;
		// What the bulk slot gets. `selected`: what a bulk run acts on, the page's ticked files, or while a whole set
		// is held (`whole`) the items `onSelectWhole( items )` handed over, in their ids-route shape, minus files
		// unticked since and files this page shows as no longer pickable. Files the set holds can be unticked and
		// ticked again; a file it does not hold cannot be ticked meanwhile (its box is disabled).
		// `onSelectWhole( items | null )` works only while the filter, search and page are the ones it was rendered
		// with, unchanged since.
		// `listParams`: what GET /inventory/media is sent, page and per_page aside. `current`: the files shown are
		// the answer for this filter, search and page, and no reload is landing. Also `total`, `pages`, `page` and `onChanged`.
		// `onLock( bool )`: the slot says when the selection must not change (a run of its bar goes) and when it may again.
		// `outside`: how many files of this page a held set does not hold (their boxes are off).

		const empty = EMPTY[ filter ];
		let content;
		if ( ! data && ! q.error ) {
			content = groups ? html`<${ Skeleton } rows=${ 3 } />` : html`<${ GridSkeleton } />`;
		} else if ( q.error ) {
			content = html`<div className="strata-panel-error"><${ ErrorBox } error=${ q.error } onRetry=${ q.reload } /></div>`;
		} else if ( ! items.length ) {
			content = term
				? html`<${ EmptyState }
						level=${ 2 }
						title=${ __( 'No files match that search', 'strata-site-audit' ) }
						action=${ html`<${ Button } size="small" onClick=${ () => setSearch( '' ) }>${ __( 'Clear search', 'strata-site-audit' ) }<//>` }
					>${ __( 'Search looks at file names and titles.', 'strata-site-audit' ) }<//>`
				: html`<${ EmptyState } level=${ 2 } title=${ empty[ 0 ] }>${ empty[ 1 ] }<//>`;
		} else if ( groups ) {
			content = html`<${ DuplicateGroups } groups=${ items } trashAvailable=${ body.trash_available !== false } trashOff=${ body.trash_off_message } onOpen=${ open } onChanged=${ changed } />`;
		} else {
			content = html`<ul className="strata-media-grid">
				${ items.map( ( i ) => html`<${ Tile } key=${ i.id } item=${ i } onOpen=${ open } selectable=${ pickable.includes( i ) } selectDisabled=${ locked || ( !! wholeSet && ! inSet( i ) ) } selectOutside=${ !! wholeSet && ! inSet( i ) } selected=${ wholeSet ? heldIds.has( i.id ) : !! selected[ i.id ] } onSelect=${ select } />` ) }
			</ul>`;
		}

		return html`<div className="strata-media">
			<div className="strata-media-bar">
				<div className="strata-chips" role="group" aria-label=${ __( 'Show files', 'strata-site-audit' ) }>
					${ FILTERS.map( ( f ) => {
						const n = counts.data && counts.data.counts ? counts.data.counts[ f.value ] : null;
						// The name reads "Unused, 2": the visible number alone would run into the label.
						return html`<button
							key=${ f.value }
							type="button"
							aria-pressed=${ filter === f.value }
							aria-label=${ typeof n === 'number' ? sprintf( /* translators: 1: filter name, 2: number of files. */ __( '%1$s, %2$s', 'strata-site-audit' ), f.label, S.format.number( n ) ) : undefined }
							onClick=${ () => setFilter( f.value ) }
						>
							${ f.label }${ typeof n === 'number' ? html`<b aria-hidden="true">${ S.format.number( n ) }</b>` : null }
						</button>`;
					} ) }
				</div>
				<label className="screen-reader-text" htmlFor="strata-media-search">${ __( 'Search files', 'strata-site-audit' ) }</label>
				<input id="strata-media-search" className="strata-input strata-search strata-media-search" type="search" placeholder=${ __( 'Search by file name', 'strata-site-audit' ) } value=${ search } onInput=${ ( e ) => setSearch( e.target.value ) } />
			</div>
			<div className=${ S.cx( 'strata-panel', 'strata-media-panel', groups && 'is-groups' ) }>
				${ bulk && pickable.length
					? html`<div className=${ S.cx( 'strata-bulkbar', ( wholeSet ? held : picked ).length && 'is-active' ) }>
							<label className="strata-bulkbar-all">
								<input
									type="checkbox"
									disabled=${ locked }
									checked=${ allPicked }
									ref=${ ( node ) => {
										if ( node ) node.indeterminate = somePicked;
									} }
									onChange=${ ( e ) => {
										// Unticking it lets go of everything, a whole set included.
										const next = {};
										if ( ! wholeSet && e.target.checked ) pickable.forEach( ( i ) => ( next[ i.id ] = i ) );
										setWholeSet( null );
										setSelected( next );
									} }
								/>
								${ __( 'Select all on this page', 'strata-site-audit' ) }
							</label>
							<${ S.Slot }
								name=${ bulkSlot }
								selected=${ wholeSet ? held : picked }
								whole=${ !! wholeSet }
								total=${ data ? data.total : 0 }
								pages=${ data ? data.pages : 0 }
								page=${ page }
								listParams=${ listParams }
								current=${ !! data && data.key === requestKey && ! q.loading }
								onSelectWhole=${ selectWhole }
								onChanged=${ () => {
									setSelected( {} );
									setWholeSet( null );
									changed();
								} }
								onLock=${ setLocked }
								outside=${ wholeSet ? pickable.filter( ( i ) => ! inSet( i ) ).length : 0 }
							/>
						</div>`
					: null }
				${ proNote ? html`<${ S.components.BulkProNote }>${ __( 'Strata Pro can move unused files to the trash in one batch, with one Undo.', 'strata-site-audit' ) }<//>` : null }
				${ content }
				${ data ? html`<${ Pagination } page=${ page } pages=${ data.pages } total=${ data.total } onChange=${ setPage } />` : null }
			</div>
			${ current
				? html`<${ MediaDrawer }
						key=${ current.id }
						item=${ current }
						version=${ version }
						onClose=${ () => setOpenId( null ) }
						onChanged=${ changed }
						onOpenFinding=${ ( f, fix ) => {
							setOpenId( null );
							setFinding( { finding: f, fix: !! fix } );
						} }
					/>`
				: null }
			${ finding ? html`<${ FindingDrawer } finding=${ finding.finding } startFix=${ finding.fix } onClose=${ () => setFinding( null ) } onChanged=${ changed } />` : null }
		</div>`;
	}

	// Assets > Trash. The one permanent delete in Strata: only files already in the trash, always after a question
	// that names what goes, 10 files per request, and the server checks each file again and keeps any in use.
	const TRASH_PER_PAGE = 48;
	const DELETE_PER_REQUEST = 10;
	const NAMES_SHOWN = 8;

	// Where Strata looks for uses of the files a delete asks about, from the server (UseChecks): the same
	// check the delete runs on each file before it goes.
	function TrashChecks( { ids } ) {
		const key = ids.slice( 0, 25 ).join( ',' );
		const q = S.useApi( () => api.get( '/media/checks', { ids: key } ), [ key ] );
		if ( q.loading && ! q.data ) return html`<${ S.components.Skeleton } rows=${ 3 } />`;
		if ( q.error || ! q.data ) return html`<p className="strata-places-error" role="alert">${ __( 'Strata could not load the list of places it checks. It still checks each file before it deletes it.', 'strata-site-audit' ) }</p>`;
		return html`<${ S.components.WhereChecked } checks=${ { ...q.data, capped: q.data.capped || ids.length > q.data.files } } />`;
	}

	function TrashScreen() {
		const { ErrorBox, EmptyState, Pagination, Button } = S.components;
		const [ page, setPage ] = useState( 1 );
		const [ version, setVersion ] = useState( 0 );
		const [ selected, setSelected ] = useState( {} );
		// What the question asks about: { ids, names, all }. Null while no question is open.
		const [ asking, setAsking ] = useState( null );
		const [ busy, setBusy ] = useState( false );
		// Files done so far while a delete runs, for the progress line, and whether Stop was pressed.
		const [ progress, setProgress ] = useState( 0 );
		const stop = useRef( false );
		const ask = useRef( null );
		const panel = useRef( null );
		const delButton = useRef( null );
		const allButton = useRef( null );
		// Where focus goes when the question closes: the button that opened it (drawn again in the bar), or the
		// panel after a delete.
		const back = useRef( null );
		const q = S.useApi( () => api.getPaged( '/media/trash', { page, per_page: TRASH_PER_PAGE } ), [ page, version ] );
		useEffect( () => setSelected( {} ), [ page, version ] );
		// Fewer files after a delete can leave this page empty: step back to the last one.
		useEffect( () => {
			if ( q.data && page > 1 && page > q.data.pages ) setPage( q.data.pages );
		}, [ q.data, page ] );
		// The question takes focus, so a keyboard or screen reader user hears it.
		useEffect( () => {
			if ( asking && ask.current ) ask.current.focus();
			if ( ! asking && back.current ) {
				const to = ( back.current.current && back.current.current.isConnected ? back.current : panel ).current;
				back.current = null;
				if ( to ) to.focus();
			}
		}, [ asking ] );
		const open = ( question ) => {
			back.current = delButton;
			setAsking( question );
		};
		const close = () => setAsking( null );

		const items = ( q.data && q.data.items ) || [];
		const total = q.data ? q.data.total : 0;
		const picked = items.filter( ( i ) => selected[ i.id ] );
		const allPicked = items.length > 0 && picked.length === items.length;
		// While a new page loads the old tiles are still shown: they cannot be picked, as files there may be gone.
		const picking = ! asking && ! busy && ! q.loading;
		const select = ( item, on ) =>
			setSelected( ( cur ) => {
				const next = { ...cur };
				if ( on ) next[ item.id ] = true;
				else delete next[ item.id ];
				return next;
			} );

		const askSelected = () => open( { ids: picked.map( ( i ) => i.id ), names: picked.map( fileName ), all: false } );
		// Empty trash asks about the files in the trash now, and only those are deleted, never one trashed later.
		const askAll = async () => {
			setBusy( true );
			try {
				const r = await api.get( '/media/trash/ids' );
				const ids = ( r && r.ids ) || [];
				const listed = items.filter( ( i ) => ids.includes( i.id ) );
				back.current = allButton;
				setAsking( { ids, names: listed.length === ids.length ? listed.map( fileName ) : [], all: true } );
			} catch ( e ) {
				S.toast( e.message, { error: true } );
			}
			setBusy( false );
		};

		const run = async () => {
			const ids = asking.ids;
			const done = { deleted: 0, in_use: 0, skipped: 0, failed: 0 };
			// Each file kept or not deleted, named with why: "logo.png: Kept: it is in use on About us (content)."
			const reasons = [];
			let error = null;
			stop.current = false;
			setProgress( 0 );
			setBusy( true );
			for ( let i = 0; i < ids.length && ! stop.current; i += DELETE_PER_REQUEST ) {
				setProgress( i );
				try {
					const r = await api.post( '/media/trash/delete', { ids: ids.slice( i, i + DELETE_PER_REQUEST ) } );
					Object.keys( done ).forEach( ( k ) => ( done[ k ] += ( r[ k ] || [] ).length ) );
					( r.reasons || [] ).forEach( ( x ) => reasons.push( sprintf( /* translators: 1: file name, 2: why it was kept. */ __( '%1$s: %2$s', 'strata-site-audit' ), x.name, x.message ) ) );
				} catch ( e ) {
					error = e.message;
					break;
				}
			}
			const parts = [];
			/* translators: %d: number of files. */
			parts.push( count( done.deleted, _n( '%d file deleted permanently.', '%d files deleted permanently.', done.deleted, 'strata-site-audit' ) ) );
			/* translators: %d: number of files. */
			if ( done.in_use ) parts.push( count( done.in_use, _n( '%d kept because something uses it.', '%d kept because something uses them.', done.in_use, 'strata-site-audit' ) ) );
			/* translators: %d: number of files. */
			if ( done.skipped ) parts.push( count( done.skipped, _n( '%d was no longer in the trash.', '%d were no longer in the trash.', done.skipped, 'strata-site-audit' ) ) );
			/* translators: %d: number of files. */
			if ( done.failed ) parts.push( count( done.failed, _n( '%d could not be deleted.', '%d could not be deleted.', done.failed, 'strata-site-audit' ) ) );
			const unsent = ids.length - Object.keys( done ).reduce( ( a, k ) => a + done[ k ], 0 );
			/* translators: %d: number of files. */
			if ( stop.current && ! error && unsent > 0 ) parts.push( count( unsent, _n( 'Stopped: %d file was left in the trash.', 'Stopped: %d files were left in the trash.', unsent, 'strata-site-audit' ) ) );
			if ( error ) parts.push( error );
			const more = reasons.length - NAMES_SHOWN;
			const details = reasons.slice( 0, NAMES_SHOWN ).concat( more > 0 ? [ count( more, /* translators: %d: number of files not listed. */ _n( 'and %d more', 'and %d more', more, 'strata-site-audit' ) ) ] : [] );
			S.toast( parts.join( ' ' ), { error: !! error || done.failed > 0, details: details.length ? details : undefined, timeout: details.length ? 20000 : undefined } );
			setBusy( false );
			// The buttons may be gone with the files: focus goes to the panel.
			back.current = panel;
			setAsking( null );
			window.dispatchEvent( new Event( 'strata:changed' ) );
			setVersion( ( v ) => v + 1 );
		};

		let question = null;
		if ( asking ) {
			const n = asking.ids.length;
			const more = asking.names.length - NAMES_SHOWN;
			const onKeyDown = ( e ) => {
				if ( e.key === 'Escape' && ! busy ) {
					e.stopPropagation();
					close();
				}
			};
			question = html`<div className="strata-trash-confirm strata-trash-empty" ref=${ ask } tabIndex="-1" role="group" aria-labelledby="strata-trash-ask" onKeyDown=${ onKeyDown }>
				<p className="strata-trash-ask" id="strata-trash-ask">${ asking.all
					? count( n, /* translators: %d: number of files. */ _n( 'Delete the %d file in the trash permanently?', 'Delete all %d files in the trash permanently?', n, 'strata-site-audit' ) )
					: count( n, /* translators: %d: number of files. */ _n( 'Delete %d file permanently?', 'Delete %d files permanently?', n, 'strata-site-audit' ) ) }</p>
				${ asking.names.length
					? html`<ul className="strata-trash-names">
							${ asking.names.slice( 0, NAMES_SHOWN ).map( ( name, i ) => html`<li key=${ i }>${ name }</li>` ) }
							${ more > 0 ? html`<li className="is-muted">${ count( more, /* translators: %d: number of files not listed. */ _n( 'and %d more', 'and %d more', more, 'strata-site-audit' ) ) }</li>` : null }
						</ul>`
					: null }
				<p>${ __( 'This cannot be undone. Each file and every size of it is removed from the server, and Activity cannot bring it back.', 'strata-site-audit' ) }</p>
				<p>${ __( 'Strata checks each file again first and keeps any that a page, a setting or builder data still uses.', 'strata-site-audit' ) }</p>
				${ n ? html`<${ TrashChecks } ids=${ asking.ids } />` : null }
				<div className="strata-step-actions">
					<${ Button } variant="primary" size="small" disabled=${ busy } onClick=${ run }>${ count( n, /* translators: %d: number of files. */ _n( 'Delete %d file permanently', 'Delete %d files permanently', n, 'strata-site-audit' ) ) }<//>
					${ busy
						? html`<${ Button } variant="quiet" size="small" onClick=${ () => ( stop.current = true ) }>${ __( 'Stop', 'strata-site-audit' ) }<//>`
						: html`<${ Button } variant="quiet" size="small" onClick=${ close }>${ __( 'Cancel', 'strata-site-audit' ) }<//>` }
				</div>
				<p className="strata-trash-progress" aria-live="polite">${ busy && n > DELETE_PER_REQUEST
					? sprintf( /* translators: 1: files done so far, 2: files in all. */ __( 'Deleting: %1$s of %2$s files done.', 'strata-site-audit' ), S.format.number( progress ), S.format.number( n ) )
					: '' }</p>
			</div>`;
		}

		let content;
		if ( q.loading && ! q.data ) {
			content = html`<${ GridSkeleton } />`;
		} else if ( q.error ) {
			content = html`<div className="strata-panel-error"><${ ErrorBox } error=${ q.error } onRetry=${ q.reload } /></div>`;
		} else if ( ! items.length ) {
			content = html`<${ EmptyState } level=${ 2 } title=${ __( 'The trash is empty', 'strata-site-audit' ) }>${ __( 'Files moved to the trash from Strata or anywhere else show here.', 'strata-site-audit' ) }<//>`;
		} else {
			content = html`<ul className="strata-media-grid">
				${ items.map(
					( i ) => html`<${ Tile }
						key=${ i.id }
						item=${ i }
						note=${ i.trashed_at ? sprintf( /* translators: %s: when, such as "2 days ago". */ __( 'Trashed %s', 'strata-site-audit' ), S.format.relative( i.trashed_at ) ) : '' }
						onOpen=${ () => picking && select( i, ! selected[ i.id ] ) }
						selectable=${ picking }
						selected=${ !! selected[ i.id ] }
						onSelect=${ select }
					/>`
				) }
			</ul>`;
		}

		return html`<div className="strata-media strata-trash">
			<div className="strata-panel strata-media-panel" ref=${ panel } tabIndex="-1">
				${ items.length
					? html`<div className=${ S.cx( 'strata-bulkbar', ( picked.length || asking ) && 'is-active' ) }>
							${ asking
								? question
								: html`<${ el.Fragment }>
										<label className="strata-bulkbar-all">
											<input
												type="checkbox"
												checked=${ allPicked }
												disabled=${ ! picking }
												ref=${ ( node ) => {
													if ( node ) node.indeterminate = picked.length > 0 && ! allPicked;
												} }
												onChange=${ ( e ) => {
													const next = {};
													if ( e.target.checked ) items.forEach( ( i ) => ( next[ i.id ] = true ) );
													setSelected( next );
												} }
											/>
											${ __( 'Select all on this page', 'strata-site-audit' ) }
										</label>
										<div className="strata-bulk">
											${ picked.length
												? html`<span className="strata-bulk-count">${ count( picked.length, /* translators: %d: number of selected files. */ _n( '%d selected', '%d selected', picked.length, 'strata-site-audit' ) ) }</span>
														<${ Button } ref=${ delButton } size="small" disabled=${ busy } onClick=${ askSelected }>${ __( 'Delete permanently', 'strata-site-audit' ) }<//>`
												: null }
											<${ Button } ref=${ allButton } size="small" disabled=${ busy } onClick=${ askAll }>${ count( total, /* translators: %d: number of files in the trash. */ _n( 'Empty trash (%d file)', 'Empty trash (%d files)', total, 'strata-site-audit' ) ) }<//>
										</div>
									<//>` }
						</div>`
					: null }
				${ content }
				${ q.data && ! asking && ! busy ? html`<${ Pagination } page=${ page } pages=${ q.data.pages } total=${ q.data.total } onChange=${ setPage } />` : null }
			</div>
		</div>`;
	}

	function count( n, format ) {
		return S.format.count( n, format );
	}

	Object.assign( S.components, { MediaScreen, TrashScreen, AssetUsages: Usages, MediaChecks: TrashChecks } );
} )();
