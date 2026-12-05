/**
 * Lightweight charts (no external dependency).
 *
 * The SVG charts are drawn at the container's real pixel width (measured with
 * a ResizeObserver) instead of a scaled viewBox, so text, lines and dots keep
 * the same size on every screen.
 */
import { useState, useRef, useLayoutEffect } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Categorical colours, assigned in this fixed order (never cycled). Checked
 * for colour-blind separation; slot 1 is the brand indigo.
 */
export const PALETTE = [ '#6366f1', '#f47230', '#00b894', '#f2a600', '#ee7fac', '#008a17', '#257de0', '#ec4647' ];
const OTHER = '#a3a8b8';
const ACCENT = '#6366f1';
const INK = '#1f2333';
const MUTED = '#6b7280';
const GRID = '#eceef3';

const fmt = ( n ) => Number( n ).toLocaleString( undefined, { maximumFractionDigits: 1 } );
const compact = ( n ) => ( Math.abs( n ) >= 10000 ? Number( n ).toLocaleString( undefined, { notation: 'compact', maximumFractionDigits: 1 } ) : fmt( n ) );

/**
 * Width of an element, kept up to date as it resizes.
 *
 * @return {Array} [ ref, width ].
 */
function useWidth() {
	const ref = useRef( null );
	const [ width, setWidth ] = useState( 0 );
	useLayoutEffect( () => {
		const el = ref.current;
		if ( ! el ) {
			return undefined;
		}
		setWidth( el.clientWidth );
		if ( typeof window.ResizeObserver === 'undefined' ) {
			return undefined;
		}
		const ro = new window.ResizeObserver( ( entries ) => setWidth( Math.round( entries[ 0 ].contentRect.width ) ) );
		ro.observe( el );
		return () => ro.disconnect();
	}, [] );
	return [ ref, width ];
}

/**
 * Round axis ticks (0, 2, 4 … / 0, 50, 100 …) covering max.
 *
 * @param {number} max Largest value.
 * @return {Array} Ticks, starting at 0.
 */
function niceTicks( max ) {
	const raw = Math.max( 1, max ) / 4;
	const mag = Math.pow( 10, Math.floor( Math.log10( raw ) ) );
	const f = raw / mag;
	const step = Math.max( 1, ( f <= 1 ? 1 : f <= 2 ? 2 : f <= 5 ? 5 : 10 ) * mag );
	const top = Math.max( step, Math.ceil( Math.max( 1, max ) / step ) * step );
	const ticks = [];
	for ( let t = 0; t <= top + step / 2; t += step ) {
		ticks.push( t );
	}
	return ticks;
}

/**
 * Smooth path through the points that never overshoots them (monotone cubic).
 *
 * @param {Array} pts [[x, y]].
 * @return {string} SVG path data.
 */
function monotonePath( pts ) {
	const n = pts.length;
	if ( n === 0 ) {
		return '';
	}
	if ( n < 3 ) {
		return pts.map( ( p, i ) => ( i ? 'L' : 'M' ) + p[ 0 ] + ',' + p[ 1 ] ).join( '' );
	}
	const m = [];
	for ( let i = 0; i < n - 1; i++ ) {
		m.push( ( pts[ i + 1 ][ 1 ] - pts[ i ][ 1 ] ) / ( pts[ i + 1 ][ 0 ] - pts[ i ][ 0 ] ) );
	}
	const t = [ m[ 0 ] ];
	for ( let i = 1; i < n - 1; i++ ) {
		t.push( m[ i - 1 ] * m[ i ] <= 0 ? 0 : ( m[ i - 1 ] + m[ i ] ) / 2 );
	}
	t.push( m[ n - 2 ] );
	for ( let i = 0; i < n - 1; i++ ) {
		if ( m[ i ] === 0 ) {
			t[ i ] = 0;
			t[ i + 1 ] = 0;
			continue;
		}
		const a = t[ i ] / m[ i ];
		const b = t[ i + 1 ] / m[ i ];
		const s = a * a + b * b;
		if ( s > 9 ) {
			const k = 3 / Math.sqrt( s );
			t[ i ] = k * a * m[ i ];
			t[ i + 1 ] = k * b * m[ i ];
		}
	}
	let d = `M${ pts[ 0 ][ 0 ] },${ pts[ 0 ][ 1 ] }`;
	for ( let i = 0; i < n - 1; i++ ) {
		const dx = ( pts[ i + 1 ][ 0 ] - pts[ i ][ 0 ] ) / 3;
		d += `C${ pts[ i ][ 0 ] + dx },${ pts[ i ][ 1 ] + t[ i ] * dx } ${ pts[ i + 1 ][ 0 ] - dx },${ pts[ i + 1 ][ 1 ] - t[ i + 1 ] * dx } ${ pts[ i + 1 ][ 0 ] },${ pts[ i + 1 ][ 1 ] }`;
	}
	return d;
}

