/**
 * Map data helpers without Leaflet, so they can be tested on their own.
 */

/**
 * The /geo URL with the popup fields, as text in display formats.
 *
 * @param {Object} config Block config from data-qonnect-map.
 * @param {string} base   Page URL to resolve against.
 * @return {string} URL.
 */
export function geoUrl( config, base ) {
	const url = new URL( config.rest, base );
	if ( config.fields && config.fields.length ) {
		url.searchParams.set( 'fields', config.fields.join( ',' ) );
	}
	url.searchParams.set( 'display', '1' );
	return url.toString();
}

/**
 * Popup content for a point: a list of label and value, built with
 * textContent only. Null when there are no popup fields.
 *
 * @param {Document} doc    Document.
 * @param {Object[]} labels Popup fields: path, label.
 * @param {Object}   values Values by path from /geo.
 * @return {HTMLElement|null} Popup content.
 */
export function popupContent( doc, labels, values ) {
	if ( ! labels || ! labels.length ) {
		return null;
	}
	const list = doc.createElement( 'dl' );
	list.className = 'qonnect-map__popup';
	labels.forEach( ( { path, label } ) => {
		const dt = doc.createElement( 'dt' );
		dt.textContent = label;
		const dd = doc.createElement( 'dd' );
		const value = values ? values[ path ] : '';
		dd.textContent =
			null === value || undefined === value || '' === value
				? '–'
				: String( value );
		list.appendChild( dt );
		list.appendChild( dd );
	} );
	return list;
}

/**
 * The south-west and north-east corners around the points, or null.
 *
 * @param {Object[]} points Points: lat, lng.
 * @return {Array<Array<number>>|null} Bounds.
 */
export function bounds( points ) {
	if ( ! points || ! points.length ) {
		return null;
	}
	let south = 90;
	let west = 180;
	let north = -90;
	let east = -180;
	points.forEach( ( { lat, lng } ) => {
		south = Math.min( south, lat );
		north = Math.max( north, lat );
		west = Math.min( west, lng );
		east = Math.max( east, lng );
	} );
	return [
		[ south, west ],
		[ north, east ],
	];
}

/**
 * "The map shows the first %1$s of %2$s locations." with the numbers.
 *
 * @param {string} template Translated template.
 * @param {number} shown    Points shown.
 * @param {number} total    All points.
 * @return {string} Text.
 */
export function truncatedText( template, shown, total ) {
	const format = ( n ) => new Intl.NumberFormat().format( n );
	return template
		.replace( '%1$s', format( shown ) )
		.replace( '%2$s', format( total ) );
}
