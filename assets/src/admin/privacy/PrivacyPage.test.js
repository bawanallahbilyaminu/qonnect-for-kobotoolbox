/**
 * Privacy page (FR-54).
 */
import { createElement } from '@wordpress/element';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import PrivacyPage, { fieldsUrl, publicText } from './PrivacyPage';
import { deleteStoredData, getPrivacy } from '../api';
import { namesForm } from '../shared/DeleteDataDialog';

jest.mock( '../api' );

const PUBLISHED = {
	form_id: 5,
	name: 'Water points',
	connection_id: 1,
	published: true,
	submissions: 7,
	last_synced_at: '2026-11-11T12:00:00Z',
	location: true,
	value_fields: 7,
	stored_fields: [
		{ path: 'site_name', label: 'Site name' },
		{ path: 'status', label: 'Status' },
	],
	shared_fields: [
		{
			path: 'location',
			label: 'Location',
			type: 'geopoint',
			warnings: [ 'location' ],
			sensitive: true,
		},
		{
			path: 'status',
			label: 'Status',
			type: 'select_one',
			warnings: [],
			sensitive: false,
		},
	],
};

const UNPUBLISHED = {
	...PUBLISHED,
	form_id: 6,
	name: 'Staff survey',
	published: false,
	submissions: 0,
	stored_fields: [],
	shared_fields: [],
};

afterEach( () => jest.resetAllMocks() );

async function setup() {
	getPrivacy.mockResolvedValue( { forms: [ PUBLISHED, UNPUBLISHED ] } );
	const user = userEvent.setup();
	render( <PrivacyPage /> );
	await screen.findByRole( 'heading', { name: 'Privacy', level: 1 } );
	return user;
}

describe( 'Privacy page', () => {
	it( 'says plainly that nothing is deleted in Kobo', async () => {
		await setup();
		expect(
			screen.getByText( /nothing is ever deleted in Kobo/ )
		).toBeInTheDocument();
	} );

	it( 'shows per form what is stored, shared, public and sensitive', async () => {
		await setup();

		const water = screen.getByRole( 'region', { name: /Water points/ } );
		expect( water ).toHaveTextContent(
			'Published: anyone can read the 2 shared fields below'
		);
		expect( water ).toHaveTextContent(
			'7 submissions stored on this site'
		);
		expect( water ).toHaveTextContent(
			'1 shared field may contain personal data:'
		);
		expect( water ).toHaveTextContent( 'Shared fields (2)' );
		expect( water ).toHaveTextContent( 'Answers to: Site name, Status.' );
		expect(
			within( water ).getAllByText( 'May contain personal data' )
		).toHaveLength( 1 );

		const staff = screen.getByRole( 'region', { name: /Staff survey/ } );
		expect( staff ).toHaveTextContent(
			'Not published: visitors see nothing from this form.'
		);
		expect( staff ).toHaveTextContent( 'No field is shared.' );
		expect(
			within( staff ).getByRole( 'button', {
				name: 'Delete stored data Staff survey',
			} )
		).toBeDisabled();
		expect(
			within( staff ).getByRole( 'link', {
				name: 'Choose fields Staff survey',
			} )
		).toHaveAttribute(
			'href',
			'admin.php?page=qonnect-forms&connection=1&form=6'
		);
	} );

	it( 'deletes a form’s stored data after its name is typed', async () => {
		const user = await setup();
		deleteStoredData.mockResolvedValue( {
			deleted: true,
			form_id: 5,
			submissions_deleted: 7,
		} );
		await user.click(
			screen.getByRole( 'button', {
				name: 'Delete stored data Water points',
			} )
		);
		const dialog = screen.getByRole( 'alertdialog' );
		await user.type(
			within( dialog ).getByLabelText(
				/Type the form’s name to confirm/
			),
			'Water points'
		);
		await user.click(
			within( dialog ).getByRole( 'button', {
				name: 'Delete stored data',
			} )
		);
		expect( deleteStoredData ).toHaveBeenCalledWith( 5 );
		expect(
			await screen.findByText(
				/Deleted 7 stored submissions of Water points/,
				{
					selector: '.components-notice__content',
				}
			)
		).toBeInTheDocument();
		expect( getPrivacy ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'has the checklist and the policy guide link', async () => {
		const user = await setup();
		await user.click( screen.getByText( 'Show the checklist' ) );
		expect(
			screen.getByText(
				/Did respondents agree that their answers may be published/
			)
		).toBeVisible();
		expect(
			screen.getByRole( 'link', {
				name: 'Suggested privacy policy text (Policy guide)',
			} )
		).toHaveAttribute( 'href', 'options-privacy.php?tab=policyguide' );
	} );
} );

describe( 'privacy helpers', () => {
	it( 'matches the typed name ignoring case and spaces', () => {
		expect( namesForm( '  water POINTS ', 'Water points' ) ).toBe( true );
		expect( namesForm( 'Water', 'Water points' ) ).toBe( false );
		expect( namesForm( '', 'Water points' ) ).toBe( false );
	} );

	it( 'words the public state', () => {
		expect( publicText( { ...PUBLISHED, shared_fields: [] } ) ).toMatch(
			/only the number of submissions/
		);
		expect( fieldsUrl( PUBLISHED ) ).toBe(
			'admin.php?page=qonnect-forms&connection=1&form=5'
		);
	} );
} );
