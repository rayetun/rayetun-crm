/**
 * "Log activity" dialog: records an email, LinkedIn message, call or other
 * contact that happened outside WordPress, with an optional follow-up task.
 *
 * Opens over the contact or deal panel; useDialog keeps Escape and the focus
 * trap on this dialog while it is open.
 */
import { useState, useEffect, useRef } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { request } from '../lib/api';
import useDialog from '../lib/use-dialog';
import { CHANNELS, DIRECTIONS } from './timeline';

const FOLLOW_UPS = [
	{ value: '', label: __( 'No follow-up', 'rayetun-crm' ) },
	{ value: '2', label: __( 'In 2 days', 'rayetun-crm' ) },
	{ value: '4', label: __( 'In 4 days', 'rayetun-crm' ) },
	{ value: '7', label: __( 'In 7 days', 'rayetun-crm' ) },
	{ value: '10', label: __( 'In 10 days', 'rayetun-crm' ) },
	{ value: 'custom', label: __( 'On a date…', 'rayetun-crm' ) },
];

const pad = ( n ) => String( n ).padStart( 2, '0' );

// Browser-local "YYYY-MM-DDTHH:MM" for a datetime-local input.
function localNow() {
	const d = new Date();
	return `${ d.getFullYear() }-${ pad( d.getMonth() + 1 ) }-${ pad( d.getDate() ) }T${ pad( d.getHours() ) }:${ pad( d.getMinutes() ) }`;
}

function addDays( ymd, days ) {
	const [ y, m, d ] = ymd.split( '-' ).map( Number );
	const date = new Date( y, m - 1, d + days, 12 );
	return `${ date.getFullYear() }-${ pad( date.getMonth() + 1 ) }-${ pad( date.getDate() ) }`;
}

function prettyDate( ymd ) {
	const [ y, m, d ] = ymd.split( '-' ).map( Number );
	return new Date( y, m - 1, d, 12 ).toLocaleDateString( undefined, { weekday: 'short', day: 'numeric', month: 'short' } );
}

const defaultDirection = ( channel ) => ( channel === 'phone' || channel === 'video' ? 'held' : 'sent' );

