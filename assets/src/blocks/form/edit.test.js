/**
 * Kobo Form block editor (FR-16, FR-20, FR-21, FR-22, FR-25).
 */
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import Edit, { clampHeight } from './edit';
import {
	PUBLISHED_GEO,
	PUBLISHED_GROUPED,
	UNPUBLISHED,
	renderEdit,
} from '../shared/test-utils';

jest.mock( '@wordpress/api-fetch' );
jest.mock( '@wordpress/block-editor', () => ( {
	useBlockProps: ( props = {} ) => props,
	InspectorControls: ( { children } ) => children,
} ) );

const DEFAULTS = {
	formId: 0,
	height: 800,
	width: '100%',
	loadingText: '',
	unavailableMessage: '',
};

const NOTICE = '.components-notice__content, .components-notice__content p';

afterEach( () => jest.resetAllMocks() );

function withForms( forms ) {
	apiFetch.mockResolvedValue( forms );
}

describe( 'Kobo Form block editor', () => {
	it( 'offers published forms only (FR-16)', async () => {
		withForms( [ PUBLISHED_GROUPED, UNPUBLISHED, PUBLISHED_GEO ] );
		renderEdit( Edit, DEFAULTS );

		const pickers = await screen.findAllByLabelText( 'Form' );
		const names = Array.from( pickers[ 0 ].options ).map(
			( option ) => option.textContent
		);
		expect( names ).toEqual( [
			'Choose a form',
			'Household survey',
			'Water points',
		] );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/qonnect/v1/forms',
		} );
	} );

	it( 'explains how to publish a form when none is published', async () => {
		withForms( [ UNPUBLISHED ] );
		renderEdit( Edit, DEFAULTS );

		expect(
			( await screen.findAllByText( /No form is published yet/ ) ).length
		).toBeGreaterThan( 0 );
	} );

	it( 'chooses a form and a height, with no language or return page yet', async () => {
		const user = userEvent.setup();
		withForms( [ PUBLISHED_GROUPED ] );
		const { attributes } = renderEdit( Edit, DEFAULTS );

		await user.selectOptions(
			( await screen.findAllByLabelText( 'Form' ) )[ 0 ],
			'12'
		);
		expect( attributes().formId ).toBe( 12 );
		expect(
			screen.getByText( 'Household survey', { selector: 'strong' } )
		).toBeInTheDocument();

		expect( screen.queryByLabelText( 'Language' ) ).not.toBeInTheDocument();
		expect(
			screen.queryByLabelText( 'Return page after submitting' )
		).not.toBeInTheDocument();

		const height = screen.getByLabelText( 'Height in pixels' );
		await user.clear( height );
		await user.type( height, '50' );
		await user.tab();
		expect( attributes().height ).toBe( 200 );
		expect( height ).toHaveValue( 200 );

		await user.clear( height );
		await user.type( height, '640' );
		expect( attributes().height ).toBe( 640 );
	} );

	it( 'previews the chosen form as a static summary, never an iframe', async () => {
		withForms( [ PUBLISHED_GROUPED ] );
		renderEdit( Edit, { ...DEFAULTS, formId: 12, height: 640 } );

		expect(
			await screen.findByText( 'Household survey', {
				selector: 'strong',
			} )
		).toBeInTheDocument();
		expect(
			screen.getByText( 'The form appears here on the published page.' )
		).toBeInTheDocument();
		expect( screen.getByText( /Height: 640 pixels/ ) ).toBeInTheDocument();
		expect( document.querySelector( 'iframe' ) ).toBeNull();
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/qonnect/v1/forms',
		} );
	} );

	it( 'warns in the editor when visitors would need a Kobo login (FR-25)', async () => {
		withForms( [ PUBLISHED_GEO ] );
		renderEdit( Edit, { ...DEFAULTS, formId: 14 } );

		expect(
			await screen.findByText(
				/This form accepts submissions only from people logged in to Kobo/,
				{ selector: NOTICE }
			)
		).toBeInTheDocument();
	} );

	it( 'warns when the chosen form is no longer published', async () => {
		withForms( [ PUBLISHED_GROUPED ] );
		renderEdit( Edit, { ...DEFAULTS, formId: 13 } );

		expect(
			await screen.findByText( /no longer published/, {
				selector: NOTICE,
			} )
		).toBeInTheDocument();
	} );

	it( 'says when a form is not deployed', async () => {
		withForms( [
			{ ...PUBLISHED_GROUPED, deployed: false, embeddable: false },
		] );
		renderEdit( Edit, { ...DEFAULTS, formId: 12 } );

		expect(
			await screen.findByText( /not deployed in Kobo/, {
				selector: NOTICE,
			} )
		).toBeInTheDocument();
	} );

	it( 'clamps the height like the server', () => {
		expect( clampHeight( '10' ) ).toBe( 200 );
		expect( clampHeight( '99999' ) ).toBe( 3000 );
		expect( clampHeight( '' ) ).toBe( 800 );
		expect( clampHeight( '640' ) ).toBe( 640 );
	} );
} );
