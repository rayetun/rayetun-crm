/**
 * Slide-over panel for viewing, creating and editing a contact, with a details
 * form and an activity timeline (notes + system events).
 */
import { useState, useEffect, useRef } from '@wordpress/element';
import { __, sprintf, _n } from '@wordpress/i18n';
import { request, fetchCollection } from '../lib/api';
import useDialog from '../lib/use-dialog';
import Timeline from './timeline';
import LogActivity from './log-activity';

const STATUSES = [ 'lead', 'prospect', 'client', 'inactive', 'archived' ];

const HEAT_LABELS = {
	cold: __( 'Cold', 'rayetun-crm' ),
	warm: __( 'Warm', 'rayetun-crm' ),
	hot: __( 'Hot', 'rayetun-crm' ),
	very_hot: __( 'Very hot', 'rayetun-crm' ),
};

/**
 * Whole days between an ISO-ish datetime and now (never negative).
 *
 * @param {string} iso A 'YYYY-MM-DD HH:MM:SS' or ISO datetime string.
 * @return {number} Days elapsed.
 */
function daysSince( iso ) {
	if ( ! iso ) {
		return 0;
	}
	const then = new Date( String( iso ).replace( ' ', 'T' ) ).getTime();
	if ( isNaN( then ) ) {
		return 0;
	}
	return Math.max( 0, Math.floor( ( Date.now() - then ) / 86400000 ) );
}

const BLANK = {
	first_name: '',
	last_name: '',
	email: '',
	phone: '',
	company: '',
	website: '',
	linkedin: '',
	status: 'lead',
	source: '',
	star: false,
	tags: [],
	custom: {},
};

function toForm( contact ) {
	if ( ! contact ) {
		return { ...BLANK, custom: {} };
	}

	return {
		first_name: contact.first_name || '',
		last_name: contact.last_name || '',
		email: contact.email || '',
		phone: contact.phone || '',
		company: contact.company || '',
		website: contact.website || '',
		linkedin: contact.linkedin || '',
		status: contact.status || 'lead',
		source: contact.source || '',
		star: !! contact.star,
		tags: ( contact.tags || [] ).map( ( t ) => t.name ),
		custom: { ...( contact.custom || {} ) },
	};
}

/**
 * Renders one custom field input bound to form.custom[field_key].
 *
 * @param {Object}   field    Field definition.
 * @param {string}   value    Current value.
 * @param {Function} onChange Change handler receiving the new value.
 * @return {JSX.Element} The input control.
 */
function CustomFieldInput( { field, value, onChange } ) {
	if ( field.type === 'checkbox' ) {
		return (
			<label className="rtcrm-check">
				<input
					type="checkbox"
					checked={ value === '1' || value === true }
					onChange={ ( e ) => onChange( e.target.checked ? '1' : '0' ) }
				/>
				<span>{ field.label }</span>
			</label>
		);
	}

	return (
		<label className="rtcrm-field">
			<span>{ field.label }</span>
			{ field.type === 'select' ? (
				<select value={ value || '' } onChange={ ( e ) => onChange( e.target.value ) }>
					<option value="">{ '—' }</option>
					{ field.options.map( ( o ) => (
						<option key={ o } value={ o }>{ o }</option>
					) ) }
				</select>
			) : (
				<input
					type={ field.type === 'number' ? 'number' : field.type === 'date' ? 'date' : field.type === 'url' ? 'url' : 'text' }
					value={ value || '' }
					onChange={ ( e ) => onChange( e.target.value ) }
				/>
			) }
		</label>
	);
}

function cap( s ) {
	return s ? s.charAt( 0 ).toUpperCase() + s.slice( 1 ) : s;
}


/**
 * Lists what a merge moves, e.g. "3 activities, 1 task, 2 deals".
 *
 * @param {Object} moves Counts from the merge preview.
 * @return {string} Comma-separated summary, or '' when nothing moves.
 */
