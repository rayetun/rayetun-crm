/**
 * Compact pipeline dropdown for report cards. Hidden when there is only one
 * pipeline (or the pipeline routes are off).
 */
import { useState, useEffect } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { request } from '../lib/api';

export default function PipelinePicker( { value, onChange } ) {
	const [ pipelines, setPipelines ] = useState( [] );

	useEffect( () => {
		request( 'pipelines', 'GET' )
			.then( ( list ) => setPipelines( Array.isArray( list ) ? list : [] ) )
			.catch( () => setPipelines( [] ) );
	}, [] );

	if ( pipelines.length < 2 ) {
		return null;
	}

	return (
		<label className="rtcrm-minipick">
			<span>{ __( 'Pipeline', 'rayetun-crm' ) }</span>
			<select value={ String( value || '' ) } onChange={ ( e ) => onChange( parseInt( e.target.value, 10 ) ) }>
				{ pipelines.map( ( p ) => <option key={ p.id } value={ String( p.id ) }>{ p.name }</option> ) }
			</select>
		</label>
	);
}
