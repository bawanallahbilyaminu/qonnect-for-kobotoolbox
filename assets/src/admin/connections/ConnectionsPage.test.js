/**
 * Connections page: list, empty state, needs_reauth notice, verify and
 * delete confirmation.
 */
import { createElement } from '@wordpress/element';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import ConnectionsPage from './ConnectionsPage';
import {
	createConnection,
	deleteConnection,
	listConnections,
	verifyConnection,
} from '../api';

jest.mock( '../api' );

const active = {
	id: 1,
	name: 'Field team',
	server_url: 'https://kf.kobotoolbox.org',
	kobo_username: 'synthetic_user',
	status: 'active',
	created_at: '2026-11-10T12:00:00Z',
	updated_at: '2026-11-10T12:00:00Z',
	verified_at: '2026-11-10T12:00:00Z',
};
const broken = {
	...active,
	id: 2,
	name: 'Old key',
	server_url: 'https://eu.kobotoolbox.org',
	kobo_username: 'eu_user',
	status: 'needs_reauth',
	verified_at: null,
};

function setup( connections = [ active, broken ] ) {
	listConnections.mockResolvedValue( connections );
	const user = userEvent.setup();
	render( <ConnectionsPage /> );
	return { user };
}

// Modals hide the page from assistive technology, so rows are looked up
// with hidden: true.
const row = ( name ) =>
	screen.getByRole( 'row', { name: new RegExp( name ), hidden: true } );

// Messages also go to the a11y live regions; look in the visible notices.
const NOTICE = { selector: '.components-notice__content' };
const findNotice = ( text ) => screen.findByText( text, NOTICE );
const queryNotice = ( text ) => screen.queryByText( text, NOTICE );

afterEach( () => jest.resetAllMocks() );

