/**
 * Reports: the stage-history funnel, contacts over time, lead sources and
 * deals per stage, each exportable to CSV.
 */
import { useState, useEffect } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { request } from '../lib/api';
import { LineChart, DonutChart, BarList } from '../lib/charts';
import { downloadCSV } from '../lib/csv';
import FunnelReport from './funnel-report';
import PipelinePicker from './pipeline-picker';
import { rememberedPipeline } from '../lib/pipeline-memory';

export default function Reports( { canDeals } ) {
	const [ period, setPeriod ] = useState( 'week' );
	const [ overTime, setOverTime ] = useState( null );
	const [ sources, setSources ] = useState( null );
	const [ pipeline, setPipeline ] = useState( null );
	const [ stagePipeline, setStagePipeline ] = useState( rememberedPipeline );
	const [ error, setError ] = useState( null );

	useEffect( () => {
		request( `reports/contacts-over-time?period=${ period }`, 'GET' )
			.then( setOverTime )
			.catch( ( err ) => setError( err.message ) );
	}, [ period ] );

	useEffect( () => {
		request( 'reports/sources', 'GET' )
			.then( setSources )
			.catch( ( err ) => setError( err.message ) );
	}, [] );

	useEffect( () => {
		request( stagePipeline ? `reports/pipeline?pipeline=${ stagePipeline }` : 'reports/pipeline', 'GET' )
			.then( setPipeline )
			.catch( ( err ) => setError( err.message ) );
	}, [ stagePipeline ] );

	const exportOverTime = () =>
		downloadCSV( 'contacts-over-time.csv', [ __( 'Period', 'rayetun-crm' ), __( 'Contacts', 'rayetun-crm' ) ], ( overTime || [] ).map( ( d ) => [ d.label, d.count ] ) );

	const exportSources = () =>
		downloadCSV( 'lead-sources.csv', [ __( 'Source', 'rayetun-crm' ), __( 'Contacts', 'rayetun-crm' ) ], ( sources || [] ).map( ( d ) => [ d.label, d.value ] ) );

	const exportPipeline = () =>
		downloadCSV( 'pipeline-report.csv', [ __( 'Stage', 'rayetun-crm' ), __( 'Deals', 'rayetun-crm' ), __( 'Value', 'rayetun-crm' ) ], ( ( pipeline && pipeline.stages ) || [] ).map( ( s ) => [ s.name, s.count, s.value ] ) );

	return (
		<div className="rtcrm-reports">
			{ error && <div className="rtcrm-inline-error">{ error }</div> }

			{ canDeals && <FunnelReport /> }

			<div className="rtcrm-card">
				<div className="rtcrm-report__head">
					<h3 className="rtcrm-card__h">{ __( 'Contacts added over time', 'rayetun-crm' ) }</h3>
					<div className="rtcrm-spacer" />
					<div className="rtcrm-seg">
						<button className={ period === 'week' ? 'is-active' : '' } onClick={ () => setPeriod( 'week' ) }>{ __( 'Weekly', 'rayetun-crm' ) }</button>
						<button className={ period === 'month' ? 'is-active' : '' } onClick={ () => setPeriod( 'month' ) }>{ __( 'Monthly', 'rayetun-crm' ) }</button>
					</div>
					<button className="rtcrm-btn rtcrm-btn--ghost" onClick={ exportOverTime } disabled={ ! overTime }>{ __( 'Export CSV', 'rayetun-crm' ) }</button>
				</div>
				{ overTime ? (
					<LineChart
						data={ overTime }
						label={ __( 'Contacts added over time', 'rayetun-crm' ) }
						formatValue={ ( n ) =>
							/* translators: %s: number of contacts. */
							sprintf( _n( '%s contact', '%s contacts', n, 'rayetun-crm' ), n.toLocaleString() )
						}
					/>
				) : <p className="rtcrm-sub">{ __( 'Loading…', 'rayetun-crm' ) }</p> }
			</div>

			<div className="rtcrm-dashgrid">
				<div className="rtcrm-card">
					<div className="rtcrm-report__head">
						<h3 className="rtcrm-card__h">{ __( 'Lead sources', 'rayetun-crm' ) }</h3>
						<div className="rtcrm-spacer" />
						<button className="rtcrm-btn rtcrm-btn--ghost" onClick={ exportSources } disabled={ ! sources }>{ __( 'Export CSV', 'rayetun-crm' ) }</button>
					</div>
					{ sources ? ( sources.length ? <DonutChart data={ sources } label={ __( 'Lead sources', 'rayetun-crm' ) } centerLabel={ __( 'contacts', 'rayetun-crm' ) } /> : <p className="rtcrm-sub">{ __( 'No data yet.', 'rayetun-crm' ) }</p> ) : <p className="rtcrm-sub">{ __( 'Loading…', 'rayetun-crm' ) }</p> }
				</div>

				<div className="rtcrm-card">
					<div className="rtcrm-report__head">
						<h3 className="rtcrm-card__h">{ __( 'Deals per stage now', 'rayetun-crm' ) }</h3>
						<div className="rtcrm-spacer" />
						{ canDeals && pipeline && <PipelinePicker value={ pipeline.pipeline_id } onChange={ setStagePipeline } /> }
						<button className="rtcrm-btn rtcrm-btn--ghost" onClick={ exportPipeline } disabled={ ! pipeline }>{ __( 'Export CSV', 'rayetun-crm' ) }</button>
					</div>
					{ pipeline ? (
						<>
							<BarList rows={ pipeline.stages.map( ( s ) => ( { name: s.name, color: s.color, value: s.count } ) ) } />
							<p className="rtcrm-sub rtcrm-winrate">
								{ sprintf(
									/* translators: 1: win rate, 2: won, 3: lost. */
									__( 'Win rate %1$d%% · %2$d won · %3$d lost', 'rayetun-crm' ),
									pipeline.win_rate,
									pipeline.won,
									pipeline.lost
								) }
							</p>
						</>
					) : <p className="rtcrm-sub">{ __( 'Loading…', 'rayetun-crm' ) }</p> }
				</div>
			</div>
		</div>
	);
}
