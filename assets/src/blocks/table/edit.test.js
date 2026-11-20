/**
 * Data Table block editor (FR-16, FR-41, FR-13).
 */
import { createElement } from '@wordpress/element';
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import Edit, { clampPerPage } from './edit';
import { withPath } from '../shared/FieldChecklist';
import { PUBLISHED_GROUPED, renderEdit } from '../shared/test-utils';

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
	fields: [],
	perPage: 10,
	searchable: false,
	sortable: true,
	caption: '',
};

const SCHEMA = {
	form_id: 12,
	name: 'Household survey',
	languages: [ 'English (en)' ],
	fields: [
		{
			name: 'size',
			path: 'household/size',
			type: 'integer',
			policy: 'allowed',
			labels: { 'English (en)': 'Household size' },
		},
		{ name: 'head_name', policy: 'blocked' },
		{
			name: 'member_age',
			path: 'household/members/member_age',
			type: 'integer',
			repeat_path: 'household/members',
			policy: 'allowed',
			labels: { 'English (en)': 'Age' },
		},
	],
};

afterEach( () => jest.resetAllMocks() );

function withApi() {
	apiFetch.mockImplementation( ( { path } ) =>
		Promise.resolve(
			'/qonnect/v1/forms' === path ? [ PUBLISHED_GROUPED ] : SCHEMA
		)
	);
}

describe( 'Data Table block editor', () => {
	it( 'offers only shared fields as columns, in the order ticked', async () => {
		const user = userEvent.setup();
		withApi();
		const { attributes } = renderEdit( Edit, { ...DEFAULTS, formId: 12 } );

		await user.click( await screen.findByLabelText( 'Age' ) );
		await user.click( screen.getByLabelText( 'Submitted' ) );
		await user.click( screen.getByLabelText( 'Household size' ) );

		expect( attributes().fields ).toEqual( [
			'household/members/member_age',
			'_submission_time',
			'household/size',
		] );
		expect(
			screen.queryByLabelText( 'head_name' )
		).not.toBeInTheDocument();
		expect( screen.queryByText( 'head_name' ) ).not.toBeInTheDocument();

		await user.click( screen.getByLabelText( 'Age' ) );
		expect( attributes().fields ).toEqual( [
			'_submission_time',
			'household/size',
		] );
		expect( screen.getByTestId( 'preview' ) ).toHaveAttribute(
			'data-block',
			'qonnect/table'
		);
	} );

	it( 'sets rows per page, search, sorting and the caption', async () => {
		const user = userEvent.setup();
		withApi();
		const { attributes } = renderEdit( Edit, { ...DEFAULTS, formId: 12 } );

		const perPage = await screen.findByLabelText( 'Rows per page' );
		await user.clear( perPage );
		await user.type( perPage, '25' );
		await user.click( screen.getByLabelText( 'Let visitors search' ) );
		expect( attributes().perPage ).toBe( 25 );
		await user.clear( perPage );
		await user.type( perPage, '900' );
		await user.tab();
		expect( attributes().perPage ).toBe( 100 );
		await user.clear( perPage );
		await user.type( perPage, '25' );
		await user.click(
			screen.getByLabelText( 'Let visitors sort by column' )
		);
		await user.type( screen.getByLabelText( 'Caption' ), 'Households' );

		expect( attributes() ).toMatchObject( {
			perPage: 25,
			searchable: true,
			sortable: false,
			caption: 'Households',
		} );
	} );

	it( 'warns when a chosen column is no longer shared', async () => {
		withApi();
		renderEdit( Edit, {
			...DEFAULTS,
			formId: 12,
			fields: [ 'household/head_name' ],
		} );

		expect(
			await screen.findByText( /no longer shared/, {
				selector: '.components-notice__content',
			} )
		).toBeInTheDocument();
	} );

	it( 'clamps rows per page and keeps tick order', () => {
		expect( clampPerPage( '0' ) ).toBe( 1 );
		expect( clampPerPage( '500' ) ).toBe( 100 );
		expect( clampPerPage( 'x' ) ).toBe( 10 );
		expect( withPath( [ 'a', 'b' ], 'a', true ) ).toEqual( [ 'b', 'a' ] );
		expect( withPath( [ 'a', 'b' ], 'a', false ) ).toEqual( [ 'b' ] );
	} );
} );
