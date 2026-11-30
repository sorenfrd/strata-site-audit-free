/**
 * Assets (was Inventory): Media first, then every builder asset, each a sub-route, and where each is used.
 */
( function () {
	'use strict';

	const S = window.Strata;
	const { html, el, api, __, sprintf } = S;
	const { useState, useEffect, useRef } = el;

	// Media first: it is what people open most. Each sub-tab is its own address (#assets/<sub>).
	const SUBS = [
		{ sub: 'media', label: __( 'Media', 'strata-site-audit' ) },
		{ sub: 'trash', label: __( 'Trash', 'strata-site-audit' ) },
		{ sub: 'widgets', kind: 'widget_type', label: __( 'Widgets', 'strata-site-audit' ) },
		{ sub: 'templates', kind: 'template', label: __( 'Templates', 'strata-site-audit' ) },
		{ sub: 'popups', kind: 'popup', label: __( 'Popups', 'strata-site-audit' ) },
		{ sub: 'colors', kind: 'global_color', label: __( 'Global colors', 'strata-site-audit' ) },
		{ sub: 'fonts', kind: 'global_font', label: __( 'Global fonts', 'strata-site-audit' ) },
		{ sub: 'html', kind: 'custom_html', label: __( 'Custom HTML', 'strata-site-audit' ) },
		{ sub: 'blocks', kind: 'block', label: __( 'Blocks', 'strata-site-audit' ) },
		{ sub: 'patterns', kind: 'reusable_block', label: __( 'Synced patterns', 'strata-site-audit' ) },
	];

	function detail( kind, a ) {
		const m = a.meta || {};
		if ( kind === 'global_color' ) return html`<span><span className="strata-swatch" style=${ { background: m.value } }></span><code>${ m.value }</code></span>`;
		if ( kind === 'global_font' ) return m.value;
		if ( kind === 'template' || kind === 'popup' ) return m.template_type;
		if ( kind === 'custom_html' ) return html`<code>${ ( m.preview || '' ).slice( 0, 80 ) }</code>`;
		if ( kind === 'widget_type' || kind === 'block' ) return { elementor: 'Elementor', gutenberg: __( 'Block editor', 'strata-site-audit' ) }[ a.source ] || a.source;
		return m.status || '';
	}

	// The one action each kind of row offers, always behind a dialog that names the item and where it is used.
	const ACTIONS = {
		widget_type: { type: 'remove-widget', label: __( 'Remove from all pages', 'strata-site-audit' ) },
		template: { type: 'trash-template', label: __( 'Move to trash', 'strata-site-audit' ) },
		popup: { type: 'trash-template', label: __( 'Move to trash', 'strata-site-audit' ) },
		global_color: { type: 'remove-global', label: __( 'Remove', 'strata-site-audit' ) },
		global_font: { type: 'remove-global', label: __( 'Remove', 'strata-site-audit' ) },
		custom_html: { type: 'remove-element', label: __( 'Remove this widget', 'strata-site-audit' ) },
		block: { type: 'remove-block', label: __( 'Remove from all posts', 'strata-site-audit' ) },
		reusable_block: { type: 'trash-template', label: __( 'Move to trash', 'strata-site-audit' ) },
	};

	// The generic layout types that structure whole pages: removing one from every page is never an audit fix,
	// so the server refuses and the row offers nothing (ElementorData::LAYOUT, BlockMarkup::LAYOUT). Other
	// types that hold content (a slider, tabs) are offered: the dialog counts what goes with them and asks.
	const LAYOUT = {
		widget_type: [ 'section', 'column', 'container', 'inner-section', 'e-div-block', 'e-flexbox' ],
		block: [ 'core/group', 'core/columns', 'core/column', 'core/row', 'core/stack', 'core/cover', 'core/template-part', 'core/post-content', 'core/query', 'core/post-template' ],
	};

	function isLayout( kind, a ) {
		const name = String( a.label || '' ).trim().toLowerCase();
		const full = kind === 'block' && name.indexOf( '/' ) === -1 ? 'core/' + name : name;
		return ( LAYOUT[ kind ] || [] ).indexOf( full ) !== -1;
	}

	function actionFor( kind, a ) {
		const act = ACTIONS[ kind ];
		if ( ! act ) return null;
		if ( kind === 'widget_type' && a.source !== 'elementor' ) return null;
		if ( isLayout( kind, a ) ) return null;
		// Elementor needs its system colors and fonts.
		if ( ( kind === 'global_color' || kind === 'global_font' ) && ( a.meta || {} ).group === 'system' ) return null;
		return act;
	}

	function AssetTable( { kind } ) {
		const { Skeleton, EmptyState, ErrorBox, Pagination, Tag, Button } = S.components;
		const [ search, setSearch ] = useState( '' );
		const [ term, setTerm ] = useState( '' );
		const [ openId, setOpenId ] = useState( null );
		const [ unusedOnly, setUnusedOnly ] = useState( false );
		const [ acting, setActing ] = useState( null );
		// A page number belongs to the filters it was picked under: a new kind, search or Unused only asks for
		// page 1 in the same request.
		const filterKey = JSON.stringify( [ kind, term, unusedOnly ] );
		const [ paged, setPaged ] = useState( { key: filterKey, page: 1 } );
		const page = paged.key === filterKey ? paged.page : 1;
		const setPage = ( p ) => setPaged( { key: filterKey, page: p } );
		useEffect( () => {
			const t = setTimeout( () => setTerm( search ), 250 );
			return () => clearTimeout( t );
		}, [ search ] );
		useEffect( () => setOpenId( null ), [ filterKey ] );
		const q = S.useApi( () => api.getPaged( '/inventory/' + kind, { page, per_page: 50, search: term, unused: unusedOnly ? 1 : '' } ), [ kind, page, term, unusedOnly ] );
		const items = ( q.data && q.data.items ) || [];
		const tracksUse = kind !== 'custom_html';
		return html`<div className="strata-panel">
			<div className="strata-filters">
				${ tracksUse
					? html`<label className="is-muted"><input type="checkbox" checked=${ unusedOnly } onChange=${ ( e ) => setUnusedOnly( e.target.checked ) } /> ${ __( 'Unused only', 'strata-site-audit' ) }</label>`
					: null }
				<span className="strata-spacer"></span>
				<label className="screen-reader-text" htmlFor="strata-inv-search">${ __( 'Search', 'strata-site-audit' ) }</label>
				<input id="strata-inv-search" className="strata-input strata-search" type="search" placeholder=${ __( 'Search by name', 'strata-site-audit' ) } value=${ search } onInput=${ ( e ) => setSearch( e.target.value ) } />
			</div>
			${ q.loading && ! q.data
				? html`<${ Skeleton } rows=${ 6 } />`
				: q.error
					? html`<div className="strata-panel-error"><${ ErrorBox } error=${ q.error } onRetry=${ q.reload } /></div>`
				: items.length
					? html`<div className="strata-table-wrap"><table className="strata-table">
							<thead><tr>
								<th>${ __( 'Name', 'strata-site-audit' ) }</th>
								<th>${ __( 'Details', 'strata-site-audit' ) }</th>
								${ tracksUse ? html`<th className="is-num">${ __( 'Used on', 'strata-site-audit' ) }</th>` : null }
								<th><span className="screen-reader-text">${ __( 'Actions', 'strata-site-audit' ) }</span></th>
							</tr></thead>
							<tbody>
								${ items.map( ( a ) => {
									const isOpen = openId === a.id;
									const act = actionFor( kind, a );
									return [
										html`<tr key=${ a.id } className="is-clickable" onClick=${ () => setOpenId( isOpen ? null : a.id ) }>
											<td><button type="button" className="strata-disclose strata-cell-btn" aria-expanded=${ isOpen } onClick=${ ( e ) => {
												e.stopPropagation();
												setOpenId( isOpen ? null : a.id );
											} }><${ S.components.Icon } name="chevron-right" size="small" /><span className="strata-cell-name">${ a.label }</span></button></td>
											<td className="is-muted">${ detail( kind, a ) }</td>
											${ tracksUse ? html`<td className="is-num">${ a.usage_count ? S.format.number( a.usage_count ) : html`<${ Tag } tone="off">${ __( 'Unused', 'strata-site-audit' ) }<//>` }</td>` : null }
											<td className="strata-row-actions">${ act
												? html`<${ Button } size="small" aria-label=${ sprintf( /* translators: 1: action, such as Remove from all pages, 2: name of the item. */ __( '%1$s: %2$s', 'strata-site-audit' ), act.label, a.label ) } onClick=${ ( e ) => {
														e.stopPropagation();
														setActing( { asset: a, type: act.type } );
													} }>${ act.label }<//>`
												: null }</td>
										</tr>`,
										isOpen ? html`<tr key=${ a.id + 'u' } className="strata-subrow"><td colSpan=${ tracksUse ? 4 : 3 }><${ S.components.AssetUsages } id=${ a.id } /></td></tr>` : null,
									];
								} ) }
							</tbody>
						</table></div>`
					: html`<${ EmptyState } title=${ __( 'Nothing here', 'strata-site-audit' ) }>${ term ? __( 'No names match that search.', 'strata-site-audit' ) : __( 'The site has none of these.', 'strata-site-audit' ) }<//>` }
			${ q.data ? html`<${ Pagination } page=${ page } pages=${ q.data.pages } total=${ q.data.total } onChange=${ setPage } />` : null }
			${ acting
				? html`<${ S.components.AssetFixDialog } asset=${ acting.asset } type=${ acting.type } onDone=${ () => setActing( null ) } onCancel=${ () => setActing( null ) } onChanged=${ q.reload } />`
				: null }
		</div>`;
	}

	function AssetsScreen( { sub, params } ) {
		const { FindingsTable, NoScanYet, MediaScreen, TrashScreen, StaleNote } = S.components;
		const has = S.useHasScan();
		const current = SUBS.find( ( x ) => x.sub === sub ) || SUBS[ 0 ];
		const media = current.sub === 'media';
		// The trash is read live from WordPress, so it needs no scan.
		const trash = current.sub === 'trash';
		const subnav = useRef( null );
		S.components.useScrollHint( subnav, current.sub );
		return html`<${ el.Fragment }>
			<nav className="strata-subnav" ref=${ subnav } aria-label=${ __( 'Asset types', 'strata-site-audit' ) }>
				${ SUBS.map( ( x ) => html`<a key=${ x.sub } href=${ '#assets/' + x.sub } aria-current=${ x === current ? 'page' : undefined }>${ x.label }</a>` ) }
			</nav>
			${ trash
				? html`<section>
						<div className="strata-screen-head">
							<div>
								<h1 className="strata-title">${ current.label }</h1>
								<p className="strata-lede">${ __( 'Media files in the WordPress trash. WordPress deletes them for good on its own after a set number of days. Delete them sooner here, knowing it cannot be undone.', 'strata-site-audit' ) }</p>
							</div>
						</div>
						<div className="strata-section"><${ TrashScreen } /></div>
					</section>`
				: has.loaded && ! has.has
				? html`<${ NoScanYet } />`
				: html`<section>
						<div className="strata-screen-head">
							<div>
								<h1 className="strata-title">${ current.label }</h1>
								<p className="strata-lede">${ media
									? __( 'Every file in the Media Library. Select a file to preview it and see where it is used.', 'strata-site-audit' )
									: __( 'Everything your page builders use, and every page that uses it. Select a row to see where.', 'strata-site-audit' ) }</p>
							</div>
						</div>
						<${ StaleNote } scanner=${ media ? 'media' : 'builder-inventory' } />
						${ media
							? html`<div className="strata-section"><${ MediaScreen } params=${ params } /></div>`
							: html`<div className="strata-section">
										${ current.kind === 'widget_type' ? html`<${ S.Slot } name="inventory.widgets" />` : null }
										<${ AssetTable } key=${ current.kind } kind=${ current.kind } />
									</div>
									<div className="strata-section">
										<h2 className="strata-section-title">${ __( 'Content issues', 'strata-site-audit' ) }</h2>
										<${ FindingsTable } query=${ { scanner: 'builder-inventory' } } />
									</div>` }
					</section>` }
		<//>`;
	}

	S.register( 'assets', __( 'Assets', 'strata-site-audit' ), AssetsScreen );
} )();
