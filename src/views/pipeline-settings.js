/**
 * "Edit pipeline" slide-over (manage capability): rename, make default, edit
 * the stages, and delete the pipeline.
 *
 * Stage rules, checked here and again on the server: at least one Open, one
 * Won and one Lost stage; a stage that still has deals is only deleted after
 * its deals are moved to another stage of the same pipeline.
 */
import { useState, useRef, useEffect } from '@wordpress/element';
import { __, sprintf, _n } from '@wordpress/i18n';
import { request } from '../lib/api';
import useDialog from '../lib/use-dialog';

const KINDS = [
	{ value: 'open', label: __( 'Open', 'rayetun-crm' ) },
	{ value: 'won', label: __( 'Won', 'rayetun-crm' ) },
	{ value: 'lost', label: __( 'Lost', 'rayetun-crm' ) },
];

// Works on stages from the API (is_won / is_lost) and on editor rows (kind).
const kindOf = ( s ) => s.kind || ( s.is_won ? 'won' : ( s.is_lost ? 'lost' : 'open' ) );

let newKey = 0;

// Rows the editor works on: existing stages keep their id; new ones get a
// local key. `count` is the number of deals in the stage now.
function toRows( stages ) {
	return stages.map( ( s ) => ( {
		key: `s${ s.id }`,
		id: s.id,
		name: s.name,
		color: s.color || '#6b7280',
		kind: kindOf( s ),
		count: s.count || 0,
	} ) );
}

// Best stage in `targets` for deals now in `stage`: same name, else same
// kind (Won to Won, Lost to Lost), else the first open stage.
export function matchStage( stage, targets ) {
	const name = ( stage.name || '' ).trim().toLowerCase();
	const kind = stage.kind || kindOf( stage );
	const byName = targets.find( ( t ) => ( t.name || '' ).trim().toLowerCase() === name );
	if ( byName ) {
		return byName.id;
	}
	if ( kind !== 'open' ) {
		const byKind = targets.find( ( t ) => kindOf( t ) === kind );
		if ( byKind ) {
			return byKind.id;
		}
	}
	const open = targets.find( ( t ) => kindOf( t ) === 'open' );
	return open ? open.id : ( targets[ 0 ] ? targets[ 0 ].id : 0 );
}

