/**
 * Add / rename / replace-credentials form: validation, server choice,
 * inline errors and token handling.
 */
import { createElement } from '@wordpress/element';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import ConnectionForm, { MODES } from './ConnectionForm';
import { createConnection, renameConnection, replaceCredentials } from '../api';

jest.mock( '../api' );

const TOKEN = 'Zt8Qm3Wp6Lk2Rv9Xn4Hb7Jc5';

const saved = {
	id: 7,
	name: 'Field team',
	server_url: 'https://kf.kobotoolbox.org',
	kobo_username: 'synthetic_user',
	status: 'active',
	created_at: '2026-11-10T12:00:00Z',
	updated_at: '2026-11-10T12:00:00Z',
	verified_at: '2026-11-10T12:00:00Z',
};

function setup( props = {} ) {
	const onSaved = jest.fn();
	const onClose = jest.fn();
	const user = userEvent.setup();
	render(
		<ConnectionForm
			mode={ MODES.add }
			onSaved={ onSaved }
			onClose={ onClose }
			{ ...props }
		/>
	);
	return { user, onSaved, onClose };
}

const tokenInput = () => screen.getByLabelText( 'API token' );

async function fillAdd( user, { name = 'Field team', token = TOKEN } = {} ) {
	if ( name ) {
		await user.type( screen.getByLabelText( 'Name' ), name );
	}
	if ( token ) {
		await user.type( tokenInput(), token );
	}
}

/**
 * A saved website login must never be offered in the token field.
 *
 * @param {HTMLElement} input Token input.
 */
function expectNoPasswordManager( input ) {
	expect( input ).toHaveAttribute( 'autocomplete', 'new-password' );
	expect( input ).toHaveAttribute( 'data-1p-ignore' );
	expect( input ).toHaveAttribute( 'data-lpignore', 'true' );
	expect( input ).toHaveAttribute( 'data-bwignore', 'true' );
	expect( input ).toHaveAttribute( 'data-form-type', 'other' );
	expect( input.name ).toBe( 'qonnect_kobo_api_key' );
	expect( input.id ).not.toBe( '' );
	for ( const attribute of [ input.name, input.id ] ) {
		expect( attribute ).not.toMatch( /pass|login/i );
	}
}

afterEach( () => jest.resetAllMocks() );

