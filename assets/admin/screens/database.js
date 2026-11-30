/**
 * Database: what removed plugins left behind, what the site collected, and the trash that puts leftovers back.
 * The screen reads the database live. There is no scan behind it.
 */
( function () {
	'use strict';

	const S = window.Strata;
	const { html, el, api, __, _n, sprintf } = S;
	const { useState, useEffect, useRef } = el;

	const PER_PAGE = 25;

	function size( bytes ) {
		if ( bytes === null || bytes === undefined ) return '';
		const n = bytes || 0;
		/* translators: %s: file size in megabytes. */
		if ( n >= 1048576 ) return sprintf( __( '%s MB', 'strata-site-audit' ), ( n / 1048576 ).toFixed( 1 ) );
		/* translators: %s: file size in kilobytes. */
		if ( n >= 1024 ) return sprintf( __( '%s KB', 'strata-site-audit' ), Math.round( n / 1024 ) );
		/* translators: %d: file size in bytes. */
		return S.format.count( n, _n( '%d byte', '%d bytes', n, 'strata-site-audit' ) );
	}

	const KIND = {
		option: __( 'Option', 'strata-site-audit' ),
		table: __( 'Table', 'strata-site-audit' ),
		cron: __( 'Scheduled event', 'strata-site-audit' ),
		autoload: __( 'Autoload setting', 'strata-site-audit' ),
	};

	// The owner of a leftover: the plugin that made it, or a plain word that Strata cannot tell.
	function Owner( { name } ) {
		if ( name ) return name;
		return html`<${ S.components.Tag }>${ __( 'Unknown owner', 'strata-site-audit' ) }<//>`;
	}

	function changed() {
		window.dispatchEvent( new Event( 'strata:changed' ) );
	}

	// Puts an item of the trash back, from the toast that followed its move.
	async function putBack( id, after ) {
		try {
			S.toast( ( await api.post( '/database/trash/' + id + '/restore', {} ) ).message );
		} catch ( e ) {
			S.toast( e.message, { error: true } );
		}
		changed();
		if ( after ) after();
	}

	// One section of a tab: a titled panel with a count beside the title.
	function Section( { id, title, note, children } ) {
		return html`<div className="strata-section" data-section=${ id }>
			<h2 className="strata-section-title">${ title }${ note ? html` <small>${ note }</small>` : null }</h2>
			<div className="strata-panel">${ children }</div>
		</div>`;
	}

	// The question before a table or something of an unknown owner is moved. Options and events of a known
	// plugin move at once: the toast offers to put them back.
	function MoveDialog( { item, busy, onGo, onCancel } ) {
		const { Button, ConfirmDialog } = S.components;
		const label = __( 'Move to trash', 'strata-site-audit' );
		return html`<${ ConfirmDialog }
			title=${ sprintf( /* translators: %s: name of a table or scheduled event. */ __( 'Move %s to the trash?', 'strata-site-audit' ), item.name ) }
			onCancel=${ busy ? () => {} : onCancel }
			footer=${ html`
				<${ Button } variant="primary" className="is-safe" disabled=${ busy } onClick=${ onGo }>${ label }<//>
				<${ Button } variant="quiet" className="strata-modal-cancel" disabled=${ busy } onClick=${ onCancel }>${ __( 'Cancel', 'strata-site-audit' ) }<//>
			` }
		>
			${ item.owner
				? html`<p>${ sprintf( /* translators: %s: plugin name. */ __( '%s made it, and that plugin is not installed any more.', 'strata-site-audit' ), item.owner ) }</p>`
				: html`<p>${ __( 'Strata cannot tell what made this or whether something still uses it. Move it only if you know it is not needed.', 'strata-site-audit' ) }</p>` }
			${ item.kind === 'table'
				? html`<p className="strata-modal-note">${ __( 'The table is renamed, not deleted, so anything that still reads it will stop finding it. Put it back from the Trash tab and it is as it was.', 'strata-site-audit' ) }</p>`
				: html`<p className="strata-modal-note">${ __( 'You can put it back from the Trash tab.', 'strata-site-audit' ) }</p>` }
		<//>`;
	}

	// Rows ticked for a bulk action. The tick boxes are drawn only where something acts on them (Pro's bulk bar).
	function usePicked() {
		const [ picked, setPicked ] = useState( {} );
		const set = ( rows, on ) =>
			setPicked( ( cur ) => {
				const next = { ...cur };
				rows.forEach( ( r ) => {
					if ( on ) next[ r.key ] = r;
					else delete next[ r.key ];
				} );
				return next;
			} );
		return { picked, list: Object.keys( picked ).map( ( k ) => picked[ k ] ), set, clear: () => setPicked( {} ) };
	}

	// The tick box of one row, and the one in the head that ticks every row it is given.
	function Pick( { sel, row, label } ) {
		return html`<input type="checkbox" checked=${ !! sel.picked[ row.key ] } onChange=${ ( e ) => sel.set( [ row ], e.target.checked ) } aria-label=${ label } />`;
	}
	function PickAll( { sel, rows, label } ) {
		const on = rows.length > 0 && rows.every( ( r ) => sel.picked[ r.key ] );
		return html`<input type="checkbox" checked=${ on } disabled=${ ! rows.length } onChange=${ ( e ) => sel.set( rows, e.target.checked ) } aria-label=${ label } />`;
	}

	// A list shown a page at a time. The whole list is already here: paging is for the eye, not the server.
	function usePage( rows ) {
		const [ page, setPage ] = useState( 1 );
		const pages = Math.max( 1, Math.ceil( rows.length / PER_PAGE ) );
		const at = Math.min( page, pages );
		return { rows: rows.slice( ( at - 1 ) * PER_PAGE, at * PER_PAGE ), page: at, pages, setPage };
	}

	function LeftoversScreen() {
		const { Skeleton, ErrorBox, EmptyState, Button, Pagination, Tag } = S.components;
		const q = S.useApi( () => api.get( '/database/leftovers' ), [] );
		const [ busy, setBusy ] = useState( '' );
		const [ asking, setAsking ] = useState( null );
		const [ search, setSearch ] = useState( '' );
		const d = q.data;
		const term = search.trim().toLowerCase();
		const options = ( ( d && d.options.items ) || [] ).filter( ( o ) => ! term || o.name.toLowerCase().includes( term ) || o.owner.toLowerCase().includes( term ) );
		const paged = usePage( options );
		useEffect( () => paged.setPage( 1 ), [ term ] );
		const bulk = S.hasSlot( 'database.bulk' );
		const sel = usePicked();
		const key = ( kind, name, owner, known ) => ( { key: kind + ':' + name, kind, name, owner, known } );
		const selectLabel = ( name ) => sprintf( /* translators: %s: name of an option, table or scheduled event. */ __( 'Select %s', 'strata-site-audit' ), name );
		const allLabel = __( 'Select all on this page', 'strata-site-audit' );
		const bulkDone = () => {
			sel.clear();
			q.reload();
		};
		// A tick is for a row that is listed: what a search hides or a move took away is no longer chosen.
		useEffect( () => sel.clear(), [ term ] );
		useEffect( () => {
			if ( ! d ) return;
			const there = {};
			d.options.items.forEach( ( o ) => ( there[ 'option:' + o.name ] = true ) );
			d.tables.forEach( ( t ) => ( there[ 'table:' + t.name ] = true ) );
			d.events.forEach( ( e ) => ( there[ 'cron:' + e.hook ] = true ) );
			const gone = sel.list.filter( ( r ) => ! there[ r.key ] );
			if ( gone.length ) sel.set( gone, false );
		}, [ d ] );

		const move = async ( kind, name ) => {
			const key = kind + ':' + name;
			if ( busy ) return;
			setBusy( key );
			try {
				const r = await api.post( '/database/trash', { kind, name } );
				S.toast( r.message, { action: { label: __( 'Put back', 'strata-site-audit' ), onClick: () => putBack( r.id, q.reload ) } } );
				changed();
			} catch ( e ) {
				S.toast( e.message, { error: true } );
			}
			setBusy( '' );
			setAsking( null );
			q.reload();
		};
		const stop = async ( name ) => {
			if ( busy ) return;
			setBusy( 'autoload:' + name );
			try {
				const r = await api.post( '/database/autoload', { name } );
				S.toast( r.message, { action: { label: __( 'Undo', 'strata-site-audit' ), onClick: () => putBack( r.id, q.reload ) } } );
				changed();
			} catch ( e ) {
				S.toast( e.message, { error: true } );
			}
			setBusy( '' );
			q.reload();
		};
		const moveButton = ( kind, row, name, ask ) =>
			html`<${ Button } size="small" busy=${ busy === kind + ':' + name } aria-label=${ sprintf( /* translators: %s: name of an option, table or scheduled event. */ __( 'Move %s to the trash', 'strata-site-audit' ), name ) } onClick=${ () => ( ask ? setAsking( { kind, name, owner: row.owner } ) : move( kind, name ) ) }>${ __( 'Move to trash', 'strata-site-audit' ) }<//>`;

		const head = html`<div className="strata-screen-head">
			<div>
				<h1 className="strata-title">${ __( 'Database', 'strata-site-audit' ) }</h1>
				<p className="strata-lede">${ __( 'What removed plugins left in the database. Nothing here is deleted: what you move goes to the Trash tab and can be put back.', 'strata-site-audit' ) }</p>
			</div>
		</div>`;
		if ( q.loading && ! d ) return html`<section>${ head }<div className="strata-panel"><${ Skeleton } rows=${ 8 } /></div></section>`;
		if ( q.error || ! d ) return html`<section>${ head }<div className="strata-panel"><div className="strata-panel-error"><${ ErrorBox } error=${ q.error } onRetry=${ q.reload } /></div></div></section>`;

		const a = d.autoload;
		return html`<section>
			${ head }
			<${ S.Slot } name="database.bulk" mode="move" selected=${ sel.list } onClear=${ sel.clear } onDone=${ bulkDone } fallback=${ html`<div className="strata-db-pro"><${ S.components.ProNote }>${ __( 'Strata Pro moves many leftovers at once and cleans the build-up on a schedule.', 'strata-site-audit' ) }<//></div>` } />
			<${ Section }
				id="options"
				title=${ __( 'Options', 'strata-site-audit' ) }
				note=${ d.options.total ? sprintf( /* translators: 1: number of options, 2: their size, such as 240 KB. */ __( '%1$s options, %2$s', 'strata-site-audit' ), S.format.number( d.options.total ), size( d.options.bytes ) ) : '' }
			>
				${ d.options.total > PER_PAGE
					? html`<div className="strata-filters">
							<label className="screen-reader-text" htmlFor="strata-db-search">${ __( 'Search options', 'strata-site-audit' ) }</label>
							<input id="strata-db-search" className="strata-input strata-search" type="search" placeholder=${ __( 'Search by name or plugin', 'strata-site-audit' ) } value=${ search } onInput=${ ( e ) => setSearch( e.target.value ) } />
						</div>`
					: null }
				${ options.length
					? html`<div className="strata-table-wrap"><table className="strata-table strata-db-table">
							<thead><tr>
								${ bulk ? html`<th className="is-shrink strata-db-pick"><${ PickAll } sel=${ sel } rows=${ paged.rows.map( ( o ) => key( 'option', o.name, o.owner, true ) ) } label=${ allLabel } /></th>` : null }
								<th>${ __( 'Option', 'strata-site-audit' ) }</th>
								<th>${ __( 'Left by', 'strata-site-audit' ) }</th>
								<th className="is-num">${ __( 'Size', 'strata-site-audit' ) }</th>
								<th className="is-shrink"><span className="screen-reader-text">${ __( 'Action', 'strata-site-audit' ) }</span></th>
							</tr></thead>
							<tbody>
								${ paged.rows.map(
									( o ) => html`<tr key=${ o.name }>
										${ bulk ? html`<td className="is-shrink strata-db-pick"><${ Pick } sel=${ sel } row=${ key( 'option', o.name, o.owner, true ) } label=${ selectLabel( o.name ) } /></td>` : null }
										<td><code>${ o.name }</code>${ o.autoload ? html` <${ Tag }>${ __( 'Loads on every page', 'strata-site-audit' ) }<//>` : null }</td>
										<td className="is-muted">${ o.owner }</td>
										<td className="is-num">${ size( o.bytes ) }</td>
										<td className="is-shrink">${ moveButton( 'option', o, o.name, false ) }</td>
									</tr>`
								) }
							</tbody>
						</table></div>`
					: html`<${ EmptyState } title=${ term ? __( 'No option matches', 'strata-site-audit' ) : __( 'No leftover options', 'strata-site-audit' ) }>${ term ? null : __( 'Strata found no options of a plugin it knows that is not installed.', 'strata-site-audit' ) }<//>` }
				${ paged.pages > 1 ? html`<${ Pagination } page=${ paged.page } pages=${ paged.pages } total=${ options.length } onChange=${ paged.setPage } />` : null }
			<//>

			<${ Section } id="tables" title=${ __( 'Tables', 'strata-site-audit' ) } note=${ d.tables.length ? S.format.number( d.tables.length ) : '' }>
				${ d.tables.length
					? html`<div className="strata-table-wrap"><table className="strata-table strata-db-table">
							<thead><tr>
								${ bulk && d.can_tables ? html`<th className="is-shrink strata-db-pick"><${ PickAll } sel=${ sel } rows=${ d.tables.filter( ( t ) => t.known ).map( ( t ) => key( 'table', t.name, t.owner, true ) ) } label=${ allLabel } /></th>` : null }
								<th>${ __( 'Table', 'strata-site-audit' ) }</th>
								<th>${ __( 'Left by', 'strata-site-audit' ) }</th>
								<th className="is-num">${ __( 'Rows', 'strata-site-audit' ) }</th>
								<th className="is-num">${ __( 'Size', 'strata-site-audit' ) }</th>
								<th className="is-shrink"><span className="screen-reader-text">${ __( 'Action', 'strata-site-audit' ) }</span></th>
							</tr></thead>
							<tbody>
								${ d.tables.map(
									( t ) => html`<tr key=${ t.name }>
										${ bulk && d.can_tables ? html`<td className="is-shrink strata-db-pick"><${ Pick } sel=${ sel } row=${ key( 'table', t.name, t.owner, t.known ) } label=${ selectLabel( t.name ) } /></td>` : null }
										<td><code>${ t.name }</code></td>
										<td className="is-muted"><${ Owner } name=${ t.owner } /></td>
										<td className="is-num">${ t.rows === null ? '' : S.format.number( t.rows ) }</td>
										<td className="is-num">${ size( t.bytes ) }</td>
										<td className="is-shrink">${ d.can_tables ? moveButton( 'table', t, t.name, true ) : null }</td>
									</tr>`
								) }
							</tbody>
						</table></div>
						${ d.can_tables ? null : html`<p className="strata-db-note">${ __( 'On a network a table can belong to more than one site, so only someone who manages the network can move one.', 'strata-site-audit' ) }</p>` }`
					: html`<${ EmptyState } title=${ __( 'No leftover tables', 'strata-site-audit' ) }>${ __( 'Every table belongs to WordPress, to Strata or to a plugin that is installed.', 'strata-site-audit' ) }<//>` }
			<//>

			<${ Section } id="events" title=${ __( 'Scheduled events', 'strata-site-audit' ) } note=${ d.events.length ? S.format.number( d.events.length ) : '' }>
				${ d.events.length
					? html`<div className="strata-table-wrap"><table className="strata-table strata-db-table">
							<thead><tr>
								${ bulk ? html`<th className="is-shrink strata-db-pick"><${ PickAll } sel=${ sel } rows=${ d.events.filter( ( e ) => e.known ).map( ( e ) => key( 'cron', e.hook, e.owner, true ) ) } label=${ allLabel } /></th>` : null }
								<th>${ __( 'Hook', 'strata-site-audit' ) }</th>
								<th>${ __( 'Left by', 'strata-site-audit' ) }</th>
								<th className="is-num">${ __( 'Events', 'strata-site-audit' ) }</th>
								<th>${ __( 'Next run', 'strata-site-audit' ) }</th>
								<th className="is-shrink"><span className="screen-reader-text">${ __( 'Action', 'strata-site-audit' ) }</span></th>
							</tr></thead>
							<tbody>
								${ d.events.map(
									( e ) => html`<tr key=${ e.hook }>
										${ bulk ? html`<td className="is-shrink strata-db-pick"><${ Pick } sel=${ sel } row=${ key( 'cron', e.hook, e.owner, e.known ) } label=${ selectLabel( e.hook ) } /></td>` : null }
										<td><code>${ e.hook }</code></td>
										<td className="is-muted"><${ Owner } name=${ e.owner } /></td>
										<td className="is-num">${ S.format.number( e.events ) }</td>
										<td className="is-muted">${ e.next ? new Date( e.next * 1000 ).toLocaleString( undefined, { dateStyle: 'medium', timeStyle: 'short' } ) : '' }</td>
										<td className="is-shrink">${ moveButton( 'cron', e, e.hook, ! e.known ) }</td>
									</tr>`
								) }
							</tbody>
						</table></div>
						<p className="strata-db-note">${ __( 'These events still run on schedule, and no code on the site answers them.', 'strata-site-audit' ) }</p>`
					: html`<${ EmptyState } title=${ __( 'No leftover events', 'strata-site-audit' ) }>${ __( 'Every scheduled event has code that answers it.', 'strata-site-audit' ) }<//>` }
			<//>

			<${ Section }
				id="autoload"
				title=${ __( 'Autoloaded options', 'strata-site-audit' ) }
				note=${ sprintf( /* translators: 1: size, such as 1.2 MB, 2: number of options. */ __( '%1$s in %2$s options, read on every page', 'strata-site-audit' ), size( a.bytes ), S.format.number( a.count ) ) }
			>
				<div className="strata-table-wrap"><table className="strata-table strata-db-table">
					<thead><tr>
						<th>${ __( 'Largest options', 'strata-site-audit' ) }</th>
						<th>${ __( 'Owner', 'strata-site-audit' ) }</th>
						<th className="is-num">${ __( 'Size', 'strata-site-audit' ) }</th>
						<th className="is-shrink"><span className="screen-reader-text">${ __( 'Action', 'strata-site-audit' ) }</span></th>
					</tr></thead>
					<tbody>
						${ a.largest.map(
							( o ) => html`<tr key=${ o.name }>
								<td><code>${ o.name }</code></td>
								<td className="is-muted">${ o.owner }</td>
								<td className="is-num">${ size( o.bytes ) }</td>
								<td className="is-shrink">${ o.can_stop
									? html`<${ Button } size="small" busy=${ busy === 'autoload:' + o.name } aria-label=${ sprintf( /* translators: %s: option name. */ __( 'Stop autoloading %s', 'strata-site-audit' ), o.name ) } onClick=${ () => stop( o.name ) }>${ __( 'Stop autoloading', 'strata-site-audit' ) }<//>`
									: null }</td>
							</tr>`
						) }
					</tbody>
				</table></div>
				<p className="strata-db-note">${ __( 'WordPress reads these options on every page, used or not. Stopping one keeps the option and reads it only when it is asked for. It is offered for options of plugins Strata knows, never for those of WordPress.', 'strata-site-audit' ) }</p>
			<//>
			${ asking ? html`<${ MoveDialog } item=${ asking } busy=${ !! busy } onGo=${ () => move( asking.kind, asking.name ) } onCancel=${ () => setAsking( null ) } />` : null }
		</section>`;
	}

	// What a cleanup is about to delete, in words: "310 revisions older than 90 days".
	function what( k ) {
		const n = S.format.number( k.count );
		if ( k.days > 0 ) return sprintf( /* translators: 1: number, 2: kind of data in lower case, such as revisions, 3: number of days. */ __( '%1$s %2$s older than %3$d days', 'strata-site-audit' ), n, k.label.toLowerCase(), k.days );
		return sprintf( /* translators: 1: number, 2: kind of data in lower case, such as expired transients. */ __( '%1$s %2$s', 'strata-site-audit' ), n, k.label.toLowerCase() );
	}

	function BuildUpScreen() {
		const { Skeleton, ErrorBox, Button, Segmented, ConfirmDialog, EmptyState } = S.components;
		const [ days, setDays ] = useState( 90 );
		const q = S.useApi( () => api.get( '/database/buildup', { days } ), [ days ] );
		const [ asking, setAsking ] = useState( null );
		// The cleanup that runs: { kind, deleted, of }. One at a time.
		const [ running, setRunning ] = useState( null );
		const stopped = useRef( false );
		const live = useRef( true );
		useEffect( () => () => ( live.current = false ), [] );
		const d = q.data;

		const run = async ( k ) => {
			setAsking( null );
			stopped.current = false;
			let deleted = 0;
			let runId = 0;
			let message = '';
			setRunning( { kind: k.kind, deleted: 0, of: k.count } );
			try {
				// One batch per request, until nothing is left, nothing more goes, or Stop is pressed.
				for ( ;; ) {
					const r = await api.post( '/database/cleanup', { kind: k.kind, days: k.asked, run: runId } );
					deleted += r.deleted;
					runId = r.run || runId;
					message = r.message;
					if ( ! live.current ) return;
					setRunning( { kind: k.kind, deleted, of: k.count } );
					if ( r.left <= 0 || r.deleted <= 0 || stopped.current ) break;
				}
				S.toast( message );
			} catch ( e ) {
				S.toast( e.message, { error: true } );
			}
			changed();
			if ( ! live.current ) return;
			setRunning( null );
			q.reload();
		};

		const head = html`<div className="strata-screen-head">
			<div>
				<h1 className="strata-title">${ __( 'Build-up', 'strata-site-audit' ) }</h1>
				<p className="strata-lede">${ __( 'What every site collects over time. A cleanup deletes for good: there is no trash for these and no Undo, so each one asks first.', 'strata-site-audit' ) }</p>
			</div>
		</div>`;
		if ( q.loading && ! d ) return html`<section>${ head }<div className="strata-panel"><${ Skeleton } rows=${ 8 } /></div></section>`;
		if ( q.error || ! d ) return html`<section>${ head }<div className="strata-panel"><div className="strata-panel-error"><${ ErrorBox } error=${ q.error } onRetry=${ q.reload } /></div></div></section>`;

		return html`<section>
			${ head }
			<div className="strata-section"><div className="strata-panel">
				<div className="strata-filters">
					<${ Segmented }
						label=${ __( 'Older than', 'strata-site-audit' ) }
						value=${ days }
						onChange=${ running ? () => {} : setDays }
						options=${ d.ages.map( ( n ) => ( { value: n, label: sprintf( /* translators: %d: number of days. */ __( '%d days', 'strata-site-audit' ), n ) } ) ) }
					/>
					<span className="strata-db-filter-note">${ __( 'Applies to revisions, trashed posts, comments and job history.', 'strata-site-audit' ) }</span>
				</div>
				<ul className="strata-list strata-db-kinds">
					${ d.kinds.map( ( k ) => {
						const mine = running && running.kind === k.kind;
						const facts = [
							k.aged || k.days > 0
								? sprintf( /* translators: 1: number in total, 2: number old enough to delete, 3: number of days. */ __( '%1$s in total, %2$s older than %3$d days', 'strata-site-audit' ), S.format.number( k.total ), S.format.number( k.count ), k.days )
								: sprintf( /* translators: %s: a number. */ __( '%s found', 'strata-site-audit' ), S.format.number( k.count ) ),
							k.bytes ? size( k.bytes ) : '',
							k.oldest ? sprintf( /* translators: %s: a date. */ __( 'oldest from %s', 'strata-site-audit' ), new Date( k.oldest.replace( ' ', 'T' ) + 'Z' ).toLocaleDateString( undefined, { dateStyle: 'medium' } ) ) : '',
						].filter( Boolean );
						return html`<li key=${ k.kind } className="strata-db-kind" data-kind=${ k.kind }>
							<div className="strata-db-kind-main">
								<div className="strata-db-kind-name">${ k.label }</div>
								<div className="strata-db-kind-about">${ k.about }</div>
								<div className="strata-db-kind-facts" role=${ mine ? 'status' : undefined }>
									${ mine
										? sprintf( /* translators: 1: number deleted so far, 2: number to delete. */ __( 'Deleted %1$s of %2$s...', 'strata-site-audit' ), S.format.number( running.deleted ), S.format.number( running.of ) )
										: facts.join( ', ' ) }
								</div>
							</div>
							<div className="strata-db-kind-action">
								${ mine
									? html`<${ Button } size="small" onClick=${ () => ( stopped.current = true ) }>${ __( 'Stop', 'strata-site-audit' ) }<//>`
									: k.count > 0
										? html`<${ Button } size="small" busy=${ !! running || q.loading || d.days !== days } aria-label=${ sprintf( /* translators: %s: kind of data, such as Revisions. */ __( 'Clean up: %s', 'strata-site-audit' ), k.label ) } onClick=${ () => setAsking( { ...k, asked: d.days } ) }>${ __( 'Clean up', 'strata-site-audit' ) }<//>`
										: html`<span className="strata-db-clean">${ __( 'Nothing to clean', 'strata-site-audit' ) }</span>` }
							</div>
						</li>`;
					} ) }
				</ul>
			</div></div>

			<${ S.Slot } name="database.schedule" />

			<${ Section } id="logs" title=${ __( 'Logs kept by plugins', 'strata-site-audit' ) }>
				${ d.logs.length
					? html`<div className="strata-table-wrap"><table className="strata-table strata-db-table">
							<thead><tr>
								<th>${ __( 'Table', 'strata-site-audit' ) }</th>
								<th>${ __( 'Kept by', 'strata-site-audit' ) }</th>
								<th className="is-num">${ __( 'Rows', 'strata-site-audit' ) }</th>
								<th className="is-num">${ __( 'Size', 'strata-site-audit' ) }</th>
							</tr></thead>
							<tbody>
								${ d.logs.map(
									( t ) => html`<tr key=${ t.name }>
										<td><code>${ t.name }</code></td>
										<td className="is-muted">${ t.owner }</td>
										<td className="is-num">${ t.rows === null ? '' : S.format.number( t.rows ) }</td>
										<td className="is-num">${ size( t.bytes ) }</td>
									</tr>`
								) }
							</tbody>
						</table></div>
						<p className="strata-db-note">${ __( 'These are the records of plugins that are installed: activity, security, redirect and mail logs. Strata reports their size and never deletes them. Each of those plugins has its own setting for how long it keeps its log.', 'strata-site-audit' ) }</p>`
					: html`<${ EmptyState } title=${ __( 'No plugin logs found', 'strata-site-audit' ) }>${ __( 'Strata looks for the log tables of the logging, security, redirect and mail plugins it knows. It reports their size and never deletes them.', 'strata-site-audit' ) }<//>` }
			<//>
			${ asking
				? html`<${ ConfirmDialog }
						title=${ sprintf( /* translators: %s: what will be deleted, such as "310 revisions older than 90 days". */ __( 'Delete %s?', 'strata-site-audit' ), what( asking ) ) }
						onCancel=${ () => setAsking( null ) }
						footer=${ html`
							<${ Button } variant="primary" onClick=${ () => run( asking ) }>${ __( 'Delete for good', 'strata-site-audit' ) }<//>
							<${ Button } variant="quiet" className="strata-modal-cancel" onClick=${ () => setAsking( null ) }>${ __( 'Cancel', 'strata-site-audit' ) }<//>
						` }
					>
						<p>${ asking.about }</p>
						<p className="strata-modal-note">${ __( 'This cannot be undone and nothing goes to a trash. The cleanup is written to Activity with who ran it and how much it deleted.', 'strata-site-audit' ) }</p>
					<//>`
				: null }
		</section>`;
	}

	function TrashScreen() {
		const { Skeleton, ErrorBox, EmptyState, Button, Pagination, ConfirmDialog } = S.components;
		const [ page, setPage ] = useState( 1 );
		const q = S.useApi( () => api.getPaged( '/database/trash', { page, per_page: PER_PAGE } ), [ page ] );
		const [ busy, setBusy ] = useState( 0 );
		const [ asking, setAsking ] = useState( null );
		const rows = ( q.data && q.data.items ) || [];
		useEffect( () => {
			if ( q.data && page > 1 && page > q.data.pages ) setPage( Math.max( 1, q.data.pages ) );
		}, [ q.data, page ] );
		const bulk = S.hasSlot( 'database.bulk' );
		const sel = usePicked();
		useEffect( () => sel.clear(), [ page ] );
		useEffect( () => {
			const there = {};
			rows.forEach( ( r ) => ( there[ String( r.id ) ] = true ) );
			const gone = sel.list.filter( ( r ) => ! there[ r.key ] );
			if ( gone.length ) sel.set( gone, false );
		}, [ q.data ] );
		const pick = ( r ) => ( { key: String( r.id ), id: r.id, kind: r.kind, name: r.name, owner: r.owner, known: true } );
		const bulkDone = () => {
			sel.clear();
			q.reload();
		};
		const act = async ( row, what ) => {
			if ( busy ) return;
			setBusy( row.id );
			try {
				S.toast( ( await api.post( '/database/trash/' + row.id + '/' + what, {} ) ).message );
				changed();
			} catch ( e ) {
				S.toast( e.message, { error: true } );
			}
			setBusy( 0 );
			setAsking( null );
			q.reload();
		};
		return html`<section>
			<div className="strata-screen-head">
				<div>
					<h1 className="strata-title">${ __( 'Trash', 'strata-site-audit' ) }</h1>
					<p className="strata-lede">${ __( 'What was moved out of the database, kept until you decide. Nothing here is deleted on a timer. Uninstalling Strata empties this trash.', 'strata-site-audit' ) }</p>
				</div>
			</div>
			<${ S.Slot } name="database.bulk" mode="trash" selected=${ sel.list } onClear=${ sel.clear } onDone=${ bulkDone } />
			<div className="strata-panel">
				${ q.loading && ! q.data
					? html`<${ Skeleton } rows=${ 5 } />`
					: q.error
						? html`<div className="strata-panel-error"><${ ErrorBox } error=${ q.error } onRetry=${ q.reload } /></div>`
						: rows.length
							? html`<div className="strata-table-wrap"><table className="strata-table strata-db-table">
									<thead><tr>
										${ bulk ? html`<th className="is-shrink strata-db-pick"><${ PickAll } sel=${ sel } rows=${ rows.map( pick ) } label=${ __( 'Select all on this page', 'strata-site-audit' ) } /></th>` : null }
										<th>${ __( 'Name', 'strata-site-audit' ) }</th>
										<th>${ __( 'Kind', 'strata-site-audit' ) }</th>
										<th>${ __( 'Left by', 'strata-site-audit' ) }</th>
										<th className="is-num">${ __( 'Size', 'strata-site-audit' ) }</th>
										<th>${ __( 'Moved', 'strata-site-audit' ) }</th>
										<th className="is-shrink"><span className="screen-reader-text">${ __( 'Actions', 'strata-site-audit' ) }</span></th>
									</tr></thead>
									<tbody>
										${ rows.map(
											( r ) => html`<tr key=${ r.id }>
												${ bulk ? html`<td className="is-shrink strata-db-pick"><${ Pick } sel=${ sel } row=${ pick( r ) } label=${ sprintf( /* translators: %s: name of an option, table or scheduled event. */ __( 'Select %s', 'strata-site-audit' ), r.name ) } /></td>` : null }
												<td><code>${ r.name }</code></td>
												<td>${ KIND[ r.kind ] || r.kind }</td>
												<td className="is-muted"><${ Owner } name=${ r.owner } /></td>
												<td className="is-num">${ r.kind === 'autoload' ? '' : size( r.bytes ) }</td>
												<td className="is-muted" title=${ S.format.date( r.created_at ) }>${ r.user
													? sprintf( /* translators: 1: when, such as "2 hours ago", 2: user name. */ __( '%1$s by %2$s', 'strata-site-audit' ), S.format.relative( r.created_at ), r.user )
													: S.format.relative( r.created_at ) }</td>
												<td className="is-shrink">
													<span className="strata-db-actions">
														<${ Button } size="small" icon="undo" busy=${ busy === r.id } aria-label=${ sprintf( /* translators: %s: name of an option, table or scheduled event. */ __( 'Put back %s', 'strata-site-audit' ), r.name ) } onClick=${ () => act( r, 'restore' ) }>${ __( 'Put back', 'strata-site-audit' ) }<//>
														${ r.kind === 'autoload'
															? null
															: html`<${ Button } size="small" variant="danger" busy=${ busy === r.id } aria-label=${ sprintf( /* translators: %s: name of an option, table or scheduled event. */ __( 'Delete %s for good', 'strata-site-audit' ), r.name ) } onClick=${ () => setAsking( r ) }>${ __( 'Delete for good', 'strata-site-audit' ) }<//>` }
													</span>
												</td>
											</tr>`
										) }
									</tbody>
								</table></div>`
							: html`<${ EmptyState } level=${ 2 } title=${ __( 'The trash is empty', 'strata-site-audit' ) }>${ __( 'What you move from Leftovers waits here until you put it back or delete it for good.', 'strata-site-audit' ) }<//>` }
				${ q.data && q.data.pages > 1 ? html`<${ Pagination } page=${ page } pages=${ q.data.pages } total=${ q.data.total } onChange=${ setPage } />` : null }
			</div>
			${ asking
				? html`<${ ConfirmDialog }
						title=${ sprintf( /* translators: %s: name of an option, table or scheduled event. */ __( 'Delete %s for good?', 'strata-site-audit' ), asking.name ) }
						onCancel=${ busy ? () => {} : () => setAsking( null ) }
						footer=${ html`
							<${ Button } variant="primary" disabled=${ !! busy } onClick=${ () => act( asking, 'delete' ) }>${ __( 'Delete for good', 'strata-site-audit' ) }<//>
							<${ Button } variant="quiet" className="strata-modal-cancel" disabled=${ !! busy } onClick=${ () => setAsking( null ) }>${ __( 'Cancel', 'strata-site-audit' ) }<//>
						` }
					>
						<p>${ asking.kind === 'table'
							? __( 'The table and every row in it are deleted from the database.', 'strata-site-audit' )
							: __( 'Strata forgets what it kept, so it can no longer be put back.', 'strata-site-audit' ) }</p>
						<p className="strata-modal-note">${ __( 'This cannot be undone.', 'strata-site-audit' ) }</p>
					<//>`
				: null }
		</section>`;
	}

	const SUBS = [
		{ sub: '', label: __( 'Leftovers', 'strata-site-audit' ), screen: LeftoversScreen },
		{ sub: 'buildup', label: __( 'Build-up', 'strata-site-audit' ), screen: BuildUpScreen },
		{ sub: 'trash', label: __( 'Trash', 'strata-site-audit' ), screen: TrashScreen },
	];

	function DatabaseScreen( { sub } ) {
		const current = SUBS.find( ( x ) => x.sub === sub ) || SUBS[ 0 ];
		const Screen = current.screen;
		const subnav = useRef( null );
		S.components.useScrollHint( subnav, current.sub );
		return html`<${ el.Fragment }>
			<nav className="strata-subnav" ref=${ subnav } aria-label=${ __( 'Database sections', 'strata-site-audit' ) }>
				${ SUBS.map( ( x ) => html`<a key=${ x.sub } href=${ '#database' + ( x.sub ? '/' + x.sub : '' ) } aria-current=${ x === current ? 'page' : undefined }>${ x.label }</a>` ) }
			</nav>
			<${ Screen } key=${ current.sub } />
		<//>`;
	}

	S.database = { size, changed };

	S.register( 'database', __( 'Database', 'strata-site-audit' ), DatabaseScreen );
} )();