describe( 'list', () => {
	it( 'shows name, server, Kobo username, status and last verified', async () => {
		setup();

		const table = await screen.findByRole( 'table', {
			name: 'Kobo connections',
		} );
		const first = within( table ).getByRole( 'row', {
			name: /Field team/,
		} );
		expect(
			within( first ).getByText( 'kf.kobotoolbox.org' )
		).toBeInTheDocument();
		expect(
			within( first ).getByText( 'synthetic_user' )
		).toBeInTheDocument();
		expect( within( first ).getByText( 'Connected' ) ).toBeInTheDocument();
		expect( first.querySelector( 'time' ) ).toHaveAttribute(
			'datetime',
			'2026-11-10T12:00:00Z'
		);

		const second = within( table ).getByRole( 'row', { name: /Old key/ } );
		expect(
			within( second ).getByText( 'eu.kobotoolbox.org' )
		).toBeInTheDocument();
		expect(
			within( second ).getByText( 'Needs a new token' )
		).toBeInTheDocument();
		expect( within( second ).getByText( 'Never' ) ).toBeInTheDocument();
	} );

	it( 'shows column headers and per-row actions named for the connection', async () => {
		setup();
		await screen.findByRole( 'table' );

		for ( const header of [
			'Name',
			'Server',
			'Kobo username',
			'Status',
			'Last verified',
			'Actions',
		] ) {
			expect(
				screen.getByRole( 'columnheader', { name: header } )
			).toBeInTheDocument();
		}
		expect(
			screen.getByRole( 'button', { name: 'Verify Field team' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Rename Field team' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', {
				name: 'Replace credentials Field team',
			} )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Delete Old key' } )
		).toBeInTheDocument();
	} );

	it( 'shows an empty state', async () => {
		setup( [] );

		expect(
			await screen.findByText( /No connections yet/ )
		).toBeInTheDocument();
		expect( screen.queryByRole( 'table' ) ).not.toBeInTheDocument();
	} );

	it( 'explains a failed load', async () => {
		listConnections.mockRejectedValue( { code: 'qonnect_forbidden' } );
		render( <ConnectionsPage /> );

		expect(
			await screen.findByText(
				'You do not have permission to manage Kobo connections.',
				{
					selector: '.components-notice__content',
				}
			)
		).toBeInTheDocument();
	} );
} );

describe( 'needs_reauth', () => {
	it( 'shows a clear notice with a button that opens replace credentials', async () => {
		const { user } = setup();

		const notice = (
			await screen.findByText( /Your token needs to be re-entered/ )
		).closest( '.components-notice' );
		expect( notice ).toHaveTextContent( 'Old key' );

		await user.click(
			within( notice ).getByRole( 'button', {
				name: 'Re-enter token for Old key',
			} )
		);

		const dialog = await screen.findByRole( 'dialog', {
			name: 'Replace credentials for Old key',
		} );
		expect( within( dialog ).getByLabelText( 'API token' ) ).toHaveValue(
			''
		);
		expect(
			within( dialog ).getByLabelText(
				'European Union (eu.kobotoolbox.org)'
			)
		).toBeChecked();
	} );

	it( 'shows no notice when every connection is active', async () => {
		setup( [ active ] );
		await screen.findByRole( 'table' );

		expect(
			queryNotice( /needs to be re-entered/ )
		).not.toBeInTheDocument();
	} );
} );

describe( 'verify', () => {
	it( 'reports success and refreshes the row', async () => {
		verifyConnection.mockResolvedValue( {
			...broken,
			status: 'active',
			verified_at: '2026-11-10T14:00:00Z',
		} );
		const { user } = setup();
		await screen.findByRole( 'table' );

		await user.click(
			screen.getByRole( 'button', { name: 'Verify Old key' } )
		);

		expect(
			await findNotice( 'Old key works. Connected as eu_user.' )
		).toBeInTheDocument();
		expect(
			within( row( 'Old key' ) ).getByText( 'Connected' )
		).toBeInTheDocument();
		expect(
			queryNotice( /needs to be re-entered/ )
		).not.toBeInTheDocument();
	} );

	it( 'reports a rejected token and marks the row', async () => {
		verifyConnection.mockRejectedValue( {
			code: 'qonnect_invalid_token',
			data: {
				status: 400,
				connection: { ...active, status: 'needs_reauth' },
			},
		} );
		const { user } = setup( [ active ] );
		await screen.findByRole( 'table' );

		await user.click(
			screen.getByRole( 'button', { name: 'Verify Field team' } )
		);

		expect(
			await findNotice( /Field team: Kobo did not accept this token/ )
		).toBeInTheDocument();
		expect(
			within( row( 'Field team' ) ).getByText( 'Needs a new token' )
		).toBeInTheDocument();
		expect(
			await findNotice( /Your token needs to be re-entered/ )
		).toBeInTheDocument();
	} );
} );

describe( 'delete', () => {
	it( 'asks for confirmation, saying forms and field settings go too', async () => {
		const { user } = setup();
		await screen.findByRole( 'table' );

		await user.click(
			screen.getByRole( 'button', { name: 'Delete Field team' } )
		);

		const dialog = await screen.findByRole( 'alertdialog', {
			name: 'Delete Field team?',
		} );
		expect( dialog ).toHaveTextContent(
			/registered forms and their field settings/
		);
		expect( dialog ).toHaveTextContent( /Nothing is deleted in Kobo/ );
		expect( deleteConnection ).not.toHaveBeenCalled();
	} );

	it( 'cancelling keeps the connection', async () => {
		const { user } = setup();
		await screen.findByRole( 'table' );
		await user.click(
			screen.getByRole( 'button', { name: 'Delete Field team' } )
		);

		await user.click(
			within( await screen.findByRole( 'alertdialog' ) ).getByRole(
				'button',
				{ name: 'Cancel' }
			)
		);

		await waitFor( () =>
			expect(
				screen.queryByRole( 'alertdialog' )
			).not.toBeInTheDocument()
		);
		expect( deleteConnection ).not.toHaveBeenCalled();
		expect( row( 'Field team' ) ).toBeInTheDocument();
	} );

	it( 'confirming deletes and removes the row', async () => {
		deleteConnection.mockResolvedValue( {
			deleted: true,
			id: 1,
			forms_deleted: 2,
			policies_deleted: 5,
		} );
		const { user } = setup();
		await screen.findByRole( 'table' );
		await user.click(
			screen.getByRole( 'button', { name: 'Delete Field team' } )
		);

		await user.click(
			within( await screen.findByRole( 'alertdialog' ) ).getByRole(
				'button',
				{ name: 'Delete connection' }
			)
		);

		expect( await findNotice( 'Deleted Field team.' ) ).toBeInTheDocument();
		expect( deleteConnection ).toHaveBeenCalledWith( 1 );
		expect(
			screen.queryByRole( 'row', { name: /Field team/, hidden: true } )
		).not.toBeInTheDocument();
	} );

	it( 'a failed delete keeps the dialog open with the reason', async () => {
		deleteConnection.mockRejectedValue( { code: 'qonnect_save_failed' } );
		const { user } = setup();
		await screen.findByRole( 'table' );
		await user.click(
			screen.getByRole( 'button', { name: 'Delete Field team' } )
		);

		await user.click(
			within( await screen.findByRole( 'alertdialog' ) ).getByRole(
				'button',
				{ name: 'Delete connection' }
			)
		);

		const dialog = await screen.findByRole( 'alertdialog' );
		expect(
			await within( dialog ).findByText(
				'The change could not be saved. Try again.',
				NOTICE
			)
		).toBeInTheDocument();
		expect( row( 'Field team' ) ).toBeInTheDocument();
	} );
} );

describe( 'add', () => {
	it( 'adds the new connection and announces the Kobo username', async () => {
		createConnection.mockResolvedValue( {
			...active,
			id: 3,
			name: 'New one',
			kobo_username: 'new_user',
		} );
		const { user } = setup( [] );
		await screen.findByText( /No connections yet/ );

		await user.click(
			screen.getByRole( 'button', { name: 'Add connection' } )
		);
		const dialog = await screen.findByRole( 'dialog', {
			name: 'Add a Kobo connection',
		} );
		await user.type( within( dialog ).getByLabelText( 'Name' ), 'New one' );
		await user.type(
			within( dialog ).getByLabelText( 'API token' ),
			'Bq7Wz2Kd9Lm4Xp6Rt3Nv8Hc5'
		);
		await user.click(
			within( dialog ).getByRole( 'button', { name: 'Connect and save' } )
		);

		expect(
			await findNotice( 'Connected as new_user.' )
		).toBeInTheDocument();
		expect( row( 'New one' ) ).toBeInTheDocument();
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		expect( document.body.innerHTML ).not.toContain(
			'Bq7Wz2Kd9Lm4Xp6Rt3Nv8Hc5'
		);
	} );

	it( 'opens and closes the add form by keyboard', async () => {
		const { user } = setup( [] );
		await screen.findByText( /No connections yet/ );

		screen.getByRole( 'button', { name: 'Add connection' } ).focus();
		await user.keyboard( '{Enter}' );
		const dialog = await screen.findByRole( 'dialog', {
			name: 'Add a Kobo connection',
		} );
		expect( dialog ).toContainElement( document.activeElement );

		await user.keyboard( '{Escape}' );
		await waitFor( () =>
			expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument()
		);
	} );
} );