export default function LogActivity( { path, targetName, deals = null, defaultDealId = 0, onClose, onLogged } ) {
	const dialogRef = useDialog( onClose );
	const channelRef = useRef( null );
	const [ channel, setChannel ] = useState( 'email' );
	const [ direction, setDirection ] = useState( 'sent' );
	const [ directionTouched, setDirectionTouched ] = useState( false );
	const [ when, setWhen ] = useState( localNow() );
	const [ whenTouched, setWhenTouched ] = useState( false );
	const [ summary, setSummary ] = useState( '' );
	const [ dealId, setDealId ] = useState( defaultDealId || 0 );
	const [ followUp, setFollowUp ] = useState( '' );
	const [ followDate, setFollowDate ] = useState( '' );
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( null );

	// Start on the first field rather than the Close button. This runs after
	// useDialog's own focus effect, so it wins.
	useEffect( () => {
		if ( channelRef.current ) {
			channelRef.current.focus();
		}
	}, [] );

	const changeChannel = ( value ) => {
		setChannel( value );
		if ( ! directionTouched ) {
			setDirection( defaultDirection( value ) );
		}
	};

	// Follow-ups count from the day the activity happened ("day 4 after sending").
	const baseDay = ( when || localNow() ).slice( 0, 10 );
	let due = '';
	if ( followUp === 'custom' ) {
		due = followDate;
	} else if ( followUp ) {
		due = addDays( baseDay, parseInt( followUp, 10 ) );
	}

	const submit = async ( e ) => {
		e.preventDefault();
		if ( followUp === 'custom' && ! followDate ) {
			setError( __( 'Choose a follow-up date.', 'rayetun-crm' ) );
			return;
		}
		setSaving( true );
		setError( null );

		const body = { channel, direction, summary };
		// Leave the time to the server unless it was changed: the browser's
		// clock and timezone may differ from the site's.
		if ( whenTouched && when ) {
			body.occurred_at = when;
		}
		if ( deals && dealId ) {
			body.deal_id = parseInt( dealId, 10 );
		}
		if ( followUp === 'custom' ) {
			body.follow_up_date = followDate;
		} else if ( followUp ) {
			body.follow_up_days = parseInt( followUp, 10 );
		}

		try {
			const res = await request( path, 'POST', body );
			onLogged( res );
		} catch ( err ) {
			setError( err.message || __( 'Could not log the activity.', 'rayetun-crm' ) );
			setSaving( false );
		}
	};

	return (
		<div className="rtcrm-slideover rtcrm-slideover--stacked" role="dialog" aria-modal="true" aria-labelledby="rtcrm-log-title">
			<div className="rtcrm-slideover__backdrop" onClick={ onClose } />
			<form className="rtcrm-modal rtcrm-modal--log" ref={ dialogRef } onSubmit={ submit }>
				<header className="rtcrm-slideover__head">
					<div>
						<h2 id="rtcrm-log-title">{ __( 'Log activity', 'rayetun-crm' ) }</h2>
						{ targetName && <div className="rtcrm-sub">{ targetName }</div> }
					</div>
					<button type="button" className="rtcrm-iconbtn" onClick={ onClose } aria-label={ __( 'Close', 'rayetun-crm' ) }>×</button>
				</header>

				<div className="rtcrm-slideover__body">
					{ error && <div className="rtcrm-inline-error" role="alert">{ error }</div> }

					<div className="rtcrm-field-row">
						<label className="rtcrm-field">
							<span>{ __( 'Channel', 'rayetun-crm' ) }</span>
							<select ref={ channelRef } value={ channel } onChange={ ( e ) => changeChannel( e.target.value ) }>
								{ CHANNELS.map( ( c ) => (
									<option key={ c.value } value={ c.value }>{ c.label }</option>
								) ) }
							</select>
						</label>
						<label className="rtcrm-field">
							<span>{ __( 'Date and time', 'rayetun-crm' ) }</span>
							<input
								type="datetime-local"
								value={ when }
								max={ localNow() }
								onChange={ ( e ) => { setWhen( e.target.value ); setWhenTouched( true ); } }
							/>
						</label>
					</div>

					<fieldset className="rtcrm-field rtcrm-segmented">
						<legend>{ __( 'Direction', 'rayetun-crm' ) }</legend>
						{ DIRECTIONS.map( ( d ) => (
							<label key={ d.value } className={ 'rtcrm-segmented__opt' + ( direction === d.value ? ' is-checked' : '' ) }>
								<input
									type="radio"
									name="rtcrm-log-direction"
									value={ d.value }
									checked={ direction === d.value }
									onChange={ () => { setDirection( d.value ); setDirectionTouched( true ); } }
								/>
								<span aria-hidden="true">{ d.arrow }</span> { d.label }
							</label>
						) ) }
					</fieldset>

					<label className="rtcrm-field">
						<span>{ __( 'Summary', 'rayetun-crm' ) }</span>
						<input
							type="text"
							value={ summary }
							maxLength={ 255 }
							onChange={ ( e ) => setSummary( e.target.value ) }
							placeholder={ __( 'e.g. First message, GEO angle', 'rayetun-crm' ) }
						/>
					</label>

					{ deals && deals.length > 0 && (
						<label className="rtcrm-field">
							<span>{ __( 'Deal', 'rayetun-crm' ) }</span>
							<select value={ dealId } onChange={ ( e ) => setDealId( e.target.value ) }>
								<option value={ 0 }>{ __( '— None —', 'rayetun-crm' ) }</option>
								{ deals.map( ( d ) => (
									<option key={ d.id } value={ d.id }>{ d.title }</option>
								) ) }
							</select>
						</label>
					) }

					<div className="rtcrm-field-row">
						<label className="rtcrm-field">
							<span>{ __( 'Follow up', 'rayetun-crm' ) }</span>
							<select value={ followUp } onChange={ ( e ) => setFollowUp( e.target.value ) } aria-describedby="rtcrm-log-due">
								{ FOLLOW_UPS.map( ( f ) => (
									<option key={ f.value } value={ f.value }>{ f.label }</option>
								) ) }
							</select>
						</label>
						{ followUp === 'custom' && (
							<label className="rtcrm-field">
								<span>{ __( 'Follow-up date', 'rayetun-crm' ) }</span>
								<input type="date" value={ followDate } onChange={ ( e ) => setFollowDate( e.target.value ) } />
							</label>
						) }
					</div>
					<p id="rtcrm-log-due" className="rtcrm-field-hint" aria-live="polite">
						{ due
							? sprintf(
								/* translators: %s: due date, e.g. "Tue, 3 Dec". */
								__( 'A follow-up task will be due %s.', 'rayetun-crm' ),
								prettyDate( due )
							)
							: __( 'No task will be created.', 'rayetun-crm' ) }
					</p>
				</div>

				<footer className="rtcrm-slideover__foot">
					<div className="rtcrm-spacer" />
					<button type="button" className="rtcrm-btn rtcrm-btn--ghost" onClick={ onClose } disabled={ saving }>
						{ __( 'Cancel', 'rayetun-crm' ) }
					</button>
					<button type="submit" className="rtcrm-btn rtcrm-btn--primary" disabled={ saving }>
						{ saving ? __( 'Saving…', 'rayetun-crm' ) : __( 'Log activity', 'rayetun-crm' ) }
					</button>
				</footer>
			</form>
		</div>
	);
}
