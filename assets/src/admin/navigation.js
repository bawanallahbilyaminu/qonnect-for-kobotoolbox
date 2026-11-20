/**
 * Screen state kept in the admin page URL (admin.php?page=qonnect-forms&
 * connection=3&form=12), so a reload or a shared link opens the same screen
 * and the browser's Back button works. Only ids go in the URL, never data.
 */
import { useCallback, useEffect, useState } from '@wordpress/element';

/**
 * Positive integer query argument, or null.
 *
 * @param {string} name Argument name.
 * @return {number|null} Value.
 */
export function readId( name ) {
	const value = Number(
		new URLSearchParams( window.location.search ).get( name )
	);
	return Number.isInteger( value ) && value > 0 ? value : null;
}

/**
 * The URL with some query arguments set or removed (null removes).
 *
 * @param {Object<string, (number|null)>} changes Arguments to change.
 * @return {string} New URL.
 */
export function urlWith( changes ) {
	const url = new URL( window.location.href );
	Object.entries( changes ).forEach( ( [ name, value ] ) => {
		if ( null === value || undefined === value ) {
			url.searchParams.delete( name );
		} else {
			url.searchParams.set( name, String( value ) );
		}
	} );
	return url.toString();
}

/**
 * Ids from the URL, updated on Back/Forward, with a setter that adds a
 * history entry.
 *
 * @param {string[]} names Argument names.
 * @return {[Object<string, (number|null)>, (changes: Object<string, (number|null)>) => void]} State and setter.
 */
export function useUrlIds( names ) {
	const key = names.join( ',' );
	const read = useCallback(
		() =>
			Object.fromEntries(
				key.split( ',' ).map( ( name ) => [ name, readId( name ) ] )
			),
		[ key ]
	);
	const [ ids, setIds ] = useState( read );

	useEffect( () => {
		const onPop = () => setIds( read() );
		window.addEventListener( 'popstate', onPop );
		return () => window.removeEventListener( 'popstate', onPop );
	}, [ read ] );

	const go = useCallback(
		( changes ) => {
			window.history.pushState( null, '', urlWith( changes ) );
			setIds( read() );
		},
		[ read ]
	);

	return [ ids, go ];
}