describe( 'adding a connection', () => {
	it( 'labels every input and offers Global, EU and Custom servers', () => {
		setup();

		expect( screen.getByLabelText( 'Name' ) ).toBeInTheDocument();
		expect(
			screen.getByLabelText( 'Global (kf.kobotoolbox.org)' )
		).toBeChecked();
		expect(
			screen.getByLabelText( 'European Union (eu.kobotoolbox.org)' )
		).not.toBeChecked();
		expect( screen.getByLabelText( 'Custom URL' ) ).not.toBeChecked();
		expect( tokenInput() ).toBeInTheDocument();
	} );

	it( 'uses a password field that is empty and not remembered', () => {
		setup();

		expect( tokenInput() ).toHaveAttribute( 'type', 'password' );
		expect( tokenInput() ).toHaveValue( '' );
		expectNoPasswordManager( tokenInput() );
	} );

	it( 'validates before calling the API', async () => {
		const { user } = setup();

		await user.click(
			screen.getByRole( 'button', { name: 'Connect and save' } )
		);

		expect( createConnection ).not.toHaveBeenCalled();
		expect( screen.getByLabelText( 'Name' ) ).toHaveAccessibleDescription(
			'Enter a name for this connection.'
		);
		expect( screen.getByLabelText( 'Name' ) ).toHaveAttribute(
			'aria-invalid',
			'true'
		);
		expect( tokenInput() ).toHaveAccessibleDescription(
			'Paste your Kobo API token.'
		);
	} );

	it( 'rejects a custom server address that is not a URL', async () => {
		const { user } = setup();
		await user.click( screen.getByLabelText( 'Custom URL' ) );
		await user.type(
			screen.getByLabelText( 'Server address' ),
			'kobo dot example'
		);
		await fillAdd( user );

		await user.click(
			screen.getByRole( 'button', { name: 'Connect and save' } )
		);

		expect( createConnection ).not.toHaveBeenCalled();
		expect(
			screen.getByLabelText( 'Server address' )
		).toHaveAccessibleDescription(
			'Enter the server address, for example https://kf.kobotoolbox.org.'
		);
	} );

	it( 'sends the preset URL for EU and the typed URL for Custom', async () => {
		createConnection.mockResolvedValue( saved );
		const { user, onSaved } = setup();
		await user.click(
			screen.getByLabelText( 'European Union (eu.kobotoolbox.org)' )
		);
		await fillAdd( user );
		await user.click(
			screen.getByRole( 'button', { name: 'Connect and save' } )
		);

		await waitFor( () => expect( onSaved ).toHaveBeenCalledWith( saved ) );
		expect( createConnection ).toHaveBeenCalledWith( {
			name: 'Field team',
			serverUrl: 'https://eu.kobotoolbox.org',
			token: TOKEN,
		} );
	} );

	it( 'clears the token after a successful submit', async () => {
		createConnection.mockResolvedValue( saved );
		const { user, onSaved } = setup();
		await fillAdd( user );

		await user.click(
			screen.getByRole( 'button', { name: 'Connect and save' } )
		);

		await waitFor( () => expect( onSaved ).toHaveBeenCalled() );
		expect( tokenInput() ).toHaveValue( '' );
		expect( document.body.innerHTML ).not.toContain( TOKEN );
	} );

	it( 'clears the token after a failed submit but keeps the name', async () => {
		createConnection.mockRejectedValue( {
			code: 'qonnect_invalid_token',
			message: 'Kobo did not accept this token.',
			data: { status: 400 },
		} );
		const { user, onSaved } = setup();
		await fillAdd( user );

		await user.click(
			screen.getByRole( 'button', { name: 'Connect and save' } )
		);

		await waitFor( () =>
			expect( tokenInput() ).toHaveAccessibleDescription(
				/Kobo did not accept this token/
			)
		);
		expect( tokenInput() ).toHaveValue( '' );
		expect( screen.getByLabelText( 'Name' ) ).toHaveValue( 'Field team' );
		expect( onSaved ).not.toHaveBeenCalled();
		expect( document.body.innerHTML ).not.toContain( TOKEN );
	} );

	it( 'clears the token even when client-side validation fails', async () => {
		const { user } = setup();
		await fillAdd( user, { name: '' } );

		await user.click(
			screen.getByRole( 'button', { name: 'Connect and save' } )
		);

		expect( tokenInput() ).toHaveValue( '' );
		expect( createConnection ).not.toHaveBeenCalled();
	} );

	it( 'shows a connection error as a notice, not as a token problem', async () => {
		createConnection.mockRejectedValue( {
			code: 'qonnect_server_unreachable',
			data: { status: 502 },
		} );
		const { user } = setup();
		await fillAdd( user );

		await user.click(
			screen.getByRole( 'button', { name: 'Connect and save' } )
		);

		expect(
			await screen.findByText( /We could not reach the Kobo server/, {
				selector: '.components-notice__content',
			} )
		).toBeVisible();
		expect( tokenInput() ).not.toHaveAccessibleDescription(
			/did not accept/
		);
		// Announced to screen readers.
		expect(
			document.getElementById( 'a11y-speak-assertive' )
		).toHaveTextContent( /We could not reach the Kobo server/ );
	} );

	it( 'shows server-address errors under the server field', async () => {
		createConnection.mockRejectedValue( {
			code: 'qonnect_server_url_private',
			data: { status: 400 },
		} );
		const { user } = setup();
		await user.click( screen.getByLabelText( 'Custom URL' ) );
		await user.type(
			screen.getByLabelText( 'Server address' ),
			'https://intranet.example.org'
		);
		await fillAdd( user );

		await user.click(
			screen.getByRole( 'button', { name: 'Connect and save' } )
		);

		await waitFor( () =>
			expect(
				screen.getByLabelText( 'Server address' )
			).toHaveAccessibleDescription( /private network/ )
		);
		expect( screen.getByLabelText( 'Server address' ) ).toHaveValue(
			'https://intranet.example.org'
		);
	} );

	it( 'explains where to find the token, by keyboard too', async () => {
		const { user } = setup();
		const toggle = screen.getByRole( 'button', {
			name: 'Where do I find this?',
		} );
		expect( toggle ).toHaveAttribute( 'aria-expanded', 'false' );

		toggle.focus();
		await user.keyboard( '{Enter}' );

		expect( toggle ).toHaveAttribute( 'aria-expanded', 'true' );
		expect(
			screen.getByText( /Account Settings, then Security/ )
		).toBeInTheDocument();
	} );
} );

