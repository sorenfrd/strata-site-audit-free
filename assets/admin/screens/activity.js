/**
 * Activity: every change Strata made, with undo.
 */
( function () {
	'use strict';

	const S = window.Strata;
	const { html, el, api, __, sprintf } = S;
	const { useState } = el;

	// What the kind column calls each entry. Shared as S.activityLabel, so a slot names an entry the same way.
	const OWN_LABELS = {
		ignore: __( 'Ignored', 'strata-site-audit' ),
		scan: __( 'Scan', 'strata-site-audit' ),
		'empty-trash': __( 'Deleted permanently', 'strata-site-audit' ),
		database: __( 'Database', 'strata-site-audit' ),
	};
	const label = ( t ) => OWN_LABELS[ t ] || S.FIX_LABELS[ t ] || t;

	function ActivityScreen() {
		const { Skeleton, EmptyState, Pagination, Button, Tag, ErrorBox } = S.components;
		const [ page, setPage ] = useState( 1 );
		const q = S.useApi( () => api.getPaged( '/actions', { page, per_page: 25 } ), [ page ] );
		const rows = ( q.data && q.data.items ) || [];
		// One undo at a time per entry: a second click while the first runs would be answered "already undone".
		const [ undoing, setUndoing ] = useState( {} );
		const undoingNow = el.useRef( {} );
		// A batch that is being undone as a whole (from its row here or from a toast) is in S.running under this key
		// for as long as that runs: the single Undo of each of its changes waits, so no change is asked for twice.
		const running = S.running.use();
		const batchBusy = ( a ) => !! a.batch_id && running( S.batchKey( a.batch_id ) );
		const undo = async ( id ) => {
			if ( undoingNow.current[ id ] ) return;
			undoingNow.current[ id ] = true;
			setUndoing( ( cur ) => ( { ...cur, [ id ]: true } ) );
			try {
				const r = await api.undo( id );
				S.toast( r.message );
				window.dispatchEvent( new Event( 'strata:changed' ) );
			} catch ( e ) {
				S.toast( e.message, { error: true } );
			}
			undoingNow.current[ id ] = false;
			setUndoing( ( cur ) => ( { ...cur, [ id ]: false } ) );
			q.reload();
		};
		// The batch control goes on the first row of each batch shown on this page.
		const firstOfBatch = {};
		rows.forEach( ( a ) => {
			if ( a.batch_id && ! firstOfBatch[ a.batch_id ] ) firstOfBatch[ a.batch_id ] = a.id;
		} );
		// A slot above the list gets `data`, the list's answer (null until its first load, a new object on each load),
		// `page`, the page that answer is for (so a new answer for another page can be told from a reload), and `onDone`
		// to reload the list.
		const batchDone = () => {
			window.dispatchEvent( new Event( 'strata:changed' ) );
			q.reload();
		};
		return html`<section>
			<div className="strata-screen-head">
				<div>
					<h1 className="strata-title">${ __( 'Activity', 'strata-site-audit' ) }</h1>
					<p className="strata-lede">${ __( 'Every scan and every change made through Strata. Each change saved what it replaced and can be undone. Files deleted permanently from the trash cannot, and database changes are put back from the Database trash.', 'strata-site-audit' ) }</p>
				</div>
			</div>
			<${ S.Slot } name="activity.top" data=${ q.data } page=${ page } onDone=${ batchDone } />
			<div className="strata-panel">
				${ q.loading && ! q.data
					? html`<${ Skeleton } rows=${ 5 } />`
					: q.error
						? html`<div className="strata-panel-error"><${ ErrorBox } error=${ q.error } onRetry=${ q.reload } /></div>`
						: rows.length
							? html`<ul className="strata-list strata-activity">
									${ rows.map(
										( a ) => html`<li key=${ a.id } className=${ S.cx( 'strata-activity-row', a.fix_type === 'scan' && 'is-scan', a.undone_at && 'is-undone' ) }>
											<div className="strata-activity-kind">${ label( a.fix_type ) }</div>
											<div className="strata-activity-main">
												<div className="strata-activity-target">${ a.target }</div>
												${ a.result ? html`<div className="strata-activity-result">${ a.result }</div>` : null }
												<div className="strata-activity-meta" title=${ S.format.date( a.created_at ) }>
													${ a.user
														? sprintf( /* translators: 1: when, such as "2 hours ago", 2: user name. */ __( '%1$s by %2$s', 'strata-site-audit' ), S.format.relative( a.created_at ), a.user )
														: S.format.relative( a.created_at ) }
												</div>
											</div>
											<div className="strata-activity-actions">
												${ a.batch_id ? html`<${ S.Slot } name="activity.batch" action=${ a } first=${ firstOfBatch[ a.batch_id ] === a.id } onDone=${ batchDone } />` : null }
												${ a.can_undo === false ? null : a.undone_at ? html`<${ Tag } tone="off">${ __( 'Undone', 'strata-site-audit' ) }<//>` : html`<${ Button } size="small" icon="undo" busy=${ !! undoing[ a.id ] || batchBusy( a ) } onClick=${ () => undo( a.id ) }>${ __( 'Undo', 'strata-site-audit' ) }<//>` }
											</div>
										</li>`
									) }
								</ul>`
							: html`<${ EmptyState } title=${ __( 'Nothing yet', 'strata-site-audit' ) }>${ __( 'Scans and the fixes you apply from any screen are listed here.', 'strata-site-audit' ) }<//>` }
				${ q.data ? html`<${ Pagination } page=${ page } pages=${ q.data.pages } total=${ q.data.total } onChange=${ setPage } />` : null }
			</div>
		</section>`;
	}

	S.activityLabel = label;
	S.register( 'activity', __( 'Activity', 'strata-site-audit' ), ActivityScreen );
} )();