/**
 * Area + line chart for a small time series, with a hover/keyboard readout.
 *
 * @param {Object}   props             Props.
 * @param {Array}    props.data        [{ label, count }].
 * @param {string}   props.label       Accessible name.
 * @param {Function} props.formatValue Turns a value into the readout text.
 * @return {JSX.Element} Chart.
 */
export function LineChart( { data, label, formatValue = fmt } ) {
	const [ ref, width ] = useWidth();
	const [ active, setActive ] = useState( null );
	const h = 240;
	const ticks = niceTicks( Math.max( 0, ...data.map( ( d ) => d.count ) ) );
	const top = ticks[ ticks.length - 1 ];
	const pad = { t: 26, r: 24, b: 30, l: Math.max( 28, compact( top ).length * 7 + 14 ) };
	const plotW = Math.max( 10, width - pad.l - pad.r );
	const plotH = h - pad.t - pad.b;
	const n = data.length;
	const stepX = n > 1 ? plotW / ( n - 1 ) : 0;
	const x = ( i ) => pad.l + ( n > 1 ? i * stepX : plotW / 2 );
	const y = ( v ) => pad.t + plotH - ( v / top ) * plotH;
	const pts = data.map( ( d, i ) => [ x( i ), y( d.count ) ] );
	const line = monotonePath( pts );
	const area = n ? `${ line }L${ x( n - 1 ) },${ pad.t + plotH }L${ x( 0 ) },${ pad.t + plotH }Z` : '';
	const every = Math.max( 1, Math.ceil( ( n * 64 ) / Math.max( 1, plotW ) ) );
	const showX = ( i ) => ( n - 1 - i ) % every === 0;
	const last = n - 1;
	const gradId = 'rtcrm-area-' + useRef( Math.random().toString( 36 ).slice( 2 ) ).current;

	const pick = ( e ) => {
		const box = e.currentTarget.getBoundingClientRect();
		const px = e.clientX - box.left;
		setActive( n > 1 ? Math.min( last, Math.max( 0, Math.round( ( px - pad.l ) / stepX ) ) ) : 0 );
	};
	const onKey = ( e ) => {
		const cur = active === null ? last : active;
		const next = { ArrowLeft: cur - 1, ArrowRight: cur + 1, Home: 0, End: last }[ e.key ];
		if ( next !== undefined ) {
			e.preventDefault();
			setActive( Math.min( last, Math.max( 0, next ) ) );
		}
	};
	const shown = active !== null && data[ active ] ? active : null;

	return (
		<div className="rtcrm-line" ref={ ref }>
			{ width > 0 && n > 0 && (
				<svg
					width={ width }
					height={ h }
					role="img"
					aria-label={ label }
					tabIndex="0"
					onPointerMove={ pick }
					onPointerLeave={ () => setActive( null ) }
					onFocus={ () => setActive( last ) }
					onBlur={ () => setActive( null ) }
					onKeyDown={ onKey }
				>
					<defs>
						<linearGradient id={ gradId } x1="0" y1="0" x2="0" y2="1">
							<stop offset="0%" stopColor={ ACCENT } stopOpacity="0.18" />
							<stop offset="100%" stopColor={ ACCENT } stopOpacity="0" />
						</linearGradient>
					</defs>
					{ ticks.map( ( t ) => (
						<g key={ t }>
							<line x1={ pad.l } x2={ width - pad.r } y1={ y( t ) } y2={ y( t ) } stroke={ GRID } strokeWidth="1" shapeRendering="crispEdges" />
							<text x={ pad.l - 10 } y={ y( t ) + 4 } textAnchor="end" fontSize="11" fill={ MUTED }>{ compact( t ) }</text>
						</g>
					) ) }
					{ data.map( ( d, i ) => showX( i ) && (
						<text key={ i } x={ x( i ) } y={ h - 8 } textAnchor={ n > 1 && i === 0 ? 'start' : 'middle' } fontSize="11" fill={ MUTED }>{ d.label }</text>
					) ) }
					<path d={ area } fill={ `url(#${ gradId })` } />
					<path d={ line } fill="none" stroke={ ACCENT } strokeWidth="2" strokeLinejoin="round" strokeLinecap="round" />
					{ shown !== null && (
						<line x1={ x( shown ) } x2={ x( shown ) } y1={ pad.t - 6 } y2={ pad.t + plotH } stroke="#c7cad6" strokeWidth="1" shapeRendering="crispEdges" />
					) }
					<circle cx={ x( shown === null ? last : shown ) } cy={ pts[ shown === null ? last : shown ][ 1 ] } r="4.5" fill={ ACCENT } stroke="#fff" strokeWidth="2" />
					{ shown === null && (
						<text x={ x( last ) } y={ pts[ last ][ 1 ] - 12 } textAnchor="end" fontSize="12" fontWeight="700" fill={ INK }>{ fmt( data[ last ].count ) }</text>
					) }
				</svg>
			) }
			{ shown !== null && (
				<div className="rtcrm-tip" style={ { left: Math.min( width - 70, Math.max( 70, x( shown ) ) ), top: pts[ shown ][ 1 ] - 14 } } aria-hidden="true">
					<strong>{ formatValue( data[ shown ].count ) }</strong>
					<span>{ data[ shown ].label }</span>
				</div>
			) }
			<span className="rtcrm-sr-only" aria-live="polite">
				{ shown !== null ? `${ data[ shown ].label }: ${ formatValue( data[ shown ].count ) }` : '' }
			</span>
		</div>
	);
}

