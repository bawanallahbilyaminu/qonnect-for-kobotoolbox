/**
 * Submissions Map front end (FR-42): draws each server-rendered map with the
 * bundled Leaflet (assets/src/vendor/leaflet, BSD-2-Clause), tiles
 * from the configured provider, and one circle per point from
 * `/qonnect/v1/geo/{form}?display=1`. Popups show only the shared fields the
 * block chose, set as text. No Kobo request is made from the page. The map
 * credits the tile provider only, without Leaflet's own link.
 */
import {
	map as leafletMap,
	tileLayer,
	circleMarker,
	featureGroup,
} from '../../vendor/leaflet/leaflet-src.esm.js';
import '../../vendor/leaflet/leaflet.css';
import { bounds, geoUrl, popupContent, truncatedText } from './points';

/**
 * A message under the map.
 *
 * @param {HTMLElement} canvas Map element.
 * @param {string}      text   Message.
 */
function note( canvas, text ) {
	const p = canvas.ownerDocument.createElement( 'p' );
	p.className = 'qonnect-map__note';
	p.setAttribute( 'role', 'status' );
	p.textContent = text;
	canvas.insertAdjacentElement( 'afterend', p );
}

/**
 * Draws one map.
 *
 * @param {HTMLElement} canvas Element with data-qonnect-map.
 */
async function drawMap( canvas ) {
	let config;
	try {
		config = JSON.parse( canvas.getAttribute( 'data-qonnect-map' ) || '' );
	} catch {
		return;
	}
	const strings = config.strings || {};
	let body;
	try {
		const response = await window.fetch(
			geoUrl( config, window.location.href ),
			{ credentials: 'omit', headers: { Accept: 'application/json' } }
		);
		if ( ! response.ok ) {
			let message = strings.error;
			if ( 409 === response.status ) {
				message = strings.pending;
			} else if ( 429 === response.status ) {
				message = strings.tooMany;
			}
			note( canvas, message || '' );
			return;
		}
		body = await response.json();
	} catch {
		note( canvas, strings.error || '' );
		return;
	}

	const points = body.points || [];
	const map = leafletMap( canvas, { scrollWheelZoom: false } );
	// Credit only the tile provider: no "Leaflet" link on visitors' pages
	// (WordPress.org guideline 10).
	map.attributionControl.setPrefix( false );
	tileLayer( config.tiles, {
		attribution: config.attribution,
		maxZoom: 19,
	} ).addTo( map );
	const layer = featureGroup().addTo( map );
	points.forEach( ( point ) => {
		const marker = circleMarker( [ point.lat, point.lng ], {
			radius: 7,
			weight: 2,
			fillOpacity: 0.7,
		} );
		const content = popupContent(
			canvas.ownerDocument,
			config.labels,
			point.values
		);
		if ( content ) {
			marker.bindPopup( content );
		}
		marker.addTo( layer );
	} );
	const box = bounds( points );
	if ( box ) {
		map.fitBounds( box, { padding: [ 24, 24 ], maxZoom: 15 } );
	} else {
		map.setView( [ 0, 0 ], 1 );
	}
	canvas.setAttribute( 'data-points', String( points.length ) );
	if ( body.truncated && strings.truncated ) {
		note(
			canvas,
			truncatedText( strings.truncated, points.length, body.total )
		);
	}
}

const start = () =>
	document.querySelectorAll( '[data-qonnect-map]' ).forEach( drawMap );

if ( 'loading' === document.readyState ) {
	document.addEventListener( 'DOMContentLoaded', start );
} else {
	start();
}
