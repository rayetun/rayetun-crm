/**
 * Slide-over panel for creating and editing a deal, with its activity log.
 */
import { useState, useEffect } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { request } from '../lib/api';
import useDialog from '../lib/use-dialog';
import Timeline from './timeline';
import LogActivity from './log-activity';

function toForm( deal, stageId ) {
	if ( ! deal ) {
		return {
			title: '',
			value: '',
			currency: '$',
			close_date: '',
			probability: 0,
			stage_id: stageId || 0,
			description: '',
			contact_id: 0,
		};
	}

	return {
		title: deal.title || '',
		value: deal.value || '',
		currency: deal.currency || '$',
		close_date: deal.close_date || '',
		probability: deal.probability || 0,
		stage_id: deal.stage_id || stageId || 0,
		description: deal.description || '',
		contact_id: deal.contacts && deal.contacts[ 0 ] ? deal.contacts[ 0 ].id : 0,
	};
}

// First open stage of a list (deals moved to another pipeline land there).
function firstOpenStage( list ) {
	const open = list.find( ( s ) => ! s.is_won && ! s.is_lost );
	return open || list[ 0 ] || null;
}

export default function DealPanel( { deal, stageId, pipelineId, stages, pipelines = [], contacts, canEdit, canManage = false, onClose, onSaved, onDeleted } ) {
	const isNew = ! deal || ! deal.id;
	const [ form, setForm ] = useState( toForm( deal, stageId ) );
	const [ pipeline, setPipeline ] = useState( pipelineId );
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( null );
	const dialogRef = useDialog( onClose );
	const [ activities, setActivities ] = useState( [] );
	const [ logOpen, setLogOpen ] = useState( false );
	const [ deletingId, setDeletingId ] = useState( 0 );

	useEffect( () => {
		setForm( toForm( deal, stageId ) );
		setPipeline( pipelineId );
		setError( null );
		setLogOpen( false );
		setActivities( [] );
		if ( deal && deal.id ) {
			request( `deals/${ deal.id }/activities`, 'GET' )
				.then( ( items ) => setActivities( Array.isArray( items ) ? items : [] ) )
				.catch( () => setActivities( [] ) );
		}
	}, [ deal, stageId, pipelineId ] );

	// Stage options follow the chosen pipeline. The board's own stages are
	// the freshest for the current one; others come from the pipeline list.
	const other = pipelines.find( ( p ) => p.id === pipeline );
	const stageOptions = pipeline === pipelineId || ! other ? stages : ( other.stages || [] );

	const changePipeline = ( e ) => {
		const id = parseInt( e.target.value, 10 );
		const target = pipelines.find( ( p ) => p.id === id );
		const list = id === pipelineId || ! target ? stages : ( target.stages || [] );
		let stage = firstOpenStage( list );
		if ( id === pipelineId && deal && deal.stage_id ) {
			stage = { id: deal.stage_id };
		} else if ( id === pipelineId && ! deal && stageId ) {
			stage = { id: stageId };
		}
		setPipeline( id );
		setForm( ( p ) => ( { ...p, stage_id: stage ? stage.id : 0 } ) );
	};

	// Logged entries also go on this contact's timeline (the deal's first contact).
	const firstContact = deal && deal.contacts && deal.contacts[ 0 ] ? deal.contacts[ 0 ] : null;

	const deleteEntry = async ( a ) => {
		const msg = a.type === 'logged_activity' && a.data.task_id
			? __( 'Delete this logged activity? Its follow-up task stays on your task list.', 'rayetun-crm' )
			: __( 'Delete this entry? This cannot be undone.', 'rayetun-crm' );
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( msg ) ) {
			return;
		}
		setDeletingId( a.id );
		setError( null );
		try {
			await request( `activities/${ a.id }`, 'DELETE' );
			setActivities( ( prev ) => prev.filter( ( x ) => x.id !== a.id ) );
		} catch ( err ) {
			setError( err.message || __( 'Could not delete the entry.', 'rayetun-crm' ) );
		} finally {
			setDeletingId( 0 );
		}
	};

	const set = ( key ) => ( e ) => setForm( ( p ) => ( { ...p, [ key ]: e.target.value } ) );

	const save = async () => {
		setSaving( true );
		setError( null );

		const body = {
			title: form.title,
			value: form.value === '' ? 0 : form.value,
			currency: form.currency,
			close_date: form.close_date,
			probability: form.probability,
			stage_id: parseInt( form.stage_id, 10 ),
			pipeline_id: pipeline,
			description: form.description,
			contact_ids: form.contact_id ? [ parseInt( form.contact_id, 10 ) ] : [],
		};

		try {
			const saved = isNew
				? await request( 'deals', 'POST', body )
				: await request( `deals/${ deal.id }`, 'PUT', body );
			onSaved( saved );
		} catch ( err ) {
			setError( err.message || __( 'Could not save the deal.', 'rayetun-crm' ) );
		} finally {
			setSaving( false );
		}
	};

	const remove = async () => {
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( __( 'Delete this deal? This cannot be undone.', 'rayetun-crm' ) ) ) {
			return;
		}
		setSaving( true );
		try {
			await request( `deals/${ deal.id }`, 'DELETE' );
			onDeleted( deal.id );
		} catch ( err ) {
			setError( err.message || __( 'Could not delete the deal.', 'rayetun-crm' ) );
			setSaving( false );
		}
	};

	return (
		<div className="rtcrm-slideover" role="dialog" aria-modal="true" aria-labelledby="rtcrm-deal-title">
			<div className="rtcrm-slideover__backdrop" onClick={ onClose } />
			<div className="rtcrm-slideover__panel" ref={ dialogRef }>
				<header className="rtcrm-slideover__head">
					<h2 id="rtcrm-deal-title">{ isNew ? __( 'New deal', 'rayetun-crm' ) : ( form.title || __( 'Edit deal', 'rayetun-crm' ) ) }</h2>
					<button className="rtcrm-iconbtn" onClick={ onClose } aria-label={ __( 'Close', 'rayetun-crm' ) }>×</button>
				</header>

				<div className="rtcrm-slideover__body">
					{ error && <div className="rtcrm-inline-error" role="alert">{ error }</div> }

					<label className="rtcrm-field">
						<span>{ __( 'Deal title', 'rayetun-crm' ) } *</span>
						<input type="text" value={ form.title } onChange={ set( 'title' ) } />
					</label>

					<div className="rtcrm-field-row">
						<label className="rtcrm-field">
							<span>{ __( 'Value', 'rayetun-crm' ) }</span>
							<input type="number" step="0.01" value={ form.value } onChange={ set( 'value' ) } />
						</label>
						<label className="rtcrm-field" style={ { flex: '0 0 90px' } }>
							<span>{ __( 'Currency', 'rayetun-crm' ) }</span>
							<input type="text" value={ form.currency } onChange={ set( 'currency' ) } maxLength={ 4 } />
						</label>
					</div>

					{ pipelines.length > 1 && (
						<label className="rtcrm-field">
							<span>{ __( 'Pipeline', 'rayetun-crm' ) }</span>
							<select value={ pipeline } onChange={ changePipeline }>
								{ pipelines.map( ( p ) => (
									<option key={ p.id } value={ p.id }>{ p.name }</option>
								) ) }
							</select>
						</label>
					) }

					<div className="rtcrm-field-row">
						<label className="rtcrm-field">
							<span>{ __( 'Stage', 'rayetun-crm' ) }</span>
							<select value={ form.stage_id } onChange={ set( 'stage_id' ) }>
								{ stageOptions.map( ( s ) => (
									<option key={ s.id } value={ s.id }>{ s.name }</option>
								) ) }
							</select>
						</label>
						<label className="rtcrm-field">
							<span>{ __( 'Probability %', 'rayetun-crm' ) }</span>
							<input type="number" min="0" max="100" value={ form.probability } onChange={ set( 'probability' ) } />
						</label>
					</div>

					<div className="rtcrm-field-row">
						<label className="rtcrm-field">
							<span>{ __( 'Expected close', 'rayetun-crm' ) }</span>
							<input type="date" value={ form.close_date || '' } onChange={ set( 'close_date' ) } />
						</label>
						<label className="rtcrm-field">
							<span>{ __( 'Contact', 'rayetun-crm' ) }</span>
							<select value={ form.contact_id } onChange={ set( 'contact_id' ) }>
								<option value={ 0 }>{ __( '— None —', 'rayetun-crm' ) }</option>
								{ contacts.map( ( c ) => (
									<option key={ c.id } value={ c.id }>{ c.full_name }</option>
								) ) }
							</select>
						</label>
					</div>

					<label className="rtcrm-field">
						<span>{ __( 'Notes', 'rayetun-crm' ) }</span>
						<textarea rows={ 4 } value={ form.description } onChange={ set( 'description' ) } />
					</label>

					{ ! isNew && (
						<section className="rtcrm-dealactivity" aria-labelledby="rtcrm-deal-activity-title">
							<div className="rtcrm-activity__bar">
								<h3 id="rtcrm-deal-activity-title">{ __( 'Activity', 'rayetun-crm' ) }</h3>
								{ canEdit && (
									<button type="button" className="rtcrm-btn rtcrm-btn--ghost" onClick={ () => setLogOpen( true ) }>
										{ __( '+ Log activity', 'rayetun-crm' ) }
									</button>
								) }
							</div>
							{ activities.length === 0 ? (
								<p className="rtcrm-sub">{ __( 'Nothing logged on this deal yet.', 'rayetun-crm' ) }</p>
							) : (
								<Timeline items={ activities } onDelete={ canEdit ? deleteEntry : null } busyId={ deletingId } />
							) }
						</section>
					) }
				</div>

				<footer className="rtcrm-slideover__foot">
					{ ! isNew && canManage && (
						<button className="rtcrm-btn rtcrm-btn--danger" onClick={ remove } disabled={ saving }>
							{ __( 'Delete', 'rayetun-crm' ) }
						</button>
					) }
					<div className="rtcrm-spacer" />
					<button className="rtcrm-btn rtcrm-btn--ghost" onClick={ onClose } disabled={ saving }>
						{ __( 'Cancel', 'rayetun-crm' ) }
					</button>
					{ canEdit && (
						<button className="rtcrm-btn rtcrm-btn--primary" onClick={ save } disabled={ saving || ! form.title.trim() }>
							{ saving ? __( 'Saving…', 'rayetun-crm' ) : __( 'Save deal', 'rayetun-crm' ) }
						</button>
					) }
				</footer>
			</div>

			{ logOpen && ! isNew && (
				<LogActivity
					path={ `deals/${ deal.id }/activities` }
					targetName={ firstContact
						? sprintf(
							/* translators: 1: deal title, 2: contact name. */
							__( '%1$s · also on %2$s’s timeline', 'rayetun-crm' ),
							deal.title,
							firstContact.name
						)
						: deal.title }
					onClose={ () => setLogOpen( false ) }
					onLogged={ ( res ) => {
						setLogOpen( false );
						setActivities( Array.isArray( res.items ) ? res.items : [] );
					} }
				/>
			) }
		</div>
	);
}