/**
 * Donut chart with legend. More than seven slices fold into "Other".
 *
 * @param {Object} props             Props.
 * @param {Array}  props.data        [{ label, value }].
 * @param {string} props.label       Accessible name.
 * @param {string} props.centerLabel Word under the total (e.g. "contacts").
 * @return {JSX.Element} Chart.
 */
export function DonutChart( { data, label, centerLabel } ) {
	const [ active, setActive ] = useState( null );
	const sorted = [ ...data ].sort( ( a, b ) => b.value - a.value );
	const slices = sorted.slice( 0, 7 ).map( ( d, i ) => ( { ...d, color: PALETTE[ i ] } ) );
	if ( sorted.length > 7 ) {
		slices.push( { label: __( 'Other', 'rayetun-crm' ), value: sorted.slice( 7 ).reduce( ( s, d ) => s + d.value, 0 ), color: OTHER } );
	}
	const total = slices.reduce( ( sum, d ) => sum + d.value, 0 );
	const size = 168;
	const stroke = 16;
	const r = ( size - stroke ) / 2;
	const c = 2 * Math.PI * r;
	const gap = slices.filter( ( d ) => d.value > 0 ).length > 1 ? 2 : 0;
	const share = ( v ) => ( total ? Math.round( ( v / total ) * 100 ) : 0 );
	let offset = 0;
	const cur = active !== null ? slices[ active ] : null;

	return (
		<div className="rtcrm-donut">
			<div className="rtcrm-donut__ring">
				<svg width={ size } height={ size } viewBox={ `0 0 ${ size } ${ size }` } role="img" aria-label={ label }>
					<g transform={ `translate(${ size / 2 },${ size / 2 }) rotate(-90)` }>
						<circle r={ r } fill="none" stroke={ GRID } strokeWidth={ stroke } />
						{ total > 0 && slices.map( ( d, i ) => {
							const len = ( d.value / total ) * c;
							const seg = d.value > 0 && (
								<circle
									key={ i }
									r={ r }
									fill="none"
									stroke={ d.color }
									strokeWidth={ active === i ? stroke + 4 : stroke }
									strokeDasharray={ `${ Math.max( 0.5, len - gap ) } ${ c }` }
									strokeDashoffset={ -offset }
									opacity={ active === null || active === i ? 1 : 0.3 }
									onPointerEnter={ () => setActive( i ) }
									onPointerLeave={ () => setActive( null ) }
								/>
							);
							offset += len;
							return seg;
						} ) }
					</g>
				</svg>
				<div className="rtcrm-donut__center" aria-hidden="true">
					<strong>{ fmt( cur ? cur.value : total ) }</strong>
					<span>{ cur ? sprintf( '%d%%', share( cur.value ) ) : centerLabel }</span>
				</div>
			</div>
			<ul className="rtcrm-legend">
				{ slices.map( ( d, i ) => (
					<li
						key={ i }
						className={ active === i ? 'is-active' : '' }
						tabIndex="0"
						onPointerEnter={ () => setActive( i ) }
						onPointerLeave={ () => setActive( null ) }
						onFocus={ () => setActive( i ) }
						onBlur={ () => setActive( null ) }
					>
						<span className="rtcrm-legend__dot" style={ { background: d.color } } />
						<span className="rtcrm-legend__label" title={ d.label }>{ d.label }</span>
						<span className="rtcrm-legend__value">{ fmt( d.value ) }</span>
						<span className="rtcrm-legend__share">{ sprintf( '%d%%', share( d.value ) ) }</span>
					</li>
				) ) }
			</ul>
		</div>
	);
}

