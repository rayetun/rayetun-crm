/**
 * CSV import wizard: upload → map columns (contact and custom fields) →
 * choose duplicate handling and, optionally, a deal per new contact → run →
 * results, with a download of the rows that failed and why.
 */
import { useState, useEffect } from '@wordpress/element';
import { __, sprintf, _n } from '@wordpress/i18n';
import { request } from '../lib/api';
import { downloadCSV } from '../lib/csv';
import useDialog from '../lib/use-dialog';

const TARGETS = [
	{ key: 'email', label: __( 'Email', 'rayetun-crm' ) },
	{ key: 'full_name', label: __( 'Full name (split into first and last)', 'rayetun-crm' ), guess: [ 'full name', 'name', 'contact name' ] },
	{ key: 'first_name', label: __( 'First name', 'rayetun-crm' ) },
	{ key: 'last_name', label: __( 'Last name', 'rayetun-crm' ) },
	{ key: 'phone', label: __( 'Phone', 'rayetun-crm' ) },
	{ key: 'company', label: __( 'Company', 'rayetun-crm' ), guess: [ 'company', 'agency', 'organisation', 'organization', 'business' ] },
	{ key: 'website', label: __( 'Website', 'rayetun-crm' ), guess: [ 'website', 'url', 'site', 'domain' ] },
	{ key: 'linkedin', label: __( 'LinkedIn URL', 'rayetun-crm' ) },
	{ key: 'status', label: __( 'Status', 'rayetun-crm' ) },
	{ key: 'source', label: __( 'Source', 'rayetun-crm' ) },
	{ key: 'tags', label: __( 'Tags', 'rayetun-crm' ) },
];

const DEAL_TITLE = { key: 'deal_title', label: __( 'Deal title', 'rayetun-crm' ), guess: [ 'deal title', 'deal' ] };

/**
 * Parses CSV text into an array of rows (arrays of cell strings).
 *
 * @param {string} text Raw CSV.
 * @return {Array<Array<string>>} Parsed rows.
 */
function parseCSV( text ) {
	const rows = [];
	let row = [];
	let field = '';
	let inQuotes = false;
	const src = text.replace( /^﻿/, '' ).replace( /\r\n/g, '\n' ).replace( /\r/g, '\n' );

	for ( let i = 0; i < src.length; i++ ) {
		const ch = src[ i ];
		if ( inQuotes ) {
			if ( ch === '"' ) {
				if ( src[ i + 1 ] === '"' ) {
					field += '"';
					i++;
				} else {
					inQuotes = false;
				}
			} else {
				field += ch;
			}
		} else if ( ch === '"' ) {
			inQuotes = true;
		} else if ( ch === ',' ) {
			row.push( field );
			field = '';
		} else if ( ch === '\n' ) {
			row.push( field );
			rows.push( row );
			row = [];
			field = '';
		} else {
			field += ch;
		}
	}
	if ( field !== '' || row.length ) {
		row.push( field );
		rows.push( row );
	}

	return rows.filter( ( r ) => r.some( ( c ) => c.trim() !== '' ) );
}

const norm = ( s ) => String( s ).toLowerCase().replace( /\(.*?\)/g, '' ).replace( /[^a-z0-9]/g, '' );

/**
 * Picks the column that best matches a target: an exact header match on any
 * candidate name first, then a header that starts with one.
 *
 * @param {string[]} candidates Names to try.
 * @param {string[]} headers    CSV headers.
 * @param {Set}      taken      Column indexes already used.
 * @return {string} Column index as a string, or ''.
 */
function guess( candidates, headers, taken ) {
	const names = candidates.map( norm ).filter( Boolean );
	const free = ( i ) => ! taken.has( i );
	for ( const n of names ) {
		const i = headers.findIndex( ( h, idx ) => free( idx ) && norm( h ) === n );
		if ( i !== -1 ) {
			return String( i );
		}
	}
	for ( const n of names ) {
		const i = headers.findIndex( ( h, idx ) => free( idx ) && norm( h ).startsWith( n ) );
		if ( i !== -1 ) {
			return String( i );
		}
	}
	// Last, a header containing a longer name ("contact_channel" → Channel).
	for ( const n of names.filter( ( x ) => x.length >= 5 ) ) {
		const i = headers.findIndex( ( h, idx ) => free( idx ) && norm( h ).includes( n ) );
		if ( i !== -1 ) {
			return String( i );
		}
	}
	return '';
}

