/**
 * Funnel report: how many deals reached each open stage of a pipeline,
 * with conversion from the previous stage, optionally split by tag or by a
 * select-type contact field, and exportable to CSV.
 */
import { useState, useEffect } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { request } from '../lib/api';
import { FunnelChart } from '../lib/charts';
import { downloadCSV } from '../lib/csv';

const pct = ( rate ) => ( rate === null || rate === undefined ? '' : `${ rate }%` );

// A count with a fixed-width rate slot (empty when there is no rate), so
// every number in a column lines up.
const Cell = ( { count, rate = null } ) => (
	<td>
		{ count }
		<span className="rtcrm-funnel-rate">{ pct( rate ) }</span>
	</td>
);

function sinceDate( mysql ) {
	if ( ! mysql ) {
		return '';
	}
	const [ y, m, d ] = mysql.slice( 0, 10 ).split( '-' ).map( Number );
	return new Date( y, m - 1, d, 12 ).toLocaleDateString( undefined, { day: 'numeric', month: 'short', year: 'numeric' } );
}

export default function FunnelReport() {
	const [ pipelines, setPipelines ] = useState( null );
	const [ fields, setFields ] = useState( [] );
	const [ pipeline, setPipeline ] = useState( '' );
	const [ split, setSplit ] = useState( 'none' );
	const [ from, setFrom ] = useState( '' );
	const [ to, setTo ] = useState( '' );
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ loading, setLoading ] = useState( false );

	useEffect( () => {
		request( 'pipelines', 'GET' )
			.then( ( list ) => {
				const all = Array.isArray( list ) ? list : [];
				setPipelines( all );
				const def = all.find( ( p ) => p.is_default ) || all[ 0 ];
				if ( def ) {
					setPipeline( String( def.id ) );
				}
			} )
			.catch( ( err ) => {
				setPipelines( [] );
				setError( err.message );
			} );
		request( 'fields', 'GET' )
			.then( ( list ) => setFields( ( Array.isArray( list ) ? list : [] ).filter( ( f ) => f.type === 'select' && ( ! f.entity || f.entity === 'contact' ) ) ) )
			.catch( () => setFields( [] ) );
	}, [] );

	useEffect( () => {
		if ( ! pipeline ) {
			return;
		}
		// Wait until both dates are complete and in order.
		if ( from && to && from > to ) {
			setError( __( 'The start date is after the end date.', 'rayetun-crm' ) );
			return;
		}
		const params = new URLSearchParams( { pipeline, split } );
		if ( from ) {
			params.set( 'from', from );
		}
		if ( to ) {
			params.set( 'to', to );
		}
		let live = true;
		setLoading( true );
		request( `reports/funnel?${ params.toString() }`, 'GET' )
			.then( ( res ) => {
				if ( live ) {
					setData( res );
					setError( null );
				}
			} )
			.catch( ( err ) => live && setError( err.message ) )
			.finally( () => live && setLoading( false ) );
		return () => {
			live = false;
		};
	}, [ pipeline, split, from, to ] );

	const groups = data ? [ data.total, ...data.groups ] : [];
	const hasSplit = data && data.split !== 'none';

	const exportCSV = () => {
		const rows = [];
		groups.forEach( ( g ) => {
			g.steps.forEach( ( s ) => rows.push( [ g.label, s.name, s.count, pct( s.rate ) ] ) );
			rows.push( [ g.label, __( 'Won', 'rayetun-crm' ), g.won, '' ] );
			rows.push( [ g.label, __( 'Lost', 'rayetun-crm' ), g.lost, '' ] );
		} );
		downloadCSV(
			'funnel-report.csv',
			[ hasSplit ? data.split_label : __( 'Group', 'rayetun-crm' ), __( 'Stage', 'rayetun-crm' ), __( 'Deals', 'rayetun-crm' ), __( 'Conversion from previous stage', 'rayetun-crm' ) ],
			rows
		);
	};

	return (
		<div className="rtcrm-card">
			<div className="rtcrm-report__head">
				<h3 className="rtcrm-card__h">{ __( 'Funnel', 'rayetun-crm' ) }</h3>
				<div className="rtcrm-spacer" />
				<button className="rtcrm-btn rtcrm-btn--ghost" onClick={ exportCSV } disabled={ ! data }>{ __( 'Export CSV', 'rayetun-crm' ) }</button>
			</div>
			<p className="rtcrm-sub rtcrm-funnel-intro">
				{ __( 'Deals that reached each stage. A deal counts under the furthest open stage it reached and every stage before it; won deals count under all of them, and a lost deal counts up to the stage it was lost from.', 'rayetun-crm' ) }
			</p>

			<div className="rtcrm-funnel-controls">
				<label className="rtcrm-field">
					<span>{ __( 'Pipeline', 'rayetun-crm' ) }</span>
					<select value={ pipeline } onChange={ ( e ) => setPipeline( e.target.value ) } disabled={ ! pipelines || ! pipelines.length }>
						{ ( pipelines || [] ).map( ( p ) => <option key={ p.id } value={ String( p.id ) }>{ p.name }</option> ) }
					</select>
				</label>
				<label className="rtcrm-field">
					<span>{ __( 'Split by', 'rayetun-crm' ) }</span>
					<select value={ split } onChange={ ( e ) => setSplit( e.target.value ) }>
						<option value="none">{ __( 'Nothing', 'rayetun-crm' ) }</option>
						<option value="tag">{ __( 'Tag', 'rayetun-crm' ) }</option>
						{ fields.map( ( f ) => <option key={ f.id } value={ `field:${ f.field_key }` }>{ f.label }</option> ) }
					</select>
				</label>
				<label className="rtcrm-field">
					<span>{ __( 'Deals created from', 'rayetun-crm' ) }</span>
					<input type="date" value={ from } max={ to || undefined } onChange={ ( e ) => setFrom( e.target.value ) } />
				</label>
				<label className="rtcrm-field">
					<span>{ __( 'to', 'rayetun-crm' ) }</span>
					<input type="date" value={ to } min={ from || undefined } onChange={ ( e ) => setTo( e.target.value ) } />
				</label>
				{ ( from || to ) && (
					<button type="button" className="rtcrm-btn rtcrm-btn--ghost rtcrm-funnel-clear" onClick={ () => { setFrom( '' ); setTo( '' ); } }>
						{ __( 'All dates', 'rayetun-crm' ) }
					</button>
				) }
			</div>

			{ error && <div className="rtcrm-inline-error" role="alert">{ error }</div> }

			{ pipelines && ! pipelines.length && <p className="rtcrm-sub">{ __( 'No pipelines yet.', 'rayetun-crm' ) }</p> }

			{ ! data && ! error && pipelines && pipelines.length > 0 && <p className="rtcrm-sub">{ __( 'Loading…', 'rayetun-crm' ) }</p> }

			{ data && (
				<div className={ loading ? 'rtcrm-funnel-body is-loading' : 'rtcrm-funnel-body' } aria-busy={ loading }>
					{ data.total.steps.length ? (
						<FunnelChart steps={ data.total.steps } />
					) : (
						<p className="rtcrm-sub">{ __( 'This pipeline has no open stages.', 'rayetun-crm' ) }</p>
					) }
					<p className="rtcrm-sub rtcrm-winrate">
						{ sprintf(
							/* translators: 1: number of deals, 2: won deals, 3: lost deals. */
							__( '%1$d deals · %2$d won · %3$d lost', 'rayetun-crm' ),
							data.total.deals,
							data.total.won,
							data.total.lost
						) }
					</p>

					<div className="rtcrm-funnel-tablewrap">
						<table className="rtcrm-table rtcrm-table--flush rtcrm-funnel-table">
							<caption className="screen-reader-text">{ __( 'Deals that reached each stage, with conversion from the previous stage', 'rayetun-crm' ) }</caption>
							<thead>
								<tr>
									<th scope="col">{ __( 'Stage', 'rayetun-crm' ) }</th>
									{ groups.map( ( g ) => <th scope="col" key={ g.key }>{ g.label }</th> ) }
								</tr>
							</thead>
							<tbody>
								<tr className="rtcrm-funnel-table__deals">
									<th scope="row">{ __( 'Deals', 'rayetun-crm' ) }</th>
									{ groups.map( ( g ) => <Cell key={ g.key } count={ g.deals } /> ) }
								</tr>
								{ data.total.steps.map( ( s, i ) => (
									<tr key={ s.stage_id }>
										<th scope="row">{ s.name }</th>
										{ groups.map( ( g ) => <Cell key={ g.key } count={ g.steps[ i ].count } rate={ g.steps[ i ].rate } /> ) }
									</tr>
								) ) }
								<tr className="rtcrm-funnel-table__won">
									<th scope="row">{ __( 'Won', 'rayetun-crm' ) }</th>
									{ groups.map( ( g ) => <Cell key={ g.key } count={ g.won } /> ) }
								</tr>
								<tr className="rtcrm-funnel-table__lost">
									<th scope="row">{ __( 'Lost', 'rayetun-crm' ) }</th>
									{ groups.map( ( g ) => <Cell key={ g.key } count={ g.lost } /> ) }
								</tr>
							</tbody>
						</table>
					</div>
					<p className="rtcrm-field-hint rtcrm-funnel-note">
						{ __( 'The percentage is the conversion from the previous stage.', 'rayetun-crm' ) }
						{ hasSplit && ' ' }
						{ hasSplit && __( 'Each deal is grouped by its first linked contact.', 'rayetun-crm' ) }
						{ data.overlap && ' ' }
						{ data.overlap && __( 'A contact can have several tags, so a deal can appear in more than one group and the groups don’t add up to the total.', 'rayetun-crm' ) }
					</p>
					{ data.approximate > 0 && data.since && (
						<p className="rtcrm-field-hint rtcrm-funnel-note">
							{ sprintf(
								/* translators: 1: date stage history began, 2: number of deals. */
								__( 'Stage history recorded since %1$s; earlier deals are approximate (%2$d here: only their stage on that day is known).', 'rayetun-crm' ),
								sinceDate( data.since ),
								data.approximate
							) }
						</p>
					) }
				</div>
			) }
		</div>
	);
}