/**
 * Horizontal bars, one per row: name (with an optional colour dot), a thin
 * bar in one hue and the value at its end. Plain HTML, so it reads well on
 * any width and with a screen reader.
 *
 * @param {Object} props      Props.
 * @param {Array}  props.rows [{ name, color, value, display, note, title }].
 * @param {string} props.size 'sm' (cards) or 'md' (funnel).
 * @return {JSX.Element} Bars.
 */
export function BarList( { rows, size = 'sm' } ) {
	const max = Math.max( 0, ...rows.map( ( r ) => r.value ) );
	const notes = rows.some( ( r ) => r.note !== undefined );
	return (
		<ul className={ `rtcrm-barlist rtcrm-barlist--${ size }` + ( notes ? ' rtcrm-barlist--notes' : '' ) }>
			{ rows.map( ( r, i ) => {
				const pct = max > 0 && r.value > 0 ? Math.max( 1.5, ( r.value / max ) * 100 ) : 0;
				return (
					<li key={ i } className="rtcrm-barlist__row" title={ r.title }>
						<span className="rtcrm-barlist__name">
							{ r.color && <span className="rtcrm-barlist__dot" style={ { background: r.color } } /> }
							<span className="rtcrm-barlist__text">{ r.name }</span>
						</span>
						<span className="rtcrm-barlist__track">
							{ pct > 0 && <span className="rtcrm-barlist__fill" style={ { width: `${ pct }%` } } /> }
						</span>
						<span className="rtcrm-barlist__value">{ r.display !== undefined ? r.display : fmt( r.value ) }</span>
						{ r.note !== undefined && <span className="rtcrm-barlist__note">{ r.note }</span> }
					</li>
				);
			} ) }
		</ul>
	);
}

/**
 * Hover text for a funnel stage.
 *
 * @param {Object} s Step.
 * @return {string} Text.
 */
function stepTitle( s ) {
	if ( s.rate === null ) {
		/* translators: 1: stage name, 2: deal count. */
		return sprintf( _n( '%1$s: %2$d deal', '%1$s: %2$d deals', s.count, 'rayetun-crm' ), s.name, s.count );
	}
	/* translators: 1: stage name, 2: deal count, 3: percentage of the previous stage. */
	return sprintf( _n( '%1$s: %2$d deal, %3$d%% of the previous stage', '%1$s: %2$d deals, %3$d%% of the previous stage', s.count, 'rayetun-crm' ), s.name, s.count, s.rate );
}

/**
 * Funnel: one bar per stage with its count and the conversion from the
 * previous stage.
 *
 * @param {Object} props       Props.
 * @param {Array}  props.steps [{ name, color, count, rate }] (rate null for the first).
 * @return {JSX.Element} Chart.
 */
export function FunnelChart( { steps } ) {
	return (
		<div className="rtcrm-funnelchart" role="group" aria-label={ __( 'Funnel: deals that reached each stage', 'rayetun-crm' ) }>
			<BarList
				size="md"
				rows={ steps.map( ( s ) => ( {
					name: s.name,
					color: s.color,
					value: s.count,
					note: s.rate !== null ? sprintf( '%d%%', s.rate ) : '',
					title: stepTitle( s ),
				} ) ) }
			/>
		</div>
	);
}
