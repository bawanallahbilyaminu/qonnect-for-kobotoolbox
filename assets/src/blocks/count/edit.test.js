/**
 * Submission Count block editor (FR-16, FR-40).
 */
import { createElement } from '@wordpress/element';
import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import Edit, { withFilter } from './edit';
import { PUBLISHED_GEO, UNPUBLISHED, renderEdit } from '../shared/test-utils';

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

const DEFAULTS = {
	formId: 0,
	filters: {},
	label: '',
	prefix: '',
	suffix: '',
};

const SCHEMA = {
	form_id: 14,
	name: 'Water points',
	languages: [ 'default' ],
	fields: [
		{
			name: 'status',
			path: 'status',
			type: 'select_one',
			repeat_path: null,
			policy: 'allowed',
			labels: { default: 'Status' },
			choices: [
				{ name: 'working', labels: { default: 'Working' } },
				{ name: 'dry', labels: { default: 'Dry' } },
			],
		},
		{
			name: 'site_name',
			path: 'site_name',
			type: 'text',
			repeat_path: null,
			policy: 'allowed',
			labels: { default: 'Site name' },
			choices: [],
		},
		{ name: 'caretaker_phone', policy: 'blocked' },
		{
			name: 'depth',
			path: 'visits/depth',
			type: 'integer',
			repeat_path: 'visits',
			policy: 'allowed',
			labels: { default: 'Depth' },
			choices: [],
		},
	],
};

afterEach( () => jest.resetAllMocks() );

function withApi() {
	apiFetch.mockImplementation( ( { path } ) =>
		Promise.resolve(
			'/qonnect/v1/forms' === path
				? [ PUBLISHED_GEO, UNPUBLISHED ]
				: SCHEMA
		)
	);
}

describe( 'Submission Count block editor', () => {
	it( 'asks for a published form first', async () => {
		withApi();
		renderEdit( Edit, DEFAULTS );

		const picker = ( await screen.findAllByLabelText( 'Form' ) )[ 0 ];
		expect(
			Array.from( picker.options ).map( ( o ) => o.textContent )
		).toEqual( [ 'Choose a form', 'Water points' ] );
		expect( screen.queryByTestId( 'preview' ) ).not.toBeInTheDocument();
	} );

	it( 'previews the server rendering with the chosen form and text', async () => {
		const user = userEvent.setup();
		withApi();
		const { attributes } = renderEdit( Edit, DEFAULTS );

		await user.selectOptions(
			( await screen.findAllByLabelText( 'Form' ) )[ 0 ],
			'14'
		);
		await user.type( screen.getByLabelText( 'After the number' ), 'sites' );

		const preview = await screen.findByTestId( 'preview' );
		expect( preview ).toHaveAttribute( 'data-block', 'qonnect/count' );
		expect( attributes() ).toMatchObject( {
			formId: 14,
			suffix: 'sites',
			filters: {},
		} );
		expect( JSON.parse( preview.textContent ) ).toMatchObject( {
			formId: 14,
			suffix: 'sites',
		} );
	} );

	it( 'filters on shared choice, number and date fields only', async () => {
		const user = userEvent.setup();
		withApi();
		const { attributes } = renderEdit( Edit, { ...DEFAULTS, formId: 14 } );

		await user.click(
			await screen.findByRole( 'button', { name: 'Filters' } )
		);
		const status = await screen.findByLabelText( 'Status' );
		expect(
			within( status )
				.getAllByRole( 'option' )
				.map( ( o ) => o.textContent )
		).toEqual( [ 'Any', 'Working', 'Dry' ] );
		expect(
			screen.queryByLabelText( 'Site name' )
		).not.toBeInTheDocument();
		expect( screen.queryByLabelText( 'Depth' ) ).not.toBeInTheDocument();
		expect(
			screen.queryByLabelText( 'caretaker_phone' )
		).not.toBeInTheDocument();

		await user.selectOptions( status, 'dry' );
		expect( attributes().filters ).toEqual( { status: 'dry' } );
		await user.selectOptions( status, '' );
		expect( attributes().filters ).toEqual( {} );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/qonnect/v1/forms/14/schema',
		} );
	} );

	it( 'warns when the chosen form is no longer published', async () => {
		withApi();
		renderEdit( Edit, { ...DEFAULTS, formId: 13 } );

		expect(
			await screen.findByText( /no longer published/, {
				selector: '.components-notice__content',
			} )
		).toBeInTheDocument();
	} );

	it( 'adds and removes filters', () => {
		expect( withFilter( {}, 'status', 'dry' ) ).toEqual( {
			status: 'dry',
		} );
		expect( withFilter( { status: 'dry' }, 'status', '' ) ).toEqual( {} );
		expect( withFilter( undefined, 'a', 'b' ) ).toEqual( { a: 'b' } );
	} );
} );
