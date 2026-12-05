/**
 * CSV import wizard: upload → map columns (contact and custom fields, new
 * text fields for unmatched columns, tag splitting) → choose duplicate
 * handling and, optionally, a deal per new contact → check the file (a dry
 * run: counts, values that don't fit a field and what to do with them, new
 * tags) → import → results, with a download of the rows that failed and why.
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

/**
 * Turns a column header into a field name: "lead_offer" → "Lead offer".
 *
 * @param {string} header Column header.
 * @return {string} Field name.
 */
function prettify( header ) {
	const s = String( header ).replace( /[_\-]+/g, ' ' ).replace( /\s+/g, ' ' ).trim();
	return s ? s.charAt( 0 ).toUpperCase() + s.slice( 1 ) : '';
}

/**
 * Lists values as “a”, “b”, “c”.
 *
 * @param {string[]} values Values.
 * @return {string} Quoted list.
 */
const quoted = ( values ) => values.map( ( v ) => `“${ v }”` ).join( ', ' );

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

export default function ImportDialog( { fields = [], canDeals = false, canManage = false, onClose, onDone } ) {
	const [ step, setStep ] = useState( 'upload' );
	const [ tagSplit, setTagSplit ] = useState( 'comma' );
	const [ newCols, setNewCols ] = useState( {} );
	const [ mismatch, setMismatch ] = useState( {} );
	const [ check, setCheck ] = useState( null );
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
			setNewCols( {} );
			setMismatch( {} );
			setCheck( null );
			setStep( 'map' );
		} catch ( err ) {
			setError( err.message || __( 'Could not read the file.', 'rayetun-crm' ) );
		}
	};

	const setMap = ( key ) => ( value ) => setMapping( ( m ) => ( { ...m, [ key ]: value } ) );
	const mapped = ( key ) => mapping[ key ] !== '' && mapping[ key ] !== undefined;

	const targets = [ ...TARGETS, ...customTargets, ...( withDeals ? [ DEAL_TITLE ] : [] ) ];

	// Columns no field takes: the ones with data can become new text fields,
	// the empty ones are only listed.
	const used = new Set( targets.filter( ( t ) => mapped( t.key ) ).map( ( t ) => parseInt( mapping[ t.key ], 10 ) ) );
	const unmatched = headers.map( ( h, i ) => i ).filter( ( i ) => ! used.has( i ) );
	const hasData = ( i ) => dataRows.some( ( r ) => ( r[ i ] || '' ).trim() !== '' );
	const filledCols = unmatched.filter( hasData );
	const emptyCols = unmatched.filter( ( i ) => ! hasData( i ) );
	const newFieldCols = canManage ? filledCols.filter( ( i ) => newCols[ i ] && newCols[ i ].on ) : [];
	const newLabel = ( i ) => ( newCols[ i ] && newCols[ i ].label !== undefined ? newCols[ i ].label : prettify( headers[ i ] ) );
	const toggleNewCol = ( i, on ) => setNewCols( ( c ) => ( { ...c, [ i ]: { label: newLabel( i ), ...c[ i ], on } } ) );
	const setNewLabel = ( i, label ) => setNewCols( ( c ) => ( { ...c, [ i ]: { ...c[ i ], on: true, label } } ) );

	// A value that doesn't fit a field: leave it empty unless chosen otherwise.
	const modeFor = ( key ) => mismatch[ key ] || 'empty';

	const buildBody = ( dryRun, choices ) => {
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
			newFieldCols.forEach( ( i ) => {
				obj.custom = obj.custom || {};
				obj.custom[ `new:${ i }` ] = r[ i ] || '';
			} );
			return obj;
		} );

		const mismatchBody = {};
		customTargets.forEach( ( t ) => {
			if ( mapped( t.key ) ) {
				const key = t.key.slice( 7 );
				mismatchBody[ key ] = choices[ key ] || 'empty';
			}
		} );

		const body = {
			rows,
			duplicate,
			dry_run: dryRun,
			mismatch: mismatchBody,
			tag_split: tagSplit,
			new_fields: newFieldCols.map( ( i ) => ( { key: `new:${ i }`, label: newLabel( i ).trim() } ) ),
		};
		if ( withDeals ) {
			body.deal = {
				pipeline_id: parseInt( deal.pipeline_id, 10 ),
				stage_id: parseInt( deal.stage_id, 10 ),
				title: deal.title,
				value: deal.value,
				currency: deal.currency,
			};
		}
		return body;
	};

	const send = async ( dryRun, choices = mismatch ) => {
		setRunning( true );
		setError( null );
		try {
			const res = await request( 'contacts/import', 'POST', buildBody( dryRun, choices ) );
			if ( dryRun ) {
				setCheck( res );
				setStep( 'check' );
			} else {
				setResult( res );
				setStep( 'result' );
			}
		} catch ( err ) {
			setError( err.message || __( 'Import failed.', 'rayetun-crm' ) );
		} finally {
			setRunning( false );
		}
	};

	const checkFile = () => {
		// Each contact needs an identifier; rows missing all of them are reported as failed.
		if ( ! [ 'email', 'company', 'website', 'linkedin' ].some( mapped ) ) {
			setError( __( 'Map at least one of Email, Company, Website or LinkedIn URL before importing.', 'rayetun-crm' ) );
			return;
		}
		if ( withDeals && ( ! deal.pipeline_id || ! deal.stage_id ) ) {
			setError( __( 'Choose a pipeline and stage for the new deals.', 'rayetun-crm' ) );
			return;
		}
		if ( newFieldCols.some( ( i ) => newLabel( i ).trim() === '' ) ) {
			setError( __( 'Give each new field a name.', 'rayetun-crm' ) );
			return;
		}
		send( true );
	};

	// Changing what happens to a field's values checks the file again.
	const choose = ( key, mode ) => {
		const next = { ...mismatch, [ key ]: mode };
		setMismatch( next );
		send( true, next );
	};

	const failed = result && Array.isArray( result.failed ) ? result.failed : [];
	const checkFailed = check && Array.isArray( check.failed ) ? check.failed : [];
	const issues = check && Array.isArray( check.issues ) ? check.issues : [];
	const fieldDef = ( key ) => fields.find( ( f ) => f.field_key === key );

	// The failed rows exactly as they were in the file, plus the reason, so
	// they can be fixed and imported again.
	const downloadFailed = ( list ) => {
		downloadCSV(
			`${ fileName || 'import' }-failed-rows.csv`,
			[ ...headers, __( 'Import error', 'rayetun-crm' ) ],
			list.map( ( f ) => [ ...headers.map( ( h, i ) => ( dataRows[ f.row ] || [] )[ i ] || '' ), f.reason ] )
		);
	};

	const failedList = ( list, label ) => (
		<div className="rtcrm-failed">
			<div className="rtcrm-fieldgroup-label">{ label }</div>
			<ul className="rtcrm-failed__list">
				{ list.slice( 0, 5 ).map( ( f ) => (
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
			{ list.length > 5 && (
				<p className="rtcrm-sub">
					{ sprintf(
						/* translators: %d: number of further items not listed. */
						_n( 'and %d more.', 'and %d more.', list.length - 5, 'rayetun-crm' ),
						list.length - 5
					) }
				</p>
			) }
			<button type="button" className="rtcrm-btn rtcrm-btn--ghost" onClick={ () => downloadFailed( list ) }>
				{ __( 'Download failed rows (CSV)', 'rayetun-crm' ) }
			</button>
		</div>
	);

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
							{ mapped( 'tags' ) && (
								<label className="rtcrm-map__row rtcrm-map__row--sub">
									<span>{ __( 'Split tags', 'rayetun-crm' ) }</span>
									<select value={ tagSplit } onChange={ ( e ) => setTagSplit( e.target.value ) }>
										<option value="comma">{ __( 'At commas', 'rayetun-crm' ) }</option>
										<option value="semicolon">{ __( 'At semicolons', 'rayetun-crm' ) }</option>
										<option value="none">{ __( 'Don’t split: one tag per cell', 'rayetun-crm' ) }</option>
									</select>
								</label>
							) }

							{ customTargets.length > 0 && (
								<>
									<div className="rtcrm-fieldgroup-label">{ __( 'Custom fields', 'rayetun-crm' ) }</div>
									{ customTargets.map( ( t ) => (
										<MapRow key={ t.key } label={ t.label } value={ mapping[ t.key ] } headers={ headers } onChange={ setMap( t.key ) } />
									) ) }
									<p className="rtcrm-field-hint rtcrm-field-hint--flow">
										{ __( 'When you check the file, values that don’t fit a field are listed and you choose what happens to them.', 'rayetun-crm' ) }
									</p>
								</>
							) }

							{ unmatched.length > 0 && (
								<div className="rtcrm-newcols">
									<div className="rtcrm-fieldgroup-label">{ __( 'Columns not imported', 'rayetun-crm' ) }</div>
									{ filledCols.length > 0 && ! canManage && (
										<p className="rtcrm-field-hint rtcrm-field-hint--flow">
											{ sprintf(
												/* translators: %s: comma-separated column names. */
												__( 'No field takes these columns, so they are left out: %s.', 'rayetun-crm' ),
												filledCols.map( ( i ) => headers[ i ] ).join( ', ' )
											) }
										</p>
									) }
									{ filledCols.length > 0 && canManage && (
										<>
											<p className="rtcrm-field-hint rtcrm-field-hint--flow">
												{ __( 'No field takes these columns. Tick one to keep it as a new text field on each contact.', 'rayetun-crm' ) }
											</p>
											{ filledCols.map( ( i ) => {
												const on = !! ( newCols[ i ] && newCols[ i ].on );
												return (
													<div className="rtcrm-newcol" key={ i }>
														<label className="rtcrm-check">
															<input type="checkbox" checked={ on } onChange={ ( e ) => toggleNewCol( i, e.target.checked ) } />
															<span>
																{ sprintf(
																	/* translators: %s: column name from the file. */
																	__( 'Import “%s” as a new text field', 'rayetun-crm' ),
																	headers[ i ]
																) }
															</span>
														</label>
														{ on && (
															<label className="rtcrm-newcol__name">
																<span>{ __( 'Field name', 'rayetun-crm' ) }</span>
																<input type="text" value={ newLabel( i ) } onChange={ ( e ) => setNewLabel( i, e.target.value ) } />
															</label>
														) }
													</div>
												);
											} ) }
										</>
									) }
									{ emptyCols.length > 0 && (
										<p className="rtcrm-field-hint rtcrm-field-hint--flow">
											{ sprintf(
												/* translators: %s: comma-separated column names. */
												__( 'Empty in every row: %s.', 'rayetun-crm' ),
												emptyCols.map( ( i ) => headers[ i ] || sprintf(
													/* translators: %d: column number. */
													__( 'column %d', 'rayetun-crm' ),
													i + 1
												) ).join( ', ' )
											) }
										</p>
									) }
								</div>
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

					{ step === 'check' && check && (
						<div className="rtcrm-check-result" aria-busy={ running }>
							<p className="rtcrm-sub">{ __( 'Nothing has been saved yet. This is what importing the file would do:', 'rayetun-crm' ) }</p>
							<ul className="rtcrm-facts">
								<li><span>{ __( 'New contacts', 'rayetun-crm' ) }</span><strong>{ check.created }</strong></li>
								{ duplicate === 'update'
									? <li><span>{ __( 'Existing contacts updated', 'rayetun-crm' ) }</span><strong>{ check.updated }</strong></li>
									: <li><span>{ __( 'Already in the CRM, skipped', 'rayetun-crm' ) }</span><strong>{ check.skipped }</strong></li> }
								<li><span>{ __( 'Rows not imported', 'rayetun-crm' ) }</span><strong>{ check.errors }</strong></li>
								{ withDeals && <li><span>{ __( 'New deals', 'rayetun-crm' ) }</span><strong>{ check.deals || 0 }</strong></li> }
							</ul>

							{ issues.map( ( issue ) => {
								const def = fieldDef( issue.field_key );
								const mode = modeFor( issue.field_key );
								const name = `rtcrm-mismatch-${ issue.field_key }`;
								const canAdd = canManage && issue.type === 'select';
								return (
									<fieldset className="rtcrm-issue" key={ issue.field_key } disabled={ running }>
										<legend>
											{ sprintf(
												/* translators: 1: field name, 2: number of rows. */
												_n( '%1$s: %2$d row has a value that doesn’t fit', '%1$s: %2$d rows have a value that doesn’t fit', issue.rows, 'rayetun-crm' ),
												issue.label,
												issue.rows
											) }
										</legend>
										<p className="rtcrm-field-hint">
											{ issue.values > issue.examples.length
												? sprintf(
													/* translators: 1: quoted example values, 2: number of different values. */
													__( 'For example %1$s (%2$d different values).', 'rayetun-crm' ),
													quoted( issue.examples ),
													issue.values
												)
												: sprintf(
													/* translators: %s: quoted values. */
													__( 'Values: %s.', 'rayetun-crm' ),
													quoted( issue.examples )
												) }
											{ def && def.type === 'select' && def.options.length > 0 && ' ' + sprintf(
												/* translators: %s: comma-separated options of the field. */
												__( 'The field’s options are: %s.', 'rayetun-crm' ),
												def.options.join( ', ' )
											) }
										</p>
										<label className="rtcrm-check">
											<input type="radio" name={ name } checked={ mode === 'empty' } onChange={ () => choose( issue.field_key, 'empty' ) } />
											<span>{ __( 'Leave the field empty and import the row', 'rayetun-crm' ) }</span>
										</label>
										{ canAdd && (
											<label className="rtcrm-check">
												<input type="radio" name={ name } checked={ mode === 'add' } onChange={ () => choose( issue.field_key, 'add' ) } />
												<span>
													{ sprintf(
														/* translators: %d: number of new options. */
														_n( 'Add the value as a new option (%d new option)', 'Add the values as new options (%d new options)', issue.values, 'rayetun-crm' ),
														issue.values
													) }
												</span>
											</label>
										) }
										<label className="rtcrm-check">
											<input type="radio" name={ name } checked={ mode === 'skip' } onChange={ () => choose( issue.field_key, 'skip' ) } />
											<span>{ __( 'Don’t import these rows', 'rayetun-crm' ) }</span>
										</label>
										{ mode === 'add' && check.new_options && check.new_options[ issue.field_key ] && (
											<p className="rtcrm-field-hint">
												{ sprintf(
													/* translators: %s: comma-separated new options. */
													__( 'New options: %s', 'rayetun-crm' ),
													quoted( check.new_options[ issue.field_key ].slice( 0, 10 ) )
												) }
												{ check.new_options[ issue.field_key ].length > 10 && ' ' + sprintf(
													/* translators: %d: number of further items not listed. */
													_n( 'and %d more.', 'and %d more.', check.new_options[ issue.field_key ].length - 10, 'rayetun-crm' ),
													check.new_options[ issue.field_key ].length - 10
												) }
											</p>
										) }
									</fieldset>
								);
							} ) }

							{ newFieldCols.length > 0 && (
								<>
									<div className="rtcrm-fieldgroup-label">{ __( 'New text fields', 'rayetun-crm' ) }</div>
									<p className="rtcrm-field-hint rtcrm-field-hint--flow">{ newFieldCols.map( ( i ) => newLabel( i ).trim() ).join( ', ' ) }</p>
								</>
							) }

							{ check.new_tags_total > 0 && (
								<>
									<div className="rtcrm-fieldgroup-label">
										{ sprintf(
											/* translators: %d: number of tags. */
											_n( '%d new tag', '%d new tags', check.new_tags_total, 'rayetun-crm' ),
											check.new_tags_total
										) }
									</div>
									<p className="rtcrm-field-hint rtcrm-field-hint--flow">
										{ check.new_tags.slice( 0, 10 ).map( ( t ) => t.name ).join( ', ' ) }
										{ check.new_tags_total > 10 && ' ' + sprintf(
											/* translators: %d: number of further items not listed. */
											_n( 'and %d more.', 'and %d more.', check.new_tags_total - 10, 'rayetun-crm' ),
											check.new_tags_total - 10
										) }
									</p>
								</>
							) }

							{ checkFailed.length > 0 && failedList( checkFailed, __( 'Rows that won’t be imported', 'rayetun-crm' ) ) }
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

							{ ( result.fields_created || [] ).length > 0 && (
								<p className="rtcrm-field-hint rtcrm-field-hint--flow">
									{ sprintf(
										/* translators: %s: comma-separated field names. */
										__( 'New fields: %s.', 'rayetun-crm' ),
										result.fields_created.join( ', ' )
									) }
								</p>
							) }
							{ Object.keys( result.new_options || {} ).map( ( key ) => (
								<p className="rtcrm-field-hint rtcrm-field-hint--flow" key={ key }>
									{ sprintf(
										/* translators: 1: field name, 2: comma-separated options. */
										__( 'Options added to %1$s: %2$s.', 'rayetun-crm' ),
										( fieldDef( key ) || { label: key } ).label,
										result.new_options[ key ].join( ', ' )
									) }
								</p>
							) ) }
							{ ( result.issues || [] ).filter( ( i ) => i.mode === 'empty' ).map( ( i ) => (
								<p className="rtcrm-field-hint rtcrm-field-hint--flow" key={ i.field_key }>
									{ sprintf(
										/* translators: 1: field name, 2: number of rows. */
										_n( '%1$s was left empty on %2$d row.', '%1$s was left empty on %2$d rows.', i.rows, 'rayetun-crm' ),
										i.label,
										i.rows
									) }
								</p>
							) ) }

							{ failed.length > 0 && failedList( failed, __( 'Rows not imported', 'rayetun-crm' ) ) }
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
							<button className="rtcrm-btn rtcrm-btn--primary" onClick={ checkFile } disabled={ running }>
								{ running ? __( 'Checking…', 'rayetun-crm' ) : __( 'Check file', 'rayetun-crm' ) }
							</button>
						</>
					) }
					{ step === 'check' && (
						<>
							<button className="rtcrm-btn rtcrm-btn--ghost" onClick={ () => setStep( 'map' ) } disabled={ running }>
								{ __( 'Back', 'rayetun-crm' ) }
							</button>
							<button className="rtcrm-btn rtcrm-btn--primary" onClick={ () => send( false ) } disabled={ running || ! check || ( check.created + check.updated ) === 0 }>
								{ running ? __( 'Working…', 'rayetun-crm' ) : __( 'Import', 'rayetun-crm' ) }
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
