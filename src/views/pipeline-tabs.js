/**
 * Pipeline tabs: one tab per pipeline with its open-deal count.
 *
 * Follows the ARIA tabs pattern with manual activation: the arrow keys,
 * Home and End move focus between tabs, Enter or Space opens one (each
 * switch loads a board). Only the selected tab is in the Tab order. The row
 * scrolls sideways when the tabs don't fit and keeps the selected tab in view.
 */
import { useRef, useEffect, useCallback } from '@wordpress/element';
import { __, sprintf, _n } from '@wordpress/i18n';

export const PANEL_ID = 'rtcrm-pipeline-panel';
export const tabId = ( id ) => `rtcrm-pipeline-tab-${ id }`;

export default function PipelineTabs( { pipelines, selected, onSelect } ) {
	const listRef = useRef( null );

	const updateFade = useCallback( () => {
		const el = listRef.current;
		if ( ! el ) {
			return;
		}
		el.classList.toggle( 'has-more-left', el.scrollLeft > 2 );
		el.classList.toggle( 'has-more-right', el.scrollLeft + el.clientWidth < el.scrollWidth - 2 );
	}, [] );

	useEffect( () => {
		window.addEventListener( 'resize', updateFade );
		return () => window.removeEventListener( 'resize', updateFade );
	}, [ updateFade ] );

	// Keep the selected tab in view, without scrolling the page itself.
	useEffect( () => {
		const el = listRef.current;
		const tab = el && el.querySelector( '[aria-selected="true"]' );
		if ( tab && el.scrollWidth > el.clientWidth ) {
			const left = tab.offsetLeft - el.offsetLeft;
			if ( left < el.scrollLeft || left + tab.offsetWidth > el.scrollLeft + el.clientWidth ) {
				el.scrollLeft = left - ( el.clientWidth - tab.offsetWidth ) / 2;
			}
		}
		updateFade();
	}, [ selected, pipelines, updateFade ] );

	const onKeyDown = ( e ) => {
		const tabs = Array.from( listRef.current.querySelectorAll( '[role="tab"]' ) );
		const index = tabs.indexOf( e.target );
		if ( index < 0 ) {
			return;
		}
		const rtl = document.documentElement.dir === 'rtl';
		let next = -1;
		if ( e.key === ( rtl ? 'ArrowLeft' : 'ArrowRight' ) ) {
			next = ( index + 1 ) % tabs.length;
		} else if ( e.key === ( rtl ? 'ArrowRight' : 'ArrowLeft' ) ) {
			next = ( index - 1 + tabs.length ) % tabs.length;
		} else if ( e.key === 'Home' ) {
			next = 0;
		} else if ( e.key === 'End' ) {
			next = tabs.length - 1;
		}
		if ( next >= 0 ) {
			e.preventDefault();
			tabs[ next ].focus();
			const el = listRef.current;
			const tab = tabs[ next ];
			const left = tab.offsetLeft - el.offsetLeft;
			if ( left < el.scrollLeft || left + tab.offsetWidth > el.scrollLeft + el.clientWidth ) {
				el.scrollLeft = left - ( el.clientWidth - tab.offsetWidth ) / 2;
			}
		}
	};

	return (
		<div
			className="rtcrm-ptabs"
			role="tablist"
			aria-label={ __( 'Pipelines', 'rayetun-crm' ) }
			ref={ listRef }
			onScroll={ updateFade }
			onKeyDown={ onKeyDown }
		>
			{ pipelines.map( ( p ) => {
				const isSelected = p.id === selected;
				return (
					<button
						key={ p.id }
						type="button"
						role="tab"
						id={ tabId( p.id ) }
						className={ 'rtcrm-ptab' + ( isSelected ? ' is-active' : '' ) }
						aria-selected={ isSelected }
						aria-controls={ PANEL_ID }
						tabIndex={ isSelected ? 0 : -1 }
						onClick={ () => ! isSelected && onSelect( p.id ) }
					>
						<span className="rtcrm-ptab__name">{ p.name }</span>
						<span className="rtcrm-ptab__count">
							<span aria-hidden="true">{ p.open_count || 0 }</span>
							<span className="rtcrm-sr-only">
								{ sprintf(
									/* translators: %d: number of open deals. */
									_n( '%d open deal', '%d open deals', p.open_count || 0, 'rayetun-crm' ),
									p.open_count || 0
								) }
							</span>
						</span>
					</button>
				);
			} ) }
		</div>
	);
}