function MapRow( { label, value, headers, onChange } ) {
	return (
		<label className="rtcrm-map__row">
			<span>{ label }</span>
			<select value={ value ?? '' } onChange={ ( e ) => onChange( e.target.value ) }>
				<option value="">{ __( '— Not mapped —', 'rayetun-crm' ) }</option>
				{ headers.map( ( h, i ) => (
					<option key={ i } value={ String( i ) }>{ h }</option>
				) ) }
			</select>
		</label>
	);
}

export default function ImportDialog( { fields = [], canDeals = false, onClose, onDone } ) {
	const [ step, setStep ] = useState( 'upload' );
	const [ fileName, setFileName ] = useState( '' );
	const [ headers, setHeaders ] = useState( [] );
	const [ dataRows, setDataRows ] = useState( [] );
	const [ mapping, setMapping ] = useState( {} );
	const [ duplicate, setDuplicate ] = useState( 'skip' );
	const [ withDeals, setWithDeals ] = useState( false );
	const [ pipelines, setPipelines ] = useState( null );
	const [ deal, setDeal ] = useState( { pipeline_id: '', stage_id: '', title: '{company}', value: '', currency: '' } );
	const [ running, setRunning ] = useState( false );
	const [ result, setResult ] = useState( null );
	const [ error, setError ] = useState( null );
	const dialogRef = useDialog( onClose );

	const customTargets = fields.map( ( f ) => ( {
		key: `custom:${ f.field_key }`,
		label: f.type === 'select' && f.options.length
			? sprintf(
				/* translators: 1: field label, 2: comma-separated options. */
				__( '%1$s (%2$s)', 'rayetun-crm' ),
				f.label,
				f.options.join( ', ' )
			)
			: f.label,
		guess: [ f.label, f.field_key ],
	} ) );

	// Load pipelines the first time deals are switched on.
	useEffect( () => {
		if ( ! withDeals || pipelines !== null ) {
			return;
		}
		request( 'pipelines', 'GET' )
			.then( ( list ) => {
				const all = Array.isArray( list ) ? list : [];
				setPipelines( all );
				if ( all.length ) {
					const p = all[ 0 ];
					setDeal( ( d ) => ( { ...d, pipeline_id: String( p.id ), stage_id: p.stages && p.stages.length ? String( p.stages[ 0 ].id ) : '' } ) );
				}
			} )
			.catch( () => setPipelines( [] ) );
	}, [ withDeals, pipelines ] );

	const pipeline = ( pipelines || [] ).find( ( p ) => String( p.id ) === deal.pipeline_id );
	const stages = pipeline && pipeline.stages ? pipeline.stages : [];

	const onFile = async ( e ) => {
		const file = e.target.files && e.target.files[ 0 ];
		if ( ! file ) {
			return;
		}
		setError( null );
		try {
			const text = await file.text();
			const rows = parseCSV( text );
			if ( rows.length < 2 ) {
				setError( __( 'The file has no data rows.', 'rayetun-crm' ) );
				return;
			}
			const hdrs = rows[ 0 ];
			const taken = new Set();
			const initial = {};
			// Custom fields first: their labels are specific ("Tier", "Angle"),
			// so they shouldn't lose a column to a looser built-in guess.
			[ ...customTargets, ...TARGETS, DEAL_TITLE ].forEach( ( t ) => {
				const col = guess( t.guess || [ t.key, t.label ], hdrs, taken );
				initial[ t.key ] = col;
				if ( col !== '' ) {
					taken.add( parseInt( col, 10 ) );
				}
			} );
			setFileName( file.name.replace( /\.csv$/i, '' ) );
			setHeaders( hdrs );
			setDataRows( rows.slice( 1 ) );
			setMapping( initial );
			setStep( 'map' );
		} catch ( err ) {
			setError( err.message || __( 'Could not read the file.', 'rayetun-crm' ) );
		}
	};

	const setMap = ( key ) => ( value ) => setMapping( ( m ) => ( { ...m, [ key ]: value } ) );
	const mapped = ( key ) => mapping[ key ] !== '' && mapping[ key ] !== undefined;

	const run = async () => {
		// Each contact needs an identifier; rows missing all of them are reported as failed.
		if ( ! [ 'email', 'company', 'website', 'linkedin' ].some( mapped ) ) {
			setError( __( 'Map at least one of Email, Company, Website or LinkedIn URL before importing.', 'rayetun-crm' ) );
			return;
		}
		if ( withDeals && ( ! deal.pipeline_id || ! deal.stage_id ) ) {
			setError( __( 'Choose a pipeline and stage for the new deals.', 'rayetun-crm' ) );
			return;
		}
		setRunning( true );
		setError( null );

		const targets = [ ...TARGETS, ...customTargets, ...( withDeals ? [ DEAL_TITLE ] : [] ) ];
		const rows = dataRows.map( ( r ) => {
			const obj = {};
			targets.forEach( ( t ) => {
				if ( ! mapped( t.key ) ) {
					return;
				}
				const cell = r[ parseInt( mapping[ t.key ], 10 ) ] || '';
				if ( t.key.startsWith( 'custom:' ) ) {
					obj.custom = obj.custom || {};
					obj.custom[ t.key.slice( 7 ) ] = cell;
				} else {
					obj[ t.key ] = cell;
				}
			} );
			return obj;
		} );

		const body = { rows, duplicate };
		if ( withDeals ) {
			body.deal = {
				pipeline_id: parseInt( deal.pipeline_id, 10 ),
				stage_id: parseInt( deal.stage_id, 10 ),
				title: deal.title,
				value: deal.value,
				currency: deal.currency,
			};
		}

		try {
			const res = await request( 'contacts/import', 'POST', body );
			setResult( res );
			setStep( 'result' );
		} catch ( err ) {
			setError( err.message || __( 'Import failed.', 'rayetun-crm' ) );
		} finally {
			setRunning( false );
		}
	};

	const failed = result && Array.isArray( result.failed ) ? result.failed : [];

	// The failed rows exactly as they were in the file, plus the reason, so
	// they can be fixed and imported again.
	const downloadFailed = () => {
		downloadCSV(
			`${ fileName || 'import' }-failed-rows.csv`,
			[ ...headers, __( 'Import error', 'rayetun-crm' ) ],
			failed.map( ( f ) => [ ...headers.map( ( h, i ) => ( dataRows[ f.row ] || [] )[ i ] || '' ), f.reason ] )
		);
	};

	return (
		<div className="rtcrm-slideover" role="dialog" aria-modal="true" aria-labelledby="rtcrm-import-title">
			<div className="rtcrm-slideover__backdrop" onClick={ onClose } />
			<div className="rtcrm-modal rtcrm-modal--import" ref={ dialogRef }>
				<header className="rtcrm-slideover__head">
					<h2 id="rtcrm-import-title">{ __( 'Import contacts from CSV', 'rayetun-crm' ) }</h2>
					<button className="rtcrm-iconbtn" onClick={ onClose } aria-label={ __( 'Close', 'rayetun-crm' ) }>×</button>
				</header>

				<div className="rtcrm-slideover__body">
					{ error && <div className="rtcrm-inline-error" role="alert">{ error }</div> }

					{ step === 'upload' && (
						<div className="rtcrm-upload">
							<p className="rtcrm-sub">{ __( 'Choose a .csv file. The first row should be column headers.', 'rayetun-crm' ) }</p>
							<input type="file" accept=".csv,text/csv" onChange={ onFile } />
						</div>
					) }

					{ step === 'map' && (
						<div className="rtcrm-map">
							<p className="rtcrm-sub">
								{ sprintf(
									/* translators: %d: number of rows. */
									_n( '%d row detected. Match your columns to contact fields.', '%d rows detected. Match your columns to contact fields.', dataRows.length, 'rayetun-crm' ),
									dataRows.length
								) }
							</p>

							<div className="rtcrm-fieldgroup-label">{ __( 'Contact fields', 'rayetun-crm' ) }</div>
							{ TARGETS.map( ( t ) => (
								<MapRow key={ t.key } label={ t.label } value={ mapping[ t.key ] } headers={ headers } onChange={ setMap( t.key ) } />
							) ) }

							{ customTargets.length > 0 && (
								<>
									<div className="rtcrm-fieldgroup-label">{ __( 'Custom fields', 'rayetun-crm' ) }</div>
									{ customTargets.map( ( t ) => (
										<MapRow key={ t.key } label={ t.label } value={ mapping[ t.key ] } headers={ headers } onChange={ setMap( t.key ) } />
									) ) }
									<p className="rtcrm-field-hint rtcrm-field-hint--flow">
										{ __( 'A row whose value isn’t one of a field’s options is not imported; it’s listed in the failed rows with the reason.', 'rayetun-crm' ) }
									</p>
								</>
							) }

							<div className="rtcrm-fieldgroup-label">{ __( 'Existing contacts', 'rayetun-crm' ) }</div>
							<p className="rtcrm-field-hint rtcrm-field-hint--flow">
								{ __( 'Matched by email, or by website domain and then company name when a row has no email.', 'rayetun-crm' ) }
							</p>
							<label className="rtcrm-check">
								<input type="radio" name="dup" checked={ duplicate === 'skip' } onChange={ () => setDuplicate( 'skip' ) } />
								<span>{ __( 'Skip existing contacts', 'rayetun-crm' ) }</span>
							</label>
							<label className="rtcrm-check">
								<input type="radio" name="dup" checked={ duplicate === 'update' } onChange={ () => setDuplicate( 'update' ) } />
								<span>{ __( 'Update existing contacts (empty cells keep the current value)', 'rayetun-crm' ) }</span>
							</label>

							{ canDeals && (
								<div className="rtcrm-importdeals">
									<label className="rtcrm-check">
										<input type="checkbox" checked={ withDeals } onChange={ ( e ) => setWithDeals( e.target.checked ) } />
										<span>{ __( 'Also create a deal for each new contact', 'rayetun-crm' ) }</span>
									</label>

									{ withDeals && pipelines === null && <p className="rtcrm-sub">{ __( 'Loading pipelines…', 'rayetun-crm' ) }</p> }

									{ withDeals && pipelines !== null && (
										<div className="rtcrm-importdeals__opts">
											<div className="rtcrm-field-row">
												<label className="rtcrm-field">
													<span>{ __( 'Pipeline', 'rayetun-crm' ) }</span>
													<select
														value={ deal.pipeline_id }
														onChange={ ( e ) => {
															const p = pipelines.find( ( x ) => String( x.id ) === e.target.value );
															setDeal( ( d ) => ( { ...d, pipeline_id: e.target.value, stage_id: p && p.stages && p.stages.length ? String( p.stages[ 0 ].id ) : '' } ) );
														} }
													>
														{ pipelines.map( ( p ) => (
															<option key={ p.id } value={ String( p.id ) }>{ p.name }</option>
														) ) }
													</select>
												</label>
												<label className="rtcrm-field">
													<span>{ __( 'Stage', 'rayetun-crm' ) }</span>
													<select value={ deal.stage_id } onChange={ ( e ) => setDeal( ( d ) => ( { ...d, stage_id: e.target.value } ) ) }>
														{ stages.map( ( s ) => (
															<option key={ s.id } value={ String( s.id ) }>{ s.name }</option>
														) ) }
													</select>
												</label>
											</div>

											<MapRow label={ __( 'Deal title from a column', 'rayetun-crm' ) } value={ mapping.deal_title } headers={ headers } onChange={ setMap( 'deal_title' ) } />
											<label className="rtcrm-field">
												<span>{ mapped( 'deal_title' ) ? __( 'Title when that column is empty', 'rayetun-crm' ) : __( 'Deal title pattern', 'rayetun-crm' ) }</span>
												<input
													type="text"
													value={ deal.title }
													onChange={ ( e ) => setDeal( ( d ) => ( { ...d, title: e.target.value } ) ) }
													aria-describedby="rtcrm-import-title-hint"
												/>
											</label>
											<p id="rtcrm-import-title-hint" className="rtcrm-field-hint">
												{ __( 'Use {company}, {name}, {first_name}, {last_name}, {website} or {email}.', 'rayetun-crm' ) }
											</p>

											<div className="rtcrm-field-row">
												<label className="rtcrm-field">
													<span>{ __( 'Value', 'rayetun-crm' ) }</span>
													<input type="number" min="0" step="0.01" value={ deal.value } onChange={ ( e ) => setDeal( ( d ) => ( { ...d, value: e.target.value } ) ) } />
												</label>
												<label className="rtcrm-field" style={ { flex: '0 0 110px' } }>
													<span>{ __( 'Currency', 'rayetun-crm' ) }</span>
													<input type="text" maxLength={ 4 } value={ deal.currency } placeholder="$" onChange={ ( e ) => setDeal( ( d ) => ( { ...d, currency: e.target.value } ) ) } />
												</label>
											</div>
											<p className="rtcrm-field-hint rtcrm-field-hint--flow">
												{ __( 'Deals are only created for new contacts, not for existing ones that are skipped or updated.', 'rayetun-crm' ) }
											</p>
										</div>
									) }
								</div>
							) }
						</div>
					) }

					{ step === 'result' && result && (
						<div className="rtcrm-result">
							<ul className="rtcrm-facts">
								<li><span>{ __( 'Created', 'rayetun-crm' ) }</span><strong>{ result.created }</strong></li>
								<li><span>{ __( 'Updated', 'rayetun-crm' ) }</span><strong>{ result.updated }</strong></li>
								<li><span>{ __( 'Skipped', 'rayetun-crm' ) }</span><strong>{ result.skipped }</strong></li>
								<li><span>{ __( 'Errors', 'rayetun-crm' ) }</span><strong>{ result.errors }</strong></li>
								{ withDeals && <li><span>{ __( 'Deals created', 'rayetun-crm' ) }</span><strong>{ result.deals || 0 }</strong></li> }
							</ul>

							{ failed.length > 0 && (
								<div className="rtcrm-failed">
									<div className="rtcrm-fieldgroup-label">{ __( 'Rows not imported', 'rayetun-crm' ) }</div>
									<ul className="rtcrm-failed__list">
										{ failed.slice( 0, 5 ).map( ( f ) => (
											<li key={ f.row }>
												<strong>
													{ sprintf(
														/* translators: %d: line number in the CSV file (header is line 1). */
														__( 'Line %d:', 'rayetun-crm' ),
														f.row + 2
													) }
												</strong>{ ' ' }
												{ f.reason }
											</li>
										) ) }
									</ul>
									{ failed.length > 5 && (
										<p className="rtcrm-sub">
											{ sprintf(
												/* translators: %d: number of further failed rows. */
												_n( 'and %d more.', 'and %d more.', failed.length - 5, 'rayetun-crm' ),
												failed.length - 5
											) }
										</p>
									) }
									<button type="button" className="rtcrm-btn rtcrm-btn--ghost" onClick={ downloadFailed }>
										{ __( 'Download failed rows (CSV)', 'rayetun-crm' ) }
									</button>
								</div>
							) }
						</div>
					) }
				</div>

				<footer className="rtcrm-slideover__foot">
					<div className="rtcrm-spacer" />
					{ step === 'map' && (
						<>
							<button className="rtcrm-btn rtcrm-btn--ghost" onClick={ () => setStep( 'upload' ) } disabled={ running }>
								{ __( 'Back', 'rayetun-crm' ) }
							</button>
							<button className="rtcrm-btn rtcrm-btn--primary" onClick={ run } disabled={ running }>
								{ running ? __( 'Importing…', 'rayetun-crm' ) : __( 'Import', 'rayetun-crm' ) }
							</button>
						</>
					) }
					{ step === 'result' && (
						<button className="rtcrm-btn rtcrm-btn--primary" onClick={ onDone }>
							{ __( 'Done', 'rayetun-crm' ) }
						</button>
					) }
					{ step === 'upload' && (
						<button className="rtcrm-btn rtcrm-btn--ghost" onClick={ onClose }>
							{ __( 'Cancel', 'rayetun-crm' ) }
						</button>
					) }
				</footer>
			</div>
		</div>
	);
}
