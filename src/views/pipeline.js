/**
 * Pipeline module — a drag-and-drop Kanban board of deals across stages,
 * with one tab per pipeline.
 */
import { useState, useEffect, useCallback, useRef } from '@wordpress/element';
import { __, sprintf, _n } from '@wordpress/i18n';
import { request, fetchCollection } from '../lib/api';
import { pickPipeline, rememberPipeline, setUrlPipeline } from '../lib/pipeline-memory';
import DealPanel from './deal-panel';
import PipelineTabs, { PANEL_ID, tabId } from './pipeline-tabs';
import PipelineNew from './pipeline-new';
import PipelineSettings from './pipeline-settings';

function money( value, currency ) {
	const n = Number( value || 0 );
	const formatted = n.toLocaleString( undefined, { maximumFractionDigits: 0 } );
	const c = currency || '';
	// A code such as "USD" reads better with a space; a symbol such as "$" without.
	return /^[A-Za-z]{2,}$/.test( c ) ? `${ c } ${ formatted }` : `${ c }${ formatted }`;
}

// Turns a REST error into a readable message. A missing route means the
// pipeline module was switched off (usually in another tab); say so plainly
// instead of surfacing the raw "No route was found" string.
function errText( err, fallback ) {
	if ( err && err.code === 'rest_no_route' ) {
		return __( 'The Sales pipeline module is turned off. Enable it under Settings → Modules, then reload this page.', 'rayetun-crm' );
	}
	return ( err && err.message ) || fallback;
}

