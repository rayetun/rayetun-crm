/**
 * Activity timeline shared by the contact and deal panels: entry text, the
 * channel badge for activities logged by hand, and the list itself.
 */
import { __, sprintf } from '@wordpress/i18n';

export const CHANNELS = [
	{ value: 'email', label: __( 'Email', 'rayetun-crm' ), icon: '✉' },
	{ value: 'linkedin', label: __( 'LinkedIn', 'rayetun-crm' ), icon: 'in' },
	{ value: 'phone', label: __( 'Phone / WhatsApp', 'rayetun-crm' ), icon: '☎' },
	{ value: 'video', label: __( 'Video call', 'rayetun-crm' ), icon: '▶' },
	{ value: 'upwork', label: __( 'Upwork', 'rayetun-crm' ), icon: 'Up' },
	{ value: 'other', label: __( 'Other', 'rayetun-crm' ), icon: '•' },
];

export const DIRECTIONS = [
	{ value: 'sent', label: __( 'Sent by me', 'rayetun-crm' ), short: __( 'Sent', 'rayetun-crm' ), arrow: '↗' },
	{ value: 'received', label: __( 'Received from them', 'rayetun-crm' ), short: __( 'Received', 'rayetun-crm' ), arrow: '↙' },
	{ value: 'held', label: __( 'Held (call or meeting)', 'rayetun-crm' ), short: __( 'Held', 'rayetun-crm' ), arrow: '⇄' },
];

const find = ( list, value ) => list.find( ( x ) => x.value === value );

function cap( s ) {
	return s ? s.charAt( 0 ).toUpperCase() + s.slice( 1 ) : s;
}

/**
 * Plain-text description of a timeline entry.
 *
 * @param {Object} a Activity.
 * @return {string} Text.
 */
export function activityText( a ) {
	if ( a.type === 'note' ) {
		return a.data.content || '';
	}
	if ( a.type === 'logged_activity' ) {
		return a.data.summary || '';
	}
	if ( a.type === 'status_changed' ) {
		return sprintf(
			/* translators: 1: old status, 2: new status. */
			__( 'Status changed from %1$s to %2$s', 'rayetun-crm' ),
			cap( a.data.from ),
			cap( a.data.to )
		);
	}
	if ( a.type === 'created' ) {
		return __( 'Contact created', 'rayetun-crm' );
	}
	if ( a.type === 'form_submission' ) {
		const form = a.data.form || __( 'a form', 'rayetun-crm' );
		const base = sprintf(
			/* translators: %s: form name. */
			__( 'Submitted %s', 'rayetun-crm' ),
			form
		);
		return a.data.message ? `${ base }: “${ a.data.message }”` : base;
	}
	if ( a.type === 'email' ) {
		const base = sprintf(
			/* translators: %s: email subject. */
			__( 'Emailed: %s', 'rayetun-crm' ),
			a.data.subject || ''
		);
		return a.data.status === 'failed' ? `${ base } (${ __( 'failed', 'rayetun-crm' ) })` : base;
	}
	if ( a.type === 'merged' ) {
		return sprintf(
			/* translators: %s: name of the contact that was merged into this one. */
			__( 'Merged from %s', 'rayetun-crm' ),
			a.data.from_name || a.data.from_email || `#${ a.data.from_id }`
		);
	}
	if ( a.type === 'deal_stage' ) {
		const to = a.data.to_name || __( 'a deleted stage', 'rayetun-crm' );
		if ( ! a.data.from_stage ) {
			return a.data.backfilled
				? sprintf(
					/* translators: %s: stage name. */
					__( 'In %s when stage history began', 'rayetun-crm' ),
					to
				)
				: sprintf(
					/* translators: %s: stage name. */
					__( 'Deal created in %s', 'rayetun-crm' ),
					to
				);
		}
		return sprintf(
			/* translators: 1: previous stage, 2: new stage. */
			__( 'Moved from %1$s to %2$s', 'rayetun-crm' ),
			a.data.from_name || __( 'a deleted stage', 'rayetun-crm' ),
			to
		);
	}
	if ( a.type === 'deal_pipeline' ) {
		return sprintf(
			/* translators: 1: previous pipeline, 2: new pipeline. */
			__( 'Pipeline changed from %1$s to %2$s', 'rayetun-crm' ),
			a.data.from_name || __( 'a deleted pipeline', 'rayetun-crm' ),
			a.data.to_name || __( 'a deleted pipeline', 'rayetun-crm' )
		);
	}
	if ( a.type === 'order' ) {
		return sprintf(
			/* translators: 1: order number, 2: currency symbol, 3: total. */
			__( 'Placed order #%1$s — %2$s%3$s', 'rayetun-crm' ),
			a.data.number,
			a.data.currency || '',
			a.data.total
		);
	}
	return a.type;
}

/**
 * Badge for a logged activity, e.g. "✉ Email ↗ Sent".
 *
 * @param {Object} props      Props.
 * @param {Object} props.data Activity data (channel, direction).
 * @return {Element} Badge.
 */
export function ChannelBadge( { data } ) {
	const channel = find( CHANNELS, data.channel ) || CHANNELS[ CHANNELS.length - 1 ];
	const direction = find( DIRECTIONS, data.direction );

	return (
		<span className={ `rtcrm-chbadge rtcrm-chbadge--${ data.direction || 'sent' }` }>
			<span className="rtcrm-chbadge__icon" aria-hidden="true">{ channel.icon }</span>
			{ channel.label }
			{ direction && (
				<>
					<span className="rtcrm-chbadge__arrow" aria-hidden="true">{ direction.arrow }</span>
					{ direction.short }
				</>
			) }
		</span>
	);
}

/**
 * The timeline list.
 *
 * @param {Object}   props          Props.
 * @param {Array}    props.items    Activities, newest first.
 * @param {Function} props.onDelete Called with an activity to delete it (optional).
 * @param {number}   props.busyId   ID of the entry being deleted.
 * @return {Element} List.
 */
export default function Timeline( { items, onDelete, busyId = 0 } ) {
	return (
		<ul className="rtcrm-timeline">
			{ items.map( ( a ) => {
				const text = activityText( a );
				return (
					<li key={ a.id } className={ `rtcrm-tl rtcrm-tl--${ a.type }` }>
						<div className="rtcrm-tl__dot" />
						<div className="rtcrm-tl__body">
							{ a.type === 'logged_activity' && <ChannelBadge data={ a.data } /> }
							{ text && <div className="rtcrm-tl__text">{ text }</div> }
							<div className="rtcrm-tl__meta">
								{ a.author ? `${ a.author } · ` : '' }
								{ ( a.created || '' ).replace( 'T', ' ' ).slice( 0, 16 ) }
								{ a.type === 'logged_activity' && a.data.task_id ? ` · ${ __( 'follow-up set', 'rayetun-crm' ) }` : '' }
							</div>
						</div>
						{ onDelete && a.deletable && (
							<button
								type="button"
								className="rtcrm-iconbtn rtcrm-tl__del"
								onClick={ () => onDelete( a ) }
								disabled={ busyId === a.id }
								aria-label={ a.type === 'note' ? __( 'Delete note', 'rayetun-crm' ) : __( 'Delete logged activity', 'rayetun-crm' ) }
								title={ __( 'Delete', 'rayetun-crm' ) }
							>
								×
							</button>
						) }
					</li>
				);
			} ) }
		</ul>
	);
}
