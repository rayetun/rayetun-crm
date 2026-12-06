/**
 * Remembers which pipeline a user last looked at, and keeps it in the URL.
 *
 * The choice is stored per user in the browser's localStorage, and the
 * Pipeline screen writes `&pipeline=ID` into the address bar so a reload or a
 * shared link opens the same pipeline.
 */

const KEY_PREFIX = 'rayetunCrmPipeline:';

function storageKey() {
	const userId = ( window.rayetunCRM && window.rayetunCRM.userId ) || 0;
	return KEY_PREFIX + userId;
}

/**
 * The pipeline ID in the page URL (`&pipeline=ID`), or 0.
 *
 * @return {number} Pipeline ID.
 */
export function urlPipeline() {
	const value = parseInt( new URLSearchParams( window.location.search ).get( 'pipeline' ), 10 );
	return value > 0 ? value : 0;
}

/**
 * Puts the pipeline ID in the URL (or removes it with 0), without a reload
 * and without adding a history entry.
 *
 * @param {number} id Pipeline ID, or 0 to remove it.
 */
export function setUrlPipeline( id ) {
	const url = new URL( window.location.href );
	if ( id ) {
		url.searchParams.set( 'pipeline', String( id ) );
	} else {
		url.searchParams.delete( 'pipeline' );
	}
	if ( url.href !== window.location.href ) {
		window.history.replaceState( window.history.state, '', url.href );
	}
}

/**
 * The pipeline this user last opened, or 0.
 *
 * @return {number} Pipeline ID.
 */
export function rememberedPipeline() {
	try {
		const value = parseInt( window.localStorage.getItem( storageKey() ), 10 );
		return value > 0 ? value : 0;
	} catch ( e ) {
		return 0;
	}
}

/**
 * Remembers the pipeline this user opened.
 *
 * @param {number} id Pipeline ID.
 */
export function rememberPipeline( id ) {
	try {
		window.localStorage.setItem( storageKey(), String( id ) );
	} catch ( e ) {
		// Storage can be full or blocked; remembering is only a convenience.
	}
}

/**
 * Picks the pipeline to show: the one in the URL, else the remembered one,
 * else the default, else the first. Only IDs that exist in `list` count.
 *
 * @param {Array}  list      Pipelines from GET /pipelines.
 * @param {number} preferred Optional ID to try first.
 * @return {number} Pipeline ID, or 0 for an empty list.
 */
export function pickPipeline( list, preferred = 0 ) {
	if ( ! list || ! list.length ) {
		return 0;
	}
	const exists = ( id ) => id && list.some( ( p ) => p.id === id );
	for ( const id of [ preferred, urlPipeline(), rememberedPipeline() ] ) {
		if ( exists( id ) ) {
			return id;
		}
	}
	const def = list.find( ( p ) => p.is_default );
	return def ? def.id : list[ 0 ].id;
}