export default function Pipeline( { canEdit, canManage = false, intent, onIntentDone } ) {
	const [ board, setBoard ] = useState( null );
	const [ analytics, setAnalytics ] = useState( null );
	const [ pipelineId, setPipelineId ] = useState( 0 );
	const [ loading, setLoading ] = useState( true );
	const [ error, setError ] = useState( null );
	const [ panel, setPanel ] = useState( null );
	const [ contacts, setContacts ] = useState( [] );
	const [ dragId, setDragId ] = useState( 0 );
	const [ dropStage, setDropStage ] = useState( 0 );
	const [ pendingNew, setPendingNew ] = useState( false );
	const [ pipelines, setPipelines ] = useState( [] );
	const [ creating, setCreating ] = useState( false );
	const [ editing, setEditing ] = useState( false );
	// Only the latest board request may update the screen (fast tab switching).
	const boardRequest = useRef( 0 );

	const loadBoard = useCallback( ( id ) => {
		const ticket = ++boardRequest.current;
		setLoading( true );
		Promise.all( [
			request( `pipelines/${ id }/board`, 'GET' ),
			request( `pipelines/${ id }/analytics`, 'GET' ),
		] )
			.then( ( [ boardRes, statsRes ] ) => {
				if ( ticket !== boardRequest.current ) {
					return;
				}
				setBoard( boardRes.pipeline );
				setAnalytics( statsRes );
				setError( null );
			} )
			.catch( ( err ) => ticket === boardRequest.current && setError( errText( err, __( 'Failed to load the pipeline.', 'rayetun-crm' ) ) ) )
			.finally( () => ticket === boardRequest.current && setLoading( false ) );
	}, [] );

	const selectPipeline = useCallback( ( id ) => {
		setPipelineId( id );
		rememberPipeline( id );
		setUrlPipeline( id );
		loadBoard( id );
	}, [ loadBoard ] );

	// Loads the pipeline list (names, stages, open-deal counts). With `select`,
	// also picks a pipeline to show: `preferred`, the URL, the remembered one,
	// the default, then the first.
	const loadPipelines = useCallback( ( select = false, preferred = 0 ) => {
		return request( 'pipelines', 'GET' )
			.then( ( list ) => {
				const all = Array.isArray( list ) ? list : [];
				setPipelines( all );
				if ( ! select ) {
					return;
				}
				if ( ! all.length ) {
					setError( __( 'No pipeline found.', 'rayetun-crm' ) );
					setLoading( false );
					return;
				}
				selectPipeline( pickPipeline( all, preferred ) );
			} )
			.catch( ( err ) => {
				if ( select ) {
					setError( errText( err, __( 'Failed to load pipelines.', 'rayetun-crm' ) ) );
					setLoading( false );
				}
			} );
	}, [ selectPipeline ] );

	// Leaving the Pipeline screen takes `&pipeline=` out of the URL again.
	useEffect( () => () => setUrlPipeline( 0 ), [] );

	useEffect( () => {
		loadPipelines( true );

		fetchCollection( 'contacts', { per_page: 100, orderby: 'first_name', order: 'asc' } )
			.then( ( res ) => setContacts( res.items ) )
			.catch( () => setContacts( [] ) );
	}, [ loadPipelines ] );

	// Arrived via a dashboard quick link: remember the request, then open the
	// new-deal panel once the board (and its stages) have loaded.
	useEffect( () => {
		if ( intent === 'new' && canEdit ) {
			setPendingNew( true );
		}
		if ( intent ) {
			onIntentDone && onIntentDone();
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ intent ] );

	useEffect( () => {
		if ( pendingNew && board && board.stages && board.stages.length ) {
			setPanel( { deal: null, stageId: board.stages[ 0 ].id } );
			setPendingNew( false );
		}
	}, [ pendingNew, board ] );

	// While a card is dragged, holding it near the board's left or right edge
	// scrolls the board, so a deal can reach a stage that is off screen.
	// The closer to the edge, the faster it scrolls.
	const boardRef = useRef( null );
	useEffect( () => {
		if ( ! dragId ) {
			return undefined;
		}
		let x = null;
		let y = null;
		let frame = 0;
		const track = ( e ) => {
			x = e.clientX;
			y = e.clientY;
		};
		const step = () => {
			const el = boardRef.current;
			if ( el && x !== null ) {
				const r = el.getBoundingClientRect();
				const zone = Math.min( 120, r.width / 4 );
				let speed = 0;
				if ( y >= r.top && y <= r.bottom ) {
					if ( x < r.left + zone ) {
						speed = -Math.min( 1, ( r.left + zone - x ) / zone );
					} else if ( x > r.right - zone ) {
						speed = Math.min( 1, ( x - ( r.right - zone ) ) / zone );
					}
				}
				if ( speed ) {
					el.scrollLeft += Math.round( speed * 24 );
				}
			}
			frame = window.requestAnimationFrame( step );
		};
		document.addEventListener( 'dragover', track );
		frame = window.requestAnimationFrame( step );
		return () => {
			document.removeEventListener( 'dragover', track );
			window.cancelAnimationFrame( frame );
		};
	}, [ dragId ] );

	const onDrop = async ( stageId ) => {
		setDropStage( 0 );
		const dealId = dragId;
		setDragId( 0 );
		if ( ! dealId ) {
			return;
		}
		try {
			await request( `deals/${ dealId }/move`, 'PUT', { stage_id: stageId } );
			loadBoard( pipelineId );
			loadPipelines();
		} catch ( err ) {
			setError( err.message || __( 'Could not move the deal.', 'rayetun-crm' ) );
		}
	};

	const onSaved = () => {
		setPanel( null );
		loadBoard( pipelineId );
		loadPipelines();
	};

	const onPipelineSaved = () => {
		setEditing( false );
		loadPipelines();
		loadBoard( pipelineId );
	};

	const onPipelineDeleted = () => {
		setEditing( false );
		loadPipelines( true );
	};

	const onCreated = ( created ) => {
		setCreating( false );
		loadPipelines( true, created.id );
	};

	if ( loading && ! board ) {
		return <div className="rtcrm-card">{ __( 'Loading…', 'rayetun-crm' ) }</div>;
	}

	if ( error && ! board ) {
		return <div className="rtcrm-card rtcrm-card--error">{ error }</div>;
	}

	const stages = board ? board.stages : [];
	const hasTabs = pipelines.length > 1;

	const newButton = canManage && (
		<button
			type="button"
			className={ hasTabs ? 'rtcrm-btn rtcrm-btn--ghost rtcrm-ptabs__new' : 'rtcrm-linkbtn rtcrm-ptabs__link' }
			onClick={ () => setCreating( true ) }
		>
			{ __( '+ New pipeline', 'rayetun-crm' ) }
		</button>
	);

	// Inside the tab panel: "+ Add deal" adds to the pipeline on screen.
	const boardContent = (
		<>
			{ ! hasTabs && (
				<div className="rtcrm-toolbar">
					<strong className="rtcrm-pipeline__name">{ board && board.name }</strong>
					{ newButton }
				</div>
			) }

			{ error && <div className="rtcrm-inline-error" role="alert">{ error }</div> }

			{ /* One strip: the pipeline's figures on the left, its actions on the right. */ }
			<div className="rtcrm-pbar">
				{ analytics && (
					<dl className="rtcrm-pstats">
						<div className="rtcrm-pstat">
							<dt>{ __( 'Open pipeline', 'rayetun-crm' ) }</dt>
							<dd>
								<span className="rtcrm-pstat__value">{ money( analytics.open_value, analytics.currency ) }</span>
								<span className="rtcrm-pstat__sub">{ sprintf(
									/* translators: %d: number of open deals. */
									_n( '%d open deal', '%d open deals', analytics.open_count, 'rayetun-crm' ),
									analytics.open_count
								) }</span>
							</dd>
						</div>
						<div className="rtcrm-pstat">
							<dt>{ __( 'Win rate', 'rayetun-crm' ) }</dt>
							<dd>
								<span className="rtcrm-pstat__value">{ analytics.win_rate }%</span>
								<span className="rtcrm-pstat__sub">{ sprintf(
									/* translators: 1: number won, 2: number lost. */
									__( '%1$d won · %2$d lost', 'rayetun-crm' ),
									analytics.won_count,
									analytics.lost_count
								) }</span>
							</dd>
						</div>
						<div className="rtcrm-pstat">
							<dt>{ __( 'Avg. days to close', 'rayetun-crm' ) }</dt>
							<dd>
								<span className="rtcrm-pstat__value">{ analytics.avg_days_to_close }</span>
								<span className="rtcrm-pstat__sub">{ __( 'won deals', 'rayetun-crm' ) }</span>
							</dd>
						</div>
						<div className="rtcrm-pstat">
							<dt>{ __( 'Won this month', 'rayetun-crm' ) }</dt>
							<dd>
								<span className="rtcrm-pstat__value">{ money( analytics.won_this_month_value, analytics.currency ) }</span>
								<span className="rtcrm-pstat__sub">{ sprintf(
									/* translators: %d: number of deals. */
									_n( '%d deal', '%d deals', analytics.won_this_month_count, 'rayetun-crm' ),
									analytics.won_this_month_count
								) }</span>
							</dd>
						</div>
					</dl>
				) }
				<div className="rtcrm-pbar__actions">
					{ canManage && board && (
						<button type="button" className="rtcrm-btn rtcrm-btn--ghost" onClick={ () => setEditing( true ) }>
							{ __( 'Edit pipeline', 'rayetun-crm' ) }
						</button>
					) }
					{ canEdit && (
						<button
							className="rtcrm-btn rtcrm-btn--primary"
							onClick={ () => setPanel( { deal: null, stageId: stages[ 0 ] ? stages[ 0 ].id : 0 } ) }
						>
							{ __( '+ Add deal', 'rayetun-crm' ) }
						</button>
					) }
				</div>
			</div>

			<div className="rtcrm-board" ref={ boardRef }>
				{ stages.map( ( stage ) => {
					const currency = ( stage.deals[ 0 ] && stage.deals[ 0 ].currency ) || ( analytics && analytics.currency ) || '';
					return (
						<div
							key={ stage.id }
							className={ 'rtcrm-col' + ( dropStage === stage.id ? ' is-dropping' : '' ) }
							style={ { '--dot': stage.color } }
							role="group"
							aria-label={ sprintf(
								/* translators: 1: stage name, 2: number of deals. */
								_n( '%1$s, %2$d deal', '%1$s, %2$d deals', stage.count, 'rayetun-crm' ),
								stage.name,
								stage.count
							) }
							onDragOver={ ( e ) => { e.preventDefault(); if ( dropStage !== stage.id ) { setDropStage( stage.id ); } } }
							onDragLeave={ () => setDropStage( ( s ) => ( s === stage.id ? 0 : s ) ) }
							onDrop={ () => onDrop( stage.id ) }
						>
							<div className="rtcrm-col__head">
								<div className="rtcrm-col__title">
									<span className="rtcrm-col__dot" aria-hidden="true" />
									<span className="rtcrm-col__name" title={ stage.name }>{ stage.name }</span>
									<span className="rtcrm-col__count" aria-hidden="true">{ stage.count }</span>
								</div>
								<div className="rtcrm-col__sub">
									<span className="rtcrm-col__total">{ money( stage.total, currency ) }</span>
									{ canEdit && (
										<button
											type="button"
											className="rtcrm-col__add"
											onClick={ () => setPanel( { deal: null, stageId: stage.id } ) }
											aria-label={ sprintf(
												/* translators: %s: stage name. */
												__( 'Add a deal to %s', 'rayetun-crm' ),
												stage.name
											) }
											title={ __( 'Add deal', 'rayetun-crm' ) }
										>
											<span aria-hidden="true">+</span>
										</button>
									) }
								</div>
							</div>

							<div className="rtcrm-col__cards">
								{ stage.deals.map( ( deal ) => {
									const hasValue = Number( deal.value ) > 0;
									const days = sprintf(
										/* translators: %d: number of days. */
										_n( '%d day', '%d days', deal.days_in_stage, 'rayetun-crm' ),
										deal.days_in_stage
									);
									const daysFull = sprintf(
										/* translators: %d: number of days. */
										_n( '%d day in stage', '%d days in stage', deal.days_in_stage, 'rayetun-crm' ),
										deal.days_in_stage
									);
									return (
										<div
											key={ deal.id }
											className={ 'rtcrm-deal' + ( dragId === deal.id ? ' is-dragging' : '' ) }
											role="button"
											tabIndex={ 0 }
											aria-label={ sprintf(
												/* translators: 1: deal title, 2: deal value, 3: time in stage, e.g. "4 days in stage". */
												__( '%1$s, %2$s, %3$s. Press Enter to open and change its stage.', 'rayetun-crm' ),
												deal.title,
												hasValue ? money( deal.value, deal.currency ) : __( 'no value', 'rayetun-crm' ),
												daysFull
											) }
											draggable={ canEdit }
											onDragStart={ () => setDragId( deal.id ) }
											onDragEnd={ () => { setDragId( 0 ); setDropStage( 0 ); } }
											onClick={ () => setPanel( { deal, stageId: deal.stage_id } ) }
											onKeyDown={ ( e ) => {
												if ( e.key === 'Enter' || e.key === ' ' ) {
													e.preventDefault();
													setPanel( { deal, stageId: deal.stage_id } );
												}
											} }
										>
											<div className="rtcrm-deal__head">
												<span className="rtcrm-deal__title">{ deal.title }</span>
												{ deal.probability > 0 && (
													<span className="rtcrm-deal__prob">{ deal.probability }%</span>
												) }
											</div>
											{ deal.contacts[ 0 ] && (
												<div className="rtcrm-deal__contact">{ deal.contacts[ 0 ].name }</div>
											) }
											<div className="rtcrm-deal__foot">
												<span className={ 'rtcrm-deal__value' + ( hasValue ? '' : ' is-empty' ) }>
													{ hasValue ? money( deal.value, deal.currency ) : __( 'No value', 'rayetun-crm' ) }
												</span>
												<span className="rtcrm-deal__days" title={ daysFull }>{ days }</span>
											</div>
										</div>
									);
								} ) }

								{ stage.deals.length === 0 && (
									<div className="rtcrm-col__empty">{ canEdit ? __( 'Drop a deal here', 'rayetun-crm' ) : __( 'No deals', 'rayetun-crm' ) }</div>
								) }
							</div>
						</div>
					);
				} ) }
			</div>

			{ canEdit && (
				<p className="rtcrm-draghint">{ __( 'Drag a card to another stage, or press Enter on a card to open it and change its stage. Scroll sideways to see every stage.', 'rayetun-crm' ) }</p>
			) }
		</>
	);

	return (
		<div className="rtcrm-pipeline">
			{ hasTabs && (
				<div className="rtcrm-ptabs__bar">
					<PipelineTabs pipelines={ pipelines } selected={ pipelineId } onSelect={ selectPipeline } />
					{ newButton }
				</div>
			) }

			{ hasTabs ? (
				<div
					id={ PANEL_ID }
					role="tabpanel"
					aria-labelledby={ tabId( pipelineId ) }
					aria-busy={ loading }
					className="rtcrm-ptabs__panel"
				>
					{ boardContent }
				</div>
			) : boardContent }

			{ editing && board && (
				<PipelineSettings
					pipeline={ board }
					stages={ stages }
					pipelines={ pipelines }
					onClose={ () => setEditing( false ) }
					onSaved={ onPipelineSaved }
					onDeleted={ onPipelineDeleted }
				/>
			) }

			{ creating && (
				<PipelineNew
					pipelines={ pipelines }
					onClose={ () => setCreating( false ) }
					onCreated={ onCreated }
				/>
			) }

			{ panel && (
				<DealPanel
					deal={ panel.deal }
					stageId={ panel.stageId }
					pipelineId={ pipelineId }
					stages={ stages }
					pipelines={ pipelines }
					contacts={ contacts }
					canEdit={ canEdit }
					canManage={ canManage }
					onClose={ () => setPanel( null ) }
					onSaved={ onSaved }
					onDeleted={ onSaved }
				/>
			) }
		</div>
	);
}