function movesSummary( moves ) {
	const parts = [];
	const add = ( n, text ) => n > 0 && parts.push( sprintf( text, n ) );
	/* translators: %d: number of activities. */
	add( moves.activities, _n( '%d activity', '%d activities', moves.activities, 'rayetun-crm' ) );
	/* translators: %d: number of tasks. */
	add( moves.tasks, _n( '%d task', '%d tasks', moves.tasks, 'rayetun-crm' ) );
	/* translators: %d: number of deals. */
	add( moves.deals, _n( '%d deal', '%d deals', moves.deals, 'rayetun-crm' ) );
	/* translators: %d: number of tags. */
	add( moves.tags, _n( '%d tag', '%d tags', moves.tags, 'rayetun-crm' ) );
	/* translators: %d: number of logged emails. */
	add( moves.emails, _n( '%d email', '%d emails', moves.emails, 'rayetun-crm' ) );
	return parts.join( ', ' );
}

export default function ContactPanel( { contact, canEdit, canManage = false, canEmail = true, fields = [], onClose, onSaved, onDeleted, onOpenContact, onChanged } ) {
	const isNew = ! contact || ! contact.id;
	const dialogRef = useDialog( onClose );
	const [ tab, setTab ] = useState( 'details' );
	const [ form, setForm ] = useState( toForm( contact ) );
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( null );

	// Possible duplicates by website/company, looked up while there is no email.
	const [ similar, setSimilar ] = useState( [] );
	// Email conflict on a new contact: the contact that already has the email.
	const [ duplicateOf, setDuplicateOf ] = useState( null );
	// Email conflict on a saved contact: the merge preview to confirm.
	const [ mergeOffer, setMergeOffer ] = useState( null );
	const [ merging, setMerging ] = useState( false );
	const mergeCancelRef = useRef( null );

	const [ activities, setActivities ] = useState( [] );
	const [ loadingActivity, setLoadingActivity ] = useState( false );
	const [ note, setNote ] = useState( '' );
	const [ postingNote, setPostingNote ] = useState( false );
	const [ logOpen, setLogOpen ] = useState( false );
	const [ contactDeals, setContactDeals ] = useState( null );
	const [ deletingId, setDeletingId ] = useState( 0 );
	const [ dates, setDates ] = useState( {
		last_contacted: contact ? contact.last_contacted : null,
		last_reply: contact ? contact.last_reply : null,
	} );

	const [ templates, setTemplates ] = useState( [] );
	const [ compose, setCompose ] = useState( false );
	const [ emailSubject, setEmailSubject ] = useState( '' );
	const [ emailBody, setEmailBody ] = useState( '' );
	const [ sendingEmail, setSendingEmail ] = useState( false );
	const [ woo, setWoo ] = useState( null );
	const [ subStatus, setSubStatus ] = useState( contact && contact.email_status ? contact.email_status : 'subscribed' );
	const [ subSaving, setSubSaving ] = useState( false );

	useEffect( () => {
		setForm( toForm( contact ) );
		setError( null );
		setDuplicateOf( null );
		setMergeOffer( null );
		setTab( 'details' );
		setLogOpen( false );
		setContactDeals( null );
		setDates( {
			last_contacted: contact ? contact.last_contacted : null,
			last_reply: contact ? contact.last_reply : null,
		} );
		setWoo( null );
		setSubStatus( contact && contact.email_status ? contact.email_status : 'subscribed' );
		if ( contact && contact.id ) {
			request( `contacts/${ contact.id }/woo`, 'GET' ).then( setWoo ).catch( () => setWoo( null ) );
		}
	}, [ contact ] );

	// Warn (never block) about a possible duplicate when the contact has no
	// email to deduplicate on: same website domain or same company name.
	useEffect( () => {
		if ( form.email.trim() || ( ! form.website.trim() && ! form.company.trim() ) ) {
			setSimilar( [] );
			return undefined;
		}
		const t = setTimeout( () => {
			fetchCollection( 'contacts/similar', {
				website: form.website.trim(),
				company: form.company.trim(),
				exclude_id: isNew ? 0 : contact.id,
			} )
				.then( ( res ) => setSimilar( Array.isArray( res.items ) ? res.items : [] ) )
				.catch( () => setSimilar( [] ) );
		}, 500 );
		return () => clearTimeout( t );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ form.email, form.website, form.company ] );

	// Move focus into the merge prompt when it appears (Cancel is the safe default).
	useEffect( () => {
		if ( mergeOffer && mergeCancelRef.current ) {
			mergeCancelRef.current.focus();
		}
	}, [ mergeOffer ] );

	const loadActivities = () => {
		if ( isNew ) {
			return;
		}
		setLoadingActivity( true );
		fetchCollection( `contacts/${ contact.id }/activities` )
			.then( ( res ) => setActivities( res.items ) )
			.catch( () => setActivities( [] ) )
			.finally( () => setLoadingActivity( false ) );
	};

	useEffect( () => {
		if ( tab === 'activity' ) {
			loadActivities();
			if ( ! isNew && contactDeals === null ) {
				request( `contacts/${ contact.id }/deals`, 'GET' )
					.then( ( d ) => setContactDeals( Array.isArray( d ) ? d : [] ) )
					.catch( () => setContactDeals( [] ) );
			}
			request( 'email-templates', 'GET' )
				.then( ( tpls ) => setTemplates( Array.isArray( tpls ) ? tpls : [] ) )
				.catch( () => setTemplates( [] ) );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ tab ] );

	const applyTemplate = ( id ) => {
		const t = templates.find( ( x ) => x.id === id );
		if ( t ) {
			setEmailSubject( t.subject );
			setEmailBody( t.body );
		}
	};

	const sendEmail = async () => {
		if ( ! emailSubject.trim() || ! emailBody.trim() ) {
			return;
		}
		setSendingEmail( true );
		setError( null );
		try {
			await request( `contacts/${ contact.id }/email`, 'POST', { subject: emailSubject, body: emailBody } );
			setCompose( false );
			setEmailSubject( '' );
			setEmailBody( '' );
			loadActivities();
		} catch ( err ) {
			setError( err.message || __( 'Could not send the email.', 'rayetun-crm' ) );
		} finally {
			setSendingEmail( false );
		}
	};

	// Flip email consent. For a saved contact this persists immediately (like a
	// CRM subscription switch); for a new one it is remembered and written on save.
	const toggleSubscription = async () => {
		if ( ! canEdit || subSaving ) {
			return;
		}
		const next = subStatus === 'subscribed' ? 'unsubscribed' : 'subscribed';
		const previous = subStatus;
		setSubStatus( next );

		if ( isNew ) {
			return;
		}

		setSubSaving( true );
		try {
			await request( `contacts/${ contact.id }`, 'PUT', { email_status: next } );
		} catch ( err ) {
			setSubStatus( previous );
			setError( err.message || __( 'Could not update the subscription.', 'rayetun-crm' ) );
		} finally {
			setSubSaving( false );
		}
	};

	const set = ( key ) => ( e ) => {
		const value = e.target.type === 'checkbox' ? e.target.checked : e.target.value;
		setForm( ( prev ) => ( { ...prev, [ key ]: value } ) );
	};

	const setCustom = ( key, value ) =>
		setForm( ( prev ) => ( { ...prev, custom: { ...prev.custom, [ key ]: value } } ) );

	const buildBody = () => ( {
		...form,
		email_status: subStatus,
		tags: ( '' + ( Array.isArray( form.tags ) ? form.tags.join( ',' ) : form.tags ) )
			.split( ',' )
			.map( ( t ) => t.trim() )
			.filter( Boolean ),
		custom: form.custom,
	} );

	// The email belongs to another contact: offer to merge (saved contact) or
	// to open the existing one (new contact).
	const handleDuplicate = async ( err ) => {
		const existingId = err.data && err.data.existing_id;
		if ( ! existingId ) {
			return false;
		}

		if ( isNew ) {
			setDuplicateOf( { id: existingId, name: err.data.existing_name } );
			setError( err.message );
			return true;
		}

		if ( ! canManage ) {
			setError( `${ err.message } ${ __( 'Ask an administrator to merge these contacts.', 'rayetun-crm' ) }` );
			return true;
		}

		try {
			const preview = await request( `contacts/${ contact.id }/merge?into=${ existingId }`, 'GET' );
			setMergeOffer( { ...preview, ownerName: err.data.existing_name } );
		} catch ( previewErr ) {
			setError( previewErr.message || err.message );
		}
		return true;
	};

	const save = async () => {
		setSaving( true );
		setError( null );
		setDuplicateOf( null );
		setMergeOffer( null );

		const body = buildBody();

		try {
			const saved = isNew
				? await request( 'contacts', 'POST', body )
				: await request( `contacts/${ contact.id }`, 'PUT', body );
			onSaved( saved );
		} catch ( err ) {
			if ( ! ( err.code === 'rayetun_crm_duplicate_email' && ( await handleDuplicate( err ) ) ) ) {
				setError( err.message || __( 'Could not save the contact.', 'rayetun-crm' ) );
			}
		} finally {
			setSaving( false );
		}
	};

	// Save this contact's other edits (not the conflicting email), then merge.
	// The server keeps the older contact and fills its empty fields, so the
	// kept contact ends up with the email either way.
	const confirmMerge = async () => {
		setMerging( true );
		setError( null );
		try {
			const { email, ...rest } = buildBody(); // eslint-disable-line no-unused-vars
			await request( `contacts/${ contact.id }`, 'PUT', rest );
			const kept = await request( `contacts/${ contact.id }/merge`, 'POST', { into: mergeOffer.remove.id === contact.id ? mergeOffer.keep.id : mergeOffer.remove.id } );
			setMergeOffer( null );
			onSaved( kept );
		} catch ( err ) {
			setError( err.message || __( 'Could not merge the contacts.', 'rayetun-crm' ) );
		} finally {
			setMerging( false );
		}
	};

	const openContact = async ( id ) => {
		if ( ! onOpenContact ) {
			return;
		}
		try {
			onOpenContact( await request( `contacts/${ id }`, 'GET' ) );
		} catch ( err ) {
			setError( err.message || __( 'Could not open that contact.', 'rayetun-crm' ) );
		}
	};

	const remove = async () => {
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( __( 'Delete this contact? This cannot be undone.', 'rayetun-crm' ) ) ) {
			return;
		}
		setSaving( true );
		try {
			await request( `contacts/${ contact.id }`, 'DELETE' );
			onDeleted( contact.id );
		} catch ( err ) {
			setError( err.message || __( 'Could not delete the contact.', 'rayetun-crm' ) );
			setSaving( false );
		}
	};

	const addNote = async () => {
		if ( ! note.trim() ) {
			return;
		}
		setPostingNote( true );
		try {
			const items = await request( `contacts/${ contact.id }/notes`, 'POST', { content: note } );
			setActivities( items );
			setNote( '' );
		} catch ( err ) {
			setError( err.message || __( 'Could not add the note.', 'rayetun-crm' ) );
		} finally {
			setPostingNote( false );
		}
	};

	const syncDates = ( c ) => {
		if ( c ) {
			setDates( { last_contacted: c.last_contacted, last_reply: c.last_reply } );
		}
		if ( onChanged ) {
			onChanged();
		}
	};

	const onLogged = ( res ) => {
		setLogOpen( false );
		loadActivities();
		syncDates( res && res.contact );
	};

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
			const res = await request( `activities/${ a.id }`, 'DELETE' );
			setActivities( ( prev ) => prev.filter( ( x ) => x.id !== a.id ) );
			syncDates( res && res.contact );
		} catch ( err ) {
			setError( err.message || __( 'Could not delete the entry.', 'rayetun-crm' ) );
		} finally {
			setDeletingId( 0 );
		}
	};

	const shortDate = ( v ) => ( v ? v.slice( 0, 10 ) : '—' );

	const tagsValue = Array.isArray( form.tags ) ? form.tags.join( ', ' ) : form.tags;

	return (
		<div className="rtcrm-slideover" role="dialog" aria-modal="true" aria-labelledby="rtcrm-contact-title">
			<div className="rtcrm-slideover__backdrop" onClick={ onClose } />
			<div className="rtcrm-slideover__panel" ref={ dialogRef }>
				<header className="rtcrm-slideover__head">
					<h2 id="rtcrm-contact-title">
						{ isNew
							? __( 'New contact', 'rayetun-crm' )
							: form.first_name || form.last_name
								? `${ form.first_name } ${ form.last_name }`.trim()
								: contact.full_name || __( 'Edit contact', 'rayetun-crm' ) }
					</h2>
					<button className="rtcrm-iconbtn" onClick={ onClose } aria-label={ __( 'Close', 'rayetun-crm' ) }>
						×
					</button>
				</header>

				{ ! isNew && (
					<div className="rtcrm-tabs">
						<button
							className={ 'rtcrm-tab' + ( tab === 'details' ? ' is-active' : '' ) }
							onClick={ () => setTab( 'details' ) }
						>
							{ __( 'Details', 'rayetun-crm' ) }
						</button>
						<button
							className={ 'rtcrm-tab' + ( tab === 'activity' ? ' is-active' : '' ) }
							onClick={ () => setTab( 'activity' ) }
						>
							{ __( 'Activity', 'rayetun-crm' ) }
						</button>
					</div>
				) }

				<div className="rtcrm-slideover__body">
					{ error && (
						<div className="rtcrm-inline-error" role="alert">
							{ error }
							{ duplicateOf && onOpenContact && (
								<>
									{ ' ' }
									<button type="button" className="rtcrm-linkbtn" onClick={ () => openContact( duplicateOf.id ) }>
										{ sprintf(
											/* translators: %s: contact name. */
											__( 'Open %s', 'rayetun-crm' ),
											duplicateOf.name
										) }
									</button>
								</>
							) }
						</div>
					) }

					{ mergeOffer && (
						<div className="rtcrm-notice rtcrm-notice--merge" role="group" aria-labelledby="rtcrm-merge-title">
							<strong id="rtcrm-merge-title">
								{ sprintf(
									/* translators: %s: name of the contact that already has the email. */
									__( 'This email already belongs to %s. Merge the two contacts?', 'rayetun-crm' ),
									mergeOffer.ownerName || mergeOffer.keep.full_name
								) }
							</strong>
							<p>
								{ sprintf(
									/* translators: 1: contact that is kept, 2: contact that is deleted. */
									__( '%1$s will be kept and %2$s will be deleted.', 'rayetun-crm' ),
									mergeOffer.keep.full_name,
									mergeOffer.remove.full_name
								) }
								{ movesSummary( mergeOffer.moves ) && ' ' + sprintf(
									/* translators: 1: what moves, e.g. "3 activities, 1 task", 2: contact name. */
									__( 'Moves %1$s to %2$s.', 'rayetun-crm' ),
									movesSummary( mergeOffer.moves ),
									mergeOffer.keep.full_name
								) }
							</p>
							<p className="rtcrm-sub">
								{ __( 'Empty fields on the kept contact are filled in from the other one. This cannot be undone.', 'rayetun-crm' ) }
							</p>
							<div className="rtcrm-notice__actions">
								<button ref={ mergeCancelRef } type="button" className="rtcrm-btn rtcrm-btn--ghost" onClick={ () => setMergeOffer( null ) } disabled={ merging }>
									{ __( 'Cancel', 'rayetun-crm' ) }
								</button>
								<button type="button" className="rtcrm-btn rtcrm-btn--primary" onClick={ confirmMerge } disabled={ merging }>
									{ merging ? __( 'Merging…', 'rayetun-crm' ) : __( 'Merge contacts', 'rayetun-crm' ) }
								</button>
							</div>
						</div>
					) }

					{ tab === 'details' && (
						<>
							{ ! isNew && contact && (
								<div className="rtcrm-chero">
									<div className="rtcrm-chero__tiles">
										<div className="rtcrm-ctile">
											<span className="rtcrm-ctile__label">{ __( 'Lead score', 'rayetun-crm' ) }</span>
											<span className="rtcrm-ctile__value">
												<span className={ `rtcrm-heat rtcrm-heat--${ contact.heat }` } />
												{ contact.lead_score }
											</span>
											<span className="rtcrm-ctile__sub">{ HEAT_LABELS[ contact.heat ] || '' }</span>
										</div>
										<div className="rtcrm-ctile">
											<span className="rtcrm-ctile__label">{ __( 'Status', 'rayetun-crm' ) }</span>
											<span className="rtcrm-ctile__value">
												<span className={ `rtcrm-badge rtcrm-badge--${ contact.status }` }>{ contact.status }</span>
											</span>
											<span className="rtcrm-ctile__sub">
												{ contact.tags && contact.tags.length
													? sprintf(
														/* translators: %d: number of tags. */
														_n( '%d tag', '%d tags', contact.tags.length, 'rayetun-crm' ),
														contact.tags.length
													)
													: __( 'No tags', 'rayetun-crm' ) }
											</span>
										</div>
										{ woo && woo.available && woo.order_count > 0 ? (
											<div className="rtcrm-ctile">
												<span className="rtcrm-ctile__label">{ __( 'Lifetime value', 'rayetun-crm' ) }</span>
												<span className="rtcrm-ctile__value">
													{ woo.currency }
													{ Number( woo.total_spent ).toLocaleString( undefined, { maximumFractionDigits: 0 } ) }
												</span>
												<span className="rtcrm-ctile__sub">
													{ sprintf(
														/* translators: %d: number of orders. */
														_n( '%d order', '%d orders', woo.order_count, 'rayetun-crm' ),
														woo.order_count
													) }
												</span>
											</div>
										) : (
											<div className="rtcrm-ctile">
												<span className="rtcrm-ctile__label">{ __( 'Contact age', 'rayetun-crm' ) }</span>
												<span className="rtcrm-ctile__value">{ daysSince( contact.created ) }</span>
												<span className="rtcrm-ctile__sub">
													{ sprintf(
														/* translators: %d: number of days. */
														_n( 'day', 'days', daysSince( contact.created ), 'rayetun-crm' ),
														daysSince( contact.created )
													) }
												</span>
											</div>
										) }
									</div>

									<button
										type="button"
										className={ 'rtcrm-subchip rtcrm-subchip--' + subStatus + ( canEdit ? '' : ' is-static' ) }
										onClick={ toggleSubscription }
										disabled={ ! canEdit || subSaving }
										aria-pressed={ subStatus === 'subscribed' }
										title={ canEdit ? __( 'Toggle email subscription', 'rayetun-crm' ) : undefined }
									>
										<span className="rtcrm-subchip__dot" />
										{ subStatus === 'subscribed'
											? __( 'Email: Subscribed', 'rayetun-crm' )
											: __( 'Email: Unsubscribed', 'rayetun-crm' ) }
									</button>
								</div>
							) }

							<div className="rtcrm-field-row">
								<label className="rtcrm-field">
									<span>{ __( 'First name', 'rayetun-crm' ) }</span>
									<input type="text" value={ form.first_name } onChange={ set( 'first_name' ) } />
								</label>
								<label className="rtcrm-field">
									<span>{ __( 'Last name', 'rayetun-crm' ) }</span>
									<input type="text" value={ form.last_name } onChange={ set( 'last_name' ) } />
								</label>
							</div>

							<label className="rtcrm-field">
								<span>{ __( 'Email', 'rayetun-crm' ) }</span>
								<input type="email" value={ form.email } onChange={ set( 'email' ) } aria-describedby="rtcrm-identity-hint" />
							</label>
							<span id="rtcrm-identity-hint" className="rtcrm-field-hint">
								{ __( 'Optional. A contact needs at least an email, company, website or LinkedIn URL.', 'rayetun-crm' ) }
							</span>

							<div className="rtcrm-field-row">
								<label className="rtcrm-field">
									<span>{ __( 'Phone', 'rayetun-crm' ) }</span>
									<input type="text" value={ form.phone } onChange={ set( 'phone' ) } />
								</label>
								<label className="rtcrm-field">
									<span>{ __( 'Company', 'rayetun-crm' ) }</span>
									<input type="text" value={ form.company } onChange={ set( 'company' ) } />
								</label>
							</div>

							<div className="rtcrm-field-row">
								<label className="rtcrm-field">
									<span>{ __( 'Website', 'rayetun-crm' ) }</span>
									<input type="url" value={ form.website } onChange={ set( 'website' ) } />
								</label>
								<label className="rtcrm-field">
									<span>{ __( 'LinkedIn URL', 'rayetun-crm' ) }</span>
									<input type="url" value={ form.linkedin } onChange={ set( 'linkedin' ) } />
								</label>
							</div>

							{ similar.length > 0 && (
								<div className="rtcrm-notice" role="status">
									<strong>{ __( 'Possible duplicate', 'rayetun-crm' ) }</strong>
									<ul>
										{ similar.map( ( s ) => (
											<li key={ s.id }>
												<span>
													{ s.match === 'website'
														? sprintf(
															/* translators: %s: contact name. */
															__( 'Same website as %s', 'rayetun-crm' ),
															s.full_name
														)
														: sprintf(
															/* translators: %s: contact name. */
															__( 'Same company as %s', 'rayetun-crm' ),
															s.full_name
														) }
												</span>
												{ onOpenContact && (
													<button type="button" className="rtcrm-linkbtn" onClick={ () => onOpenContact( s ) }>
														{ __( 'Open it', 'rayetun-crm' ) }
													</button>
												) }
											</li>
										) ) }
									</ul>
								</div>
							) }

							<div className="rtcrm-field-row">
								<label className="rtcrm-field">
									<span>{ __( 'Status', 'rayetun-crm' ) }</span>
									<select value={ form.status } onChange={ set( 'status' ) }>
										{ STATUSES.map( ( s ) => (
											<option key={ s } value={ s }>{ cap( s ) }</option>
										) ) }
									</select>
								</label>
								<label className="rtcrm-field">
									<span>{ __( 'Source', 'rayetun-crm' ) }</span>
									<input type="text" value={ form.source } onChange={ set( 'source' ) } />
								</label>
							</div>

							<label className="rtcrm-field">
								<span>{ __( 'Tags', 'rayetun-crm' ) }</span>
								<input
									type="text"
									value={ tagsValue }
									onChange={ ( e ) => setForm( ( p ) => ( { ...p, tags: e.target.value } ) ) }
									placeholder={ __( 'Comma separated', 'rayetun-crm' ) }
								/>
							</label>

							{ fields.length > 0 && (
								<div className="rtcrm-customfields">
									<div className="rtcrm-fieldgroup-label">{ __( 'Custom fields', 'rayetun-crm' ) }</div>
									{ fields.map( ( f ) => (
										<CustomFieldInput
											key={ f.id }
											field={ f }
											value={ form.custom[ f.field_key ] }
											onChange={ ( v ) => setCustom( f.field_key, v ) }
										/>
									) ) }
								</div>
							) }

							{ woo && woo.available && woo.order_count > 0 && (
								<div className="rtcrm-purchases">
									<div className="rtcrm-fieldgroup-label">{ __( 'Purchases', 'rayetun-crm' ) }</div>
									<div className="rtcrm-purchases__summary">
										<span>
											{ sprintf(
												/* translators: %d: number of orders. */
												_n( '%d order', '%d orders', woo.order_count, 'rayetun-crm' ),
												woo.order_count
											) }
										</span>
										<strong>
											{ woo.currency }
											{ Number( woo.total_spent ).toLocaleString( undefined, { maximumFractionDigits: 0 } ) }
										</strong>
									</div>
									<ul className="rtcrm-purchases__list">
										{ woo.orders.map( ( o ) => (
											<li key={ o.number }>
												<span>#{ o.number }</span>
												<span className="rtcrm-sub">{ o.date }</span>
												<strong>{ woo.currency }{ o.total }</strong>
											</li>
										) ) }
									</ul>
								</div>
							) }

							<label className="rtcrm-check">
								<input type="checkbox" checked={ form.star } onChange={ set( 'star' ) } />
								<span>{ __( 'Star this contact', 'rayetun-crm' ) }</span>
							</label>
						</>
					) }

					{ tab === 'activity' && (
						<div className="rtcrm-activity">
							<div className="rtcrm-activity__bar">
								<dl className="rtcrm-lastdates">
									<div>
										<dt>{ __( 'Last contacted', 'rayetun-crm' ) }</dt>
										<dd>{ shortDate( dates.last_contacted ) }</dd>
									</div>
									<div>
										<dt>{ __( 'Last reply', 'rayetun-crm' ) }</dt>
										<dd>{ shortDate( dates.last_reply ) }</dd>
									</div>
								</dl>
								{ canEdit && (
									<button type="button" className="rtcrm-btn rtcrm-btn--primary" onClick={ () => setLogOpen( true ) }>
										{ __( '+ Log activity', 'rayetun-crm' ) }
									</button>
								) }
							</div>
							{ canEdit && canEmail && (
								<div className="rtcrm-emailbox">
									{ ! contact.email ? (
										<>
											<button className="rtcrm-btn rtcrm-btn--ghost" disabled aria-describedby="rtcrm-noemail-hint">
												{ __( '✉ Send email', 'rayetun-crm' ) }
											</button>
											{ ' ' }
											<span id="rtcrm-noemail-hint" className="rtcrm-sub">{ __( 'Add an email first.', 'rayetun-crm' ) }</span>
										</>
									) : ! compose ? (
										<button className="rtcrm-btn rtcrm-btn--ghost" onClick={ () => setCompose( true ) }>
											{ __( '✉ Send email', 'rayetun-crm' ) }
										</button>
									) : (
										<div className="rtcrm-compose">
											{ templates.length > 0 && (
												<select defaultValue="" onChange={ ( e ) => applyTemplate( e.target.value ) }>
													<option value="">{ __( 'Use a template…', 'rayetun-crm' ) }</option>
													{ templates.map( ( t ) => (
														<option key={ t.id } value={ t.id }>{ t.name }</option>
													) ) }
												</select>
											) }
											<input
												type="text"
												placeholder={ __( 'Subject', 'rayetun-crm' ) }
												value={ emailSubject }
												onChange={ ( e ) => setEmailSubject( e.target.value ) }
											/>
											<textarea
												rows={ 5 }
												placeholder={ __( 'Write your message… {{first_name}} is supported', 'rayetun-crm' ) }
												value={ emailBody }
												onChange={ ( e ) => setEmailBody( e.target.value ) }
											/>
											<div className="rtcrm-compose__foot">
												<div className="rtcrm-spacer" />
												<button className="rtcrm-btn rtcrm-btn--ghost" onClick={ () => setCompose( false ) } disabled={ sendingEmail }>
													{ __( 'Cancel', 'rayetun-crm' ) }
												</button>
												<button
													className="rtcrm-btn rtcrm-btn--primary"
													onClick={ sendEmail }
													disabled={ sendingEmail || ! emailSubject.trim() || ! emailBody.trim() }
												>
													{ sendingEmail ? __( 'Sending…', 'rayetun-crm' ) : __( 'Send', 'rayetun-crm' ) }
												</button>
											</div>
										</div>
									) }
								</div>
							) }

							{ canEdit && (
								<div className="rtcrm-notebox">
									<textarea
										value={ note }
										onChange={ ( e ) => setNote( e.target.value ) }
										placeholder={ __( 'Add a note…', 'rayetun-crm' ) }
										rows={ 3 }
									/>
									<div className="rtcrm-notebox__foot">
										<button
											className="rtcrm-btn rtcrm-btn--primary"
											onClick={ addNote }
											disabled={ postingNote || ! note.trim() }
										>
											{ postingNote ? __( 'Adding…', 'rayetun-crm' ) : __( 'Add note', 'rayetun-crm' ) }
										</button>
									</div>
								</div>
							) }

							{ loadingActivity && <p className="rtcrm-sub">{ __( 'Loading…', 'rayetun-crm' ) }</p> }

							{ ! loadingActivity && activities.length === 0 && (
								<p className="rtcrm-sub">{ __( 'No activity yet.', 'rayetun-crm' ) }</p>
							) }

							<Timeline items={ activities } onDelete={ canEdit ? deleteEntry : null } busyId={ deletingId } />
						</div>
					) }
				</div>

				{ tab === 'details' && (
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
							<button className="rtcrm-btn rtcrm-btn--primary" onClick={ save } disabled={ saving }>
								{ saving ? __( 'Saving…', 'rayetun-crm' ) : __( 'Save contact', 'rayetun-crm' ) }
							</button>
						) }
					</footer>
				) }
			</div>

			{ logOpen && ! isNew && (
				<LogActivity
					path={ `contacts/${ contact.id }/activities` }
					targetName={ contact.full_name }
					deals={ contactDeals || [] }
					onClose={ () => setLogOpen( false ) }
					onLogged={ onLogged }
				/>
			) }
		</div>
	);
}
