/**
 * Submissions Map block editor (FR-16, FR-42, FR-13) and its map helpers.
 */
import { createElement } from '@wordpress/element';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import Edit, { clampHeight, locationField } from './edit';
import { bounds, geoUrl, popupContent, truncatedText } from './points';
import { PUBLISHED_GEO, renderEdit } from '../shared/test-utils';

jest.mock( '@wordpress/api-fetch' );
jest.mock( '@wordpress/block-editor', () => ( {
	useBlockProps: ( props = {} ) => props,
	InspectorControls: ( { children } ) => children,
} ) );
jest.mock( '@wordpress/server-side-render', () => ( props ) => (
	<div data-testid="preview" data-block={ props.block }>
		{ JSON.stringify( props.attributes ) }
	</div>
) );

const DEFAULTS = { formId: 0, popupFields: [], height: 450, tableUrl: '' };

const field = ( name, type, label, extra = {} ) => ( {
	name,
	path: name,
	type,
	policy: 'allowed',
	labels: { default: label },
	...extra,
} );

const SCHEMA = {
	form_id: 14,
	name: 'Water points',
	languages: [ 'default' ],
	fields: [
		field( 'site_name', 'text', 'Site name' ),
		field( 'location', 'geopoint', 'Location' ),
		field( 'status', 'select_one', 'Status' ),
		{ name: 'caretaker_phone', policy: 'blocked' },
	],
};

afterEach( () => jest.resetAllMocks() );

function withApi( schema = SCHEMA ) {
	apiFetch.mockImplementation( ( { path } ) =>
		Promise.resolve(
			'/qonnect/v1/forms' === path ? [ PUBLISHED_GEO ] : schema
		)
	);
}

describe( 'Submissions Map block editor', () => {
	it( 'names the shared location field and picks shared popup fields', async () => {
		const user = userEvent.setup();
		withApi();
		const { attributes } = renderEdit( Edit, { ...DEFAULTS, formId: 14 } );

		expect(
			await screen.findByText( 'Location field: Location' )
		).toBeInTheDocument();
		await user.click( screen.getByLabelText( 'Status' ) );
		await user.click( screen.getByLabelText( 'Site name' ) );
		expect( attributes().popupFields ).toEqual( [ 'status', 'site_name' ] );
		expect(
			screen.queryByText( 'caretaker_phone' )
		).not.toBeInTheDocument();
		expect( screen.getByTestId( 'preview' ) ).toHaveAttribute(
			'data-block',
			'qonnect/map'
		);
	} );

	it( 'warns when the form shares no location field', async () => {
		withApi( {
			...SCHEMA,
			fields: SCHEMA.fields.filter( ( f ) => 'location' !== f.name ),
		} );
		renderEdit( Edit, { ...DEFAULTS, formId: 14 } );

		expect(
			await screen.findByText( /shares no location field/, {
				selector: '.components-notice__content',
			} )
		).toBeInTheDocument();
	} );

	it( 'sets the height when the field loses focus, and a table link', async () => {
		const user = userEvent.setup();
		withApi();
		const { attributes } = renderEdit( Edit, { ...DEFAULTS, formId: 14 } );

		const height = await screen.findByLabelText( 'Height in pixels' );
		await user.clear( height );
		await user.type( height, '90' );
		await user.tab();
		expect( attributes().height ).toBe( 200 );
		await user.type(
			screen.getByLabelText( 'Link to a table (optional)' ),
			'#water'
		);
		expect( attributes().tableUrl ).toBe( '#water' );
	} );
} );

describe( 'map helpers', () => {
	it( 'asks /geo for the popup fields as display text', () => {
		const url = new URL(
			geoUrl(
				{
					rest: 'https://site.test/wp-json/qonnect/v1/geo/14',
					fields: [ 'status' ],
				},
				'https://site.test/'
			)
		);
		expect( url.searchParams.get( 'fields' ) ).toBe( 'status' );
		expect( url.searchParams.get( 'display' ) ).toBe( '1' );
		expect(
			new URL(
				geoUrl(
					{ rest: 'https://site.test/geo', fields: [] },
					'https://site.test/'
				)
			).searchParams.has( 'fields' )
		).toBe( false );
	} );

	it( 'builds popups as text only', () => {
		const node = popupContent(
			document,
			[
				{ path: 'site_name', label: 'Site name' },
				{ path: 'status', label: 'Status' },
			],
			{ site_name: '<b>Site 1</b>', status: '' }
		);
		expect( node.querySelectorAll( 'dt' )[ 0 ].textContent ).toBe(
			'Site name'
		);
		expect( node.querySelectorAll( 'dd' )[ 0 ].textContent ).toBe(
			'<b>Site 1</b>'
		);
		expect( node.querySelector( 'b' ) ).toBeNull();
		expect( node.querySelectorAll( 'dd' )[ 1 ].textContent ).toBe( '–' );
		expect( popupContent( document, [], {} ) ).toBeNull();
	} );

	it( 'fits the points and states the cap', () => {
		expect(
			bounds( [
				{ lat: 10.1, lng: 20.1 },
				{ lat: 10.2, lng: 20.4 },
			] )
		).toEqual( [
			[ 10.1, 20.1 ],
			[ 10.2, 20.4 ],
		] );
		expect( bounds( [] ) ).toBeNull();
		expect( truncatedText( 'First %1$s of %2$s', 2000, 2500 ) ).toBe(
			'First 2,000 of 2,500'
		);
		expect( clampHeight( '5000' ) ).toBe( 1200 );
		expect( locationField( SCHEMA ).name ).toBe( 'location' );
	} );
} );
