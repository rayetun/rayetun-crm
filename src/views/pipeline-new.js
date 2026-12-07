/**
 * Slide-over for creating a pipeline: a name, and either the default stages
 * or a copy of another pipeline's stages.
 */
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { request } from '../lib/api';
import useDialog from '../lib/use-dialog';

export default function PipelineNew( { pipelines, copyFrom = 0, onClose, onCreated } ) {
	const [ name, setName ] = useState( '' );
	const [ mode, setMode ] = useState( copyFrom ? 'copy' : 'default' );
	const [ source, setSource ] = useState( String( copyFrom || ( pipelines[ 0 ] ? pipelines[ 0 ].id : '' ) ) );
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( null );
	const dialogRef = useDialog( onClose );

	const sourcePipeline = pipelines.find( ( p ) => String( p.id ) === source );

	const save = async ( e ) => {
		e.preventDefault();
		if ( ! name.trim() ) {
			return;
		}
		setSaving( true );
		setError( null );
		try {
			const created = await request( 'pipelines', 'POST', {
				name: name.trim(),
				copy_from: mode === 'copy' ? parseInt( source, 10 ) || 0 : 0,
			} );
			onCreated( created );
		} catch ( err ) {
			setError( err.message || __( 'Could not create the pipeline.', 'rayetun-crm' ) );
			setSaving( false );
		}
	};

	return (
		<div className="rtcrm-slideover" role="dialog" aria-modal="true" aria-labelledby="rtcrm-newpipe-title">
			<div className="rtcrm-slideover__backdrop" onClick={ onClose } />
			<form className="rtcrm-slideover__panel" ref={ dialogRef } onSubmit={ save }>
				<header className="rtcrm-slideover__head">
					<h2 id="rtcrm-newpipe-title">{ __( 'New pipeline', 'rayetun-crm' ) }</h2>
					<button type="button" className="rtcrm-iconbtn" onClick={ onClose } aria-label={ __( 'Close', 'rayetun-crm' ) }>×</button>
				</header>

				<div className="rtcrm-slideover__body">
					{ error && <div className="rtcrm-inline-error" role="alert">{ error }</div> }

					<label className="rtcrm-field">
						<span>{ __( 'Name', 'rayetun-crm' ) } *</span>
						<input type="text" value={ name } onChange={ ( e ) => setName( e.target.value ) } maxLength={ 191 } required />
					</label>

					<fieldset className="rtcrm-segmented rtcrm-newpipe__stages">
						<legend>{ __( 'Starting stages', 'rayetun-crm' ) }</legend>
						<label className="rtcrm-check">
							<input type="radio" name="rtcrm-newpipe-stages" checked={ mode === 'default' } onChange={ () => setMode( 'default' ) } />
							<span>{ __( 'Default stages', 'rayetun-crm' ) }</span>
						</label>
						{ pipelines.length > 0 && (
							<label className="rtcrm-check">
								<input type="radio" name="rtcrm-newpipe-stages" checked={ mode === 'copy' } onChange={ () => setMode( 'copy' ) } />
								<span>{ __( 'Copy stages from another pipeline', 'rayetun-crm' ) }</span>
							</label>
						) }
					</fieldset>

					{ mode === 'default' && (
						<p className="rtcrm-field-hint rtcrm-field-hint--flow">
							{ __( 'Four open stages, then Won and Lost. You can rename and change them afterwards.', 'rayetun-crm' ) }
						</p>
					) }

					{ mode === 'copy' && (
						<>
							<label className="rtcrm-field">
								<span>{ __( 'Copy stages from', 'rayetun-crm' ) }</span>
								<select value={ source } onChange={ ( e ) => setSource( e.target.value ) }>
									{ pipelines.map( ( p ) => <option key={ p.id } value={ String( p.id ) }>{ p.name }</option> ) }
								</select>
							</label>
							{ sourcePipeline && (
								<ol className="rtcrm-stagepreview" aria-label={ __( 'Stages that will be copied', 'rayetun-crm' ) }>
									{ sourcePipeline.stages.map( ( s ) => (
										<li key={ s.id }>
											<span className="rtcrm-col__dot" style={ { '--dot': s.color } } aria-hidden="true" />
											{ s.name }
											{ s.is_won && <span className="rtcrm-stagepreview__kind">{ __( 'Won', 'rayetun-crm' ) }</span> }
											{ s.is_lost && <span className="rtcrm-stagepreview__kind">{ __( 'Lost', 'rayetun-crm' ) }</span> }
										</li>
									) ) }
								</ol>
							) }
							<p className="rtcrm-field-hint rtcrm-field-hint--flow">{ __( 'Only the stages are copied, not the deals.', 'rayetun-crm' ) }</p>
						</>
					) }
				</div>

				<footer className="rtcrm-slideover__foot">
					<div className="rtcrm-spacer" />
					<button type="button" className="rtcrm-btn rtcrm-btn--ghost" onClick={ onClose } disabled={ saving }>
						{ __( 'Cancel', 'rayetun-crm' ) }
					</button>
					<button type="submit" className="rtcrm-btn rtcrm-btn--primary" disabled={ saving || ! name.trim() }>
						{ saving ? __( 'Creating…', 'rayetun-crm' ) : __( 'Create pipeline', 'rayetun-crm' ) }
					</button>
				</footer>
			</form>
		</div>
	);
}