export default function PipelineSettings( { pipeline, stages, pipelines, onClose, onSaved, onDeleted } ) {
	const dialogRef = useDialog( onClose );
	const [ name, setName ] = useState( pipeline.name );
	const [ makeDefault, setMakeDefault ] = useState( false );
	const [ rows, setRows ] = useState( () => toRows( stages ) );
	const [ removed, setRemoved ] = useState( [] ); // Deleted rows that had deals: { row, to }.
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( null );
	const [ live, setLive ] = useState( '' );
	const [ dragKey, setDragKey ] = useState( '' );
	const [ deleting, setDeleting ] = useState( false );
	const listRef = useRef( null );
	const addRef = useRef( null );

	const original = toRows( stages );
	const stagesChanged = removed.length > 0 ||
		rows.length !== original.length ||
		rows.some( ( r, i ) => ! original[ i ] || original[ i ].id !== r.id || original[ i ].name !== r.name || original[ i ].color !== r.color || original[ i ].kind !== r.kind );
	const nameChanged = name.trim() !== pipeline.name;
	const dirty = stagesChanged || nameChanged || makeDefault;

	// Stage rules, in words.
	const problems = [];
	if ( ! rows.some( ( r ) => r.kind === 'open' ) ) {
		problems.push( __( 'Keep at least one Open stage.', 'rayetun-crm' ) );
	}
	if ( ! rows.some( ( r ) => r.kind === 'won' ) ) {
		problems.push( __( 'Keep at least one Won stage.', 'rayetun-crm' ) );
	}
	if ( ! rows.some( ( r ) => r.kind === 'lost' ) ) {
		problems.push( __( 'Keep at least one Lost stage.', 'rayetun-crm' ) );
	}
	if ( rows.some( ( r ) => ! r.name.trim() ) ) {
		problems.push( __( 'Every stage needs a name.', 'rayetun-crm' ) );
	}
	// Deals can only move to a stage that already exists (not a new row).
	const targets = rows.filter( ( r ) => r.id );
	if ( removed.some( ( x ) => ! targets.some( ( t ) => t.id === x.to ) ) ) {
		problems.push( __( 'Choose where the deals of each deleted stage go.', 'rayetun-crm' ) );
	}

	const update = ( key, patch ) => setRows( ( prev ) => prev.map( ( r ) => ( r.key === key ? { ...r, ...patch } : r ) ) );

	const move = ( index, delta, focusSelector ) => {
		const to = index + delta;
		if ( to < 0 || to >= rows.length ) {
			return;
		}
		const next = rows.slice();
		const [ row ] = next.splice( index, 1 );
		next.splice( to, 0, row );
		setRows( next );
		setLive( sprintf(
			/* translators: 1: stage name, 2: position, 3: number of stages. */
			__( '%1$s moved to position %2$d of %3$d.', 'rayetun-crm' ),
			row.name || __( 'Stage', 'rayetun-crm' ),
			to + 1,
			next.length
		) );
		// Keep focus on the same button of the moved row.
		if ( focusSelector ) {
			window.requestAnimationFrame( () => {
				const btn = listRef.current && listRef.current.querySelector( `[data-key="${ row.key }"] ${ focusSelector }` );
				if ( btn && ! btn.disabled ) {
					btn.focus();
				} else if ( listRef.current ) {
					const other = listRef.current.querySelector( `[data-key="${ row.key }"] .rtcrm-stagerow__name` );
					if ( other ) {
						other.focus();
					}
				}
			} );
		}
	};

	const addStage = () => {
		newKey++;
		const row = { key: `n${ newKey }`, id: 0, name: '', color: '#6366f1', kind: 'open', count: 0 };
		// New stages go before the first Won or Lost stage.
		const at = rows.findIndex( ( r ) => r.kind !== 'open' );
		const next = rows.slice();
		next.splice( at < 0 ? next.length : at, 0, row );
		setRows( next );
		window.requestAnimationFrame( () => {
			const input = listRef.current && listRef.current.querySelector( `[data-key="${ row.key }"] .rtcrm-stagerow__name` );
			if ( input ) {
				input.focus();
			}
		} );
	};

	const removeRow = ( row ) => {
		const index = rows.findIndex( ( r ) => r.key === row.key );
		const rest = rows.filter( ( r ) => r.key !== row.key );
		setRows( rest );
		// The button that had focus is gone: move focus to the delete button
		// of the row that took its place (or the one above), else "+ Add stage".
		const next = rest[ Math.min( index, rest.length - 1 ) ];
		window.requestAnimationFrame( () => {
			const btn = next && listRef.current && listRef.current.querySelector( `[data-key="${ next.key }"] .rtcrm-stagerow__del` );
			if ( btn && ! btn.disabled ) {
				btn.focus();
			} else if ( addRef.current ) {
				addRef.current.focus();
			}
		} );
		if ( row.id && row.count > 0 ) {
			setRemoved( ( prev ) => [ ...prev, { row, to: matchStage( row, rest.filter( ( r ) => r.id ) ) } ] );
		}
		setLive( sprintf(
			/* translators: %s: stage name. */
			__( 'Stage %s removed. It is deleted when you save.', 'rayetun-crm' ),
			row.name || __( 'Stage', 'rayetun-crm' )
		) );
	};

	const undoRemove = ( item ) => {
		setRemoved( ( prev ) => prev.filter( ( x ) => x !== item ) );
		setRows( ( prev ) => [ ...prev, item.row ] );
	};

	const save = async () => {
		if ( problems.length ) {
			return;
		}
		setSaving( true );
		setError( null );
		try {
			if ( nameChanged || makeDefault ) {
				const body = {};
				if ( nameChanged ) {
					body.name = name.trim();
				}
				if ( makeDefault ) {
					body.is_default = true;
				}
				await request( `pipelines/${ pipeline.id }`, 'PUT', body );
			}
			if ( stagesChanged ) {
				const reassign = {};
				removed.forEach( ( x ) => {
					reassign[ x.row.id ] = x.to;
				} );
				await request( `pipelines/${ pipeline.id }/stages`, 'PUT', {
					stages: rows.map( ( r ) => ( { id: r.id || 0, name: r.name.trim(), color: r.color, kind: r.kind } ) ),
					reassign,
				} );
			}
			onSaved();
		} catch ( err ) {
			setError( err.message || __( 'Could not save the pipeline.', 'rayetun-crm' ) );
			setSaving( false );
		}
	};

	// Drag and drop reorder (the Up/Down buttons do the same by keyboard).
	const onDrop = ( overKey ) => {
		if ( ! dragKey || dragKey === overKey ) {
			setDragKey( '' );
			return;
		}
		const from = rows.findIndex( ( r ) => r.key === dragKey );
		const to = rows.findIndex( ( r ) => r.key === overKey );
		setDragKey( '' );
		if ( from >= 0 && to >= 0 ) {
			move( from, to - from );
		}
	};

	return (
		<div className="rtcrm-slideover" role="dialog" aria-modal="true" aria-labelledby="rtcrm-pipeset-title">
			<div className="rtcrm-slideover__backdrop" onClick={ onClose } />
			<div className="rtcrm-slideover__panel rtcrm-slideover__panel--wide" ref={ dialogRef }>
				<header className="rtcrm-slideover__head">
					<h2 id="rtcrm-pipeset-title">{ __( 'Edit pipeline', 'rayetun-crm' ) }</h2>
					<button type="button" className="rtcrm-iconbtn" onClick={ onClose } aria-label={ __( 'Close', 'rayetun-crm' ) }>×</button>
				</header>

				<div className="rtcrm-slideover__body">
					{ error && <div className="rtcrm-inline-error" role="alert">{ error }</div> }

					<label className="rtcrm-field">
						<span>{ __( 'Name', 'rayetun-crm' ) } *</span>
						<input type="text" value={ name } onChange={ ( e ) => setName( e.target.value ) } maxLength={ 191 } />
					</label>

					{ pipeline.is_default ? (
						<p className="rtcrm-field-hint rtcrm-field-hint--flow">
							{ __( 'This is the default pipeline. Deals created without a pipeline, such as WooCommerce orders, go here.', 'rayetun-crm' ) }
						</p>
					) : (
						<label className="rtcrm-check rtcrm-pipeset__default">
							<input type="checkbox" checked={ makeDefault } onChange={ ( e ) => setMakeDefault( e.target.checked ) } />
							<span>{ __( 'Make this the default pipeline', 'rayetun-crm' ) }</span>
						</label>
					) }

					<h3 className="rtcrm-pipeset__h" id="rtcrm-pipeset-stages">{ __( 'Stages', 'rayetun-crm' ) }</h3>
					<p className="rtcrm-field-hint rtcrm-field-hint--flow">
						{ __( 'Drag a stage, or use the arrow buttons, to change the order. Won and Lost stages close a deal.', 'rayetun-crm' ) }
					</p>

					<ol className="rtcrm-stagelist" ref={ listRef } aria-labelledby="rtcrm-pipeset-stages">
						{ rows.map( ( r, i ) => (
							<li
								key={ r.key }
								data-key={ r.key }
								className={ 'rtcrm-stagerow' + ( dragKey === r.key ? ' is-dragging' : '' ) }
								onDragOver={ ( e ) => dragKey && e.preventDefault() }
								onDrop={ () => onDrop( r.key ) }
							>
								<span
									className="rtcrm-stagerow__grip"
									draggable
									onDragStart={ ( e ) => { setDragKey( r.key ); e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData( 'text/plain', r.key ); } }
									onDragEnd={ () => setDragKey( '' ) }
									aria-hidden="true"
									title={ __( 'Drag to reorder', 'rayetun-crm' ) }
								>⠿</span>
								<input
									type="color"
									className="rtcrm-stagerow__color"
									value={ /^#[0-9a-f]{6}$/i.test( r.color ) ? r.color : '#6b7280' }
									onChange={ ( e ) => update( r.key, { color: e.target.value } ) }
									aria-label={ sprintf(
										/* translators: %s: stage name. */
										__( 'Colour of %s', 'rayetun-crm' ),
										r.name || __( 'new stage', 'rayetun-crm' )
									) }
								/>
								<input
									type="text"
									className="rtcrm-stagerow__name"
									value={ r.name }
									maxLength={ 191 }
									onChange={ ( e ) => update( r.key, { name: e.target.value } ) }
									aria-label={ sprintf(
										/* translators: %d: stage position. */
										__( 'Name of stage %d', 'rayetun-crm' ),
										i + 1
									) }
									placeholder={ __( 'Stage name', 'rayetun-crm' ) }
								/>
								<select
									className="rtcrm-stagerow__kind"
									value={ r.kind }
									onChange={ ( e ) => update( r.key, { kind: e.target.value } ) }
									aria-label={ sprintf(
										/* translators: %s: stage name. */
										__( 'Type of %s', 'rayetun-crm' ),
										r.name || __( 'new stage', 'rayetun-crm' )
									) }
								>
									{ KINDS.map( ( k ) => <option key={ k.value } value={ k.value }>{ k.label }</option> ) }
								</select>
								<span className="rtcrm-stagerow__count" title={ __( 'Deals in this stage', 'rayetun-crm' ) }>
									{ r.id ? sprintf(
										/* translators: %d: number of deals. */
										_n( '%d deal', '%d deals', r.count, 'rayetun-crm' ),
										r.count
									) : __( 'New', 'rayetun-crm' ) }
								</span>
								<span className="rtcrm-stagerow__btns">
									<button
										type="button"
										className="rtcrm-iconbtn rtcrm-stagerow__up"
										onClick={ () => move( i, -1, '.rtcrm-stagerow__up' ) }
										disabled={ i === 0 }
										aria-label={ sprintf(
											/* translators: %s: stage name. */
											__( 'Move %s up', 'rayetun-crm' ),
											r.name || __( 'new stage', 'rayetun-crm' )
										) }
									>↑</button>
									<button
										type="button"
										className="rtcrm-iconbtn rtcrm-stagerow__down"
										onClick={ () => move( i, 1, '.rtcrm-stagerow__down' ) }
										disabled={ i === rows.length - 1 }
										aria-label={ sprintf(
											/* translators: %s: stage name. */
											__( 'Move %s down', 'rayetun-crm' ),
											r.name || __( 'new stage', 'rayetun-crm' )
										) }
									>↓</button>
									<button
										type="button"
										className="rtcrm-iconbtn rtcrm-stagerow__del"
										onClick={ () => removeRow( r ) }
										disabled={ rows.length <= 1 }
										aria-label={ sprintf(
											/* translators: %s: stage name. */
											__( 'Delete %s', 'rayetun-crm' ),
											r.name || __( 'new stage', 'rayetun-crm' )
										) }
									>×</button>
								</span>
							</li>
						) ) }
					</ol>

					<button type="button" className="rtcrm-btn rtcrm-btn--ghost" onClick={ addStage } ref={ addRef }>
						{ __( '+ Add stage', 'rayetun-crm' ) }
					</button>

					{ removed.length > 0 && (
						<div className="rtcrm-notice rtcrm-pipeset__moves">
							<strong>{ __( 'Deleted stages with deals', 'rayetun-crm' ) }</strong>
							<ul>
								{ removed.map( ( x ) => (
									<li key={ x.row.key }>
										<label className="rtcrm-pipeset__moveto">
											<span>
												{ sprintf(
													/* translators: 1: number of deals, 2: stage name. */
													_n( 'Move the %1$d deal in %2$s to', 'Move the %1$d deals in %2$s to', x.row.count, 'rayetun-crm' ),
													x.row.count,
													x.row.name
												) }
											</span>
											<select
												value={ x.to || '' }
												onChange={ ( e ) => setRemoved( ( prev ) => prev.map( ( y ) => ( y === x ? { ...y, to: parseInt( e.target.value, 10 ) || 0 } : y ) ) ) }
											>
												<option value="">{ __( '— Choose a stage —', 'rayetun-crm' ) }</option>
												{ targets.map( ( t ) => <option key={ t.key } value={ t.id }>{ t.name }</option> ) }
											</select>
										</label>
										<button type="button" className="rtcrm-linkbtn" onClick={ () => undoRemove( x ) }>{ __( 'Keep stage', 'rayetun-crm' ) }</button>
									</li>
								) ) }
							</ul>
						</div>
					) }

					{ problems.length > 0 && (
						<ul className="rtcrm-pipeset__problems" aria-live="polite">
							{ problems.map( ( p ) => <li key={ p }>{ p }</li> ) }
						</ul>
					) }

					<div className="rtcrm-sr-only" aria-live="polite">{ live }</div>

					<DeleteSection
						pipeline={ pipeline }
						stages={ stages }
						pipelines={ pipelines }
						open={ deleting }
						onOpen={ () => setDeleting( true ) }
						onCancel={ () => setDeleting( false ) }
						onDeleted={ onDeleted }
					/>
				</div>

				<footer className="rtcrm-slideover__foot">
					<div className="rtcrm-spacer" />
					<button type="button" className="rtcrm-btn rtcrm-btn--ghost" onClick={ onClose } disabled={ saving }>
						{ __( 'Cancel', 'rayetun-crm' ) }
					</button>
					<button
						type="button"
						className="rtcrm-btn rtcrm-btn--primary"
						onClick={ save }
						disabled={ saving || ! dirty || problems.length > 0 || ! name.trim() }
					>
						{ saving ? __( 'Saving…', 'rayetun-crm' ) : __( 'Save changes', 'rayetun-crm' ) }
					</button>
				</footer>
			</div>
		</div>
	);
}

/**
 * Delete the pipeline: refused for the default and the last pipeline. With
 * deals, choose to move them (stage by stage) to another pipeline, or to
 * delete them. Confirmed by typing the pipeline's name.
 */
function DeleteSection( { pipeline, stages, pipelines, open, onOpen, onCancel, onDeleted } ) {
	const others = pipelines.filter( ( p ) => p.id !== pipeline.id );
	const dealCount = stages.reduce( ( n, s ) => n + ( s.count || 0 ), 0 );
	const withDeals = stages.filter( ( s ) => s.count > 0 );
	const [ mode, setMode ] = useState( 'move' );
	const [ target, setTarget ] = useState( () => {
		const def = others.find( ( p ) => p.is_default ) || others[ 0 ];
		return def ? def.id : 0;
	} );
	const targetPipeline = others.find( ( p ) => p.id === target );
	const [ map, setMap ] = useState( {} );
	const [ confirmName, setConfirmName ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );
	const sectionRef = useRef( null );

	// Opening the section replaces the button that had focus: move focus to
	// its first control.
	useEffect( () => {
		if ( open && sectionRef.current ) {
			const first = sectionRef.current.querySelector( '.rtcrm-pipeset__delete input, .rtcrm-pipeset__delete select, .rtcrm-pipeset__delete button' );
			if ( first ) {
				first.focus();
			}
		}
	}, [ open ] );

	const mapped = ( s ) => ( map[ `${ target }:${ s.id }` ] || ( targetPipeline ? matchStage( s, targetPipeline.stages ) : 0 ) );

	let blocked = '';
	if ( pipeline.is_default ) {
		blocked = __( 'The default pipeline can’t be deleted. Make another pipeline the default first.', 'rayetun-crm' );
	} else if ( ! others.length ) {
		blocked = __( 'The last pipeline can’t be deleted.', 'rayetun-crm' );
	}

	const remove = async () => {
		setBusy( true );
		setError( null );
		const body = {};
		if ( dealCount > 0 ) {
			body.deals = mode;
			if ( mode === 'move' ) {
				body.pipeline_id = target;
				body.stage_map = {};
				withDeals.forEach( ( s ) => {
					body.stage_map[ s.id ] = mapped( s );
				} );
			}
		}
		try {
			await request( `pipelines/${ pipeline.id }`, 'DELETE', body );
			onDeleted();
		} catch ( err ) {
			setError( err.message || __( 'Could not delete the pipeline.', 'rayetun-crm' ) );
			setBusy( false );
		}
	};

	return (
		<section className="rtcrm-pipeset__danger" aria-labelledby="rtcrm-pipeset-delete" ref={ sectionRef }>
			<h3 className="rtcrm-pipeset__h" id="rtcrm-pipeset-delete">{ __( 'Delete pipeline', 'rayetun-crm' ) }</h3>
			{ blocked && <p className="rtcrm-sub">{ blocked }</p> }
			{ ! blocked && ! open && (
				<button type="button" className="rtcrm-btn rtcrm-btn--danger" onClick={ onOpen }>
					{ __( 'Delete this pipeline…', 'rayetun-crm' ) }
				</button>
			) }
			{ ! blocked && open && (
				<div className="rtcrm-pipeset__delete">
					{ error && <div className="rtcrm-inline-error" role="alert">{ error }</div> }
					{ dealCount === 0 ? (
						<p className="rtcrm-sub">{ __( 'This pipeline has no deals.', 'rayetun-crm' ) }</p>
					) : (
						<fieldset className="rtcrm-segmented">
							<legend>
								{ sprintf(
									/* translators: %d: number of deals. */
									_n( 'What happens to its %d deal?', 'What happens to its %d deals?', dealCount, 'rayetun-crm' ),
									dealCount
								) }
							</legend>
							<label className="rtcrm-check">
								<input type="radio" name="rtcrm-pipedel-mode" checked={ mode === 'move' } onChange={ () => setMode( 'move' ) } />
								<span>{ __( 'Move them to another pipeline', 'rayetun-crm' ) }</span>
							</label>
							<label className="rtcrm-check">
								<input type="radio" name="rtcrm-pipedel-mode" checked={ mode === 'delete' } onChange={ () => setMode( 'delete' ) } />
								<span>{ __( 'Delete them, with their tasks and history', 'rayetun-crm' ) }</span>
							</label>
						</fieldset>
					) }

					{ dealCount > 0 && mode === 'move' && (
						<>
							<label className="rtcrm-field">
								<span>{ __( 'Move deals to', 'rayetun-crm' ) }</span>
								<select value={ String( target ) } onChange={ ( e ) => setTarget( parseInt( e.target.value, 10 ) ) }>
									{ others.map( ( p ) => <option key={ p.id } value={ String( p.id ) }>{ p.name }</option> ) }
								</select>
							</label>
							{ targetPipeline && (
								<table className="rtcrm-table rtcrm-pipeset__map">
									<thead>
										<tr>
											<th scope="col">{ __( 'Deals in', 'rayetun-crm' ) }</th>
											<th scope="col">{ __( 'Go to stage', 'rayetun-crm' ) }</th>
										</tr>
									</thead>
									<tbody>
										{ withDeals.map( ( s ) => (
											<tr key={ s.id }>
												<td>
													{ sprintf(
														/* translators: 1: stage name, 2: number of deals. */
														__( '%1$s (%2$d)', 'rayetun-crm' ),
														s.name,
														s.count
													) }
												</td>
												<td>
													<select
														value={ String( mapped( s ) ) }
														onChange={ ( e ) => setMap( ( m ) => ( { ...m, [ `${ target }:${ s.id }` ]: parseInt( e.target.value, 10 ) } ) ) }
														aria-label={ sprintf(
															/* translators: %s: stage name. */
															__( 'Stage for the deals in %s', 'rayetun-crm' ),
															s.name
														) }
													>
														{ targetPipeline.stages.map( ( t ) => <option key={ t.id } value={ String( t.id ) }>{ t.name }</option> ) }
													</select>
												</td>
											</tr>
										) ) }
									</tbody>
								</table>
							) }
						</>
					) }

					<label className="rtcrm-field">
						<span>
							{ sprintf(
								/* translators: %s: pipeline name. */
								__( 'Type “%s” to confirm', 'rayetun-crm' ),
								pipeline.name
							) }
						</span>
						<input type="text" value={ confirmName } onChange={ ( e ) => setConfirmName( e.target.value ) } autoComplete="off" />
					</label>

					<div className="rtcrm-notice__actions">
						<button type="button" className="rtcrm-btn rtcrm-btn--ghost" onClick={ onCancel } disabled={ busy }>{ __( 'Cancel', 'rayetun-crm' ) }</button>
						<button
							type="button"
							className="rtcrm-btn rtcrm-btn--danger"
							onClick={ remove }
							disabled={ busy || confirmName.trim() !== pipeline.name || ( dealCount > 0 && mode === 'move' && ! target ) }
						>
							{ busy ? __( 'Deleting…', 'rayetun-crm' ) : __( 'Delete pipeline', 'rayetun-crm' ) }
						</button>
					</div>
				</div>
			) }
		</section>
	);
}
