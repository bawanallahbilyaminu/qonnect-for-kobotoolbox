/**
 * Submissions Map front end (FR-42): the bundled Leaflet draws the map and
 * credits only the tile provider, never Leaflet itself with a link to its
 * site (WordPress.org guideline 10).
 */
import { waitFor } from '@testing-library/react';

const OSM =
	'&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors';

function mapCanvas( attribution ) {
	const config = {
		rest: '/wp-json/qonnect/v1/geo/7',
		fields: [],
		labels: [],
		tiles: 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
		attribution,
		strings: {},
	};
	const canvas = document.createElement( 'div' );
	canvas.className = 'qonnect-map__canvas';
	canvas.setAttribute( 'data-qonnect-map', JSON.stringify( config ) );
	document.body.appendChild( canvas );
	return canvas;
}

async function draw( attribution ) {
	const canvas = mapCanvas( attribution );
	window.fetch = jest.fn().mockResolvedValue( {
		ok: true,
		status: 200,
		json: async () => ( {
			points: [ { lat: 13.06, lng: 5.24, values: {} } ],
			truncated: false,
			total: 1,
		} ),
	} );
	jest.isolateModules( () => {
		require( './view' );
	} );
	await waitFor( () =>
		expect( canvas ).toHaveAttribute( 'data-points', '1' )
	);
	return canvas.querySelector( '.leaflet-control-attribution' );
}

afterEach( () => {
	document.body.innerHTML = '';
	delete window.fetch;
} );

describe( 'Submissions Map front end', () => {
	it( 'credits OpenStreetMap and has no Leaflet link', async () => {
		const credit = await draw( OSM );

		expect( credit ).toHaveTextContent( 'OpenStreetMap contributors' );
		expect(
			credit.querySelector( 'a[href*="openstreetmap.org"]' )
		).not.toBeNull();
		expect( credit.querySelector( 'a[href*="leafletjs.com"]' ) ).toBeNull();
		expect( credit ).not.toHaveTextContent( 'Leaflet' );
	} );

	it( 'shows a custom provider’s attribution the same way', async () => {
		const credit = await draw( '&copy; Example Tiles' );

		expect( credit ).toHaveTextContent( '© Example Tiles' );
		expect( credit.querySelector( 'a[href*="leafletjs.com"]' ) ).toBeNull();
	} );
} );