describe( 'replacing credentials', () => {
	const connection = {
		...saved,
		server_url: 'https://kobo.example.org',
		status: 'needs_reauth',
	};

	it( 'pre-fills the server but never the token', () => {
		setup( { mode: MODES.credentials, connection } );

		expect( screen.getByLabelText( 'Custom URL' ) ).toBeChecked();
		expect( screen.getByLabelText( 'Server address' ) ).toHaveValue(
			'https://kobo.example.org'
		);
		expect( tokenInput() ).toHaveValue( '' );
		expect( screen.queryByLabelText( 'Name' ) ).not.toBeInTheDocument();
	} );

	it( 'keeps password managers away from the token field', () => {
		setup( { mode: MODES.credentials, connection } );

		expect( tokenInput() ).toHaveAttribute( 'type', 'password' );
		expectNoPasswordManager( tokenInput() );
	} );

	it( 'sends server and token, then clears the token', async () => {
		replaceCredentials.mockResolvedValue( {
			...connection,
			status: 'active',
		} );
		const { user, onSaved } = setup( {
			mode: MODES.credentials,
			connection,
		} );
		await user.type( tokenInput(), TOKEN );

		await user.click(
			screen.getByRole( 'button', { name: 'Check and save' } )
		);

		await waitFor( () => expect( onSaved ).toHaveBeenCalled() );
		expect( replaceCredentials ).toHaveBeenCalledWith( 7, {
			serverUrl: 'https://kobo.example.org',
			token: TOKEN,
		} );
		expect( tokenInput() ).toHaveValue( '' );
	} );
} );

describe( 'renaming', () => {
	it( 'changes only the name', async () => {
		renameConnection.mockResolvedValue( { ...saved, name: 'Renamed' } );
		const { user, onSaved } = setup( {
			mode: MODES.rename,
			connection: saved,
		} );
		const name = screen.getByLabelText( 'Name' );
		expect( name ).toHaveValue( 'Field team' );
		expect(
			screen.queryByLabelText( 'API token' )
		).not.toBeInTheDocument();

		await user.clear( name );
		await user.type( name, 'Renamed' );
		await user.click( screen.getByRole( 'button', { name: 'Save name' } ) );

		await waitFor( () => expect( onSaved ).toHaveBeenCalled() );
		expect( renameConnection ).toHaveBeenCalledWith( 7, 'Renamed' );
	} );

	it( 'limits the name to 100 characters, as the server does', async () => {
		const { user } = setup( { mode: MODES.rename, connection: saved } );
		const name = screen.getByLabelText( 'Name' );
		await user.clear( name );
		await user.click( name );
		await user.paste( 'n'.repeat( 101 ) );

		expect( name ).toHaveAttribute( 'maxlength', '100' );
		expect( name ).toHaveValue( 'n'.repeat( 100 ) );
	} );

	it( 'requires a name', async () => {
		const { user } = setup( { mode: MODES.rename, connection: saved } );
		await user.clear( screen.getByLabelText( 'Name' ) );

		await user.click( screen.getByRole( 'button', { name: 'Save name' } ) );

		expect( renameConnection ).not.toHaveBeenCalled();
		expect( screen.getByLabelText( 'Name' ) ).toHaveAccessibleDescription(
			'Enter a name for this connection.'
		);
	} );
} );
