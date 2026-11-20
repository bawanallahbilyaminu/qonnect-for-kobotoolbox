/**
 * Field Selector (UC-02; FR-12, FR-13, FR-14, FR-15, FR-25): default deny,
 * groups and languages, the sensitive-field confirmation, orphaned
 * policies, the summary and saving only what changed.
 */
import { createElement } from '@wordpress/element';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import FieldSelector from './FieldSelector';
import { getSchema, getSettings, savePolicies } from '../api';
import { schema, settings } from './fixtures';

jest.mock( '../api' );

afterEach( () => jest.resetAllMocks() );

async function setup( {
	schemaResponse = schema(),
	settingsResponse = settings(),
} = {} ) {
	getSchema.mockResolvedValue( schemaResponse );
	getSettings.mockResolvedValue( settingsResponse );
	const onBack = jest.fn();
	const user = userEvent.setup();
	render( <FieldSelector formId={ 12 } onBack={ onBack } /> );
	await screen.findByRole( 'heading', {
		name: 'Choose fields: Household survey',
	} );
	return { user, onBack };
}

const box = ( name ) => screen.getByRole( 'checkbox', { name, hidden: true } );
const notice = ( text ) =>
	screen.findByText( text, { selector: '.components-notice__content' } );

describe( 'default deny (FR-12)', () => {
	it( 'shows every value field unticked, grouped, without notes', async () => {
		await setup();

		[
			'District',
			'Name of household head',
			'Household size',
			'Age',
		].forEach( ( name ) => expect( box( name ) ).not.toBeChecked() );
		expect( screen.queryByText( 'Thank you' ) ).not.toBeInTheDocument();
		expect(
			screen.getByRole( 'group', { name: 'household' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'group', { name: /household › members/ } )
		).toHaveTextContent( 'Repeat group' );
		expect(
			screen.getByText( '0 of 4 fields shared' )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'No changes to save' } )
		).toHaveAttribute( 'aria-disabled', 'true' );
	} );

	it( 'moves focus to the heading so the new screen is announced', async () => {
		await setup();

		expect(
			screen.getByRole( 'heading', {
				name: 'Choose fields: Household survey',
			} )
		).toHaveFocus();
	} );

	it( 'shows labels in the language the admin picks', async () => {
		const { user } = await setup();

		await user.selectOptions(
			screen.getByLabelText( 'Show labels in' ),
			'Hausa (ha)'
		);

		expect( box( 'Gunduma' ) ).toBeInTheDocument();
		expect( box( 'Sunan maigida' ) ).toBeInTheDocument();
	} );

	it( 'starts in the form’s display language when one is set', async () => {
		await setup( {
			settingsResponse: settings( { label_language: 'Hausa (ha)' } ),
		} );

		expect( box( 'Yawan iyali' ) ).toBeInTheDocument();
	} );
} );

describe( 'saving (FR-13)', () => {
	it( 'sends only the changed fields and updates the summary', async () => {
		const { user } = await setup();
		savePolicies.mockResolvedValue( {
			form_id: 12,
			policies: {
				district: 'allowed',
				'household/head_name': 'blocked',
				'household/size': 'blocked',
				'household/members/member_age': 'blocked',
			},
			orphaned_policies: [],
			summary: { fields: 4, shared: 1, sensitive_shared: 0 },
		} );

		await user.click( box( 'District' ) );

		expect(
			screen.getByText( '1 of 4 fields shared' )
		).toBeInTheDocument();
		await user.click(
			screen.getByRole( 'button', { name: 'Save 1 change' } )
		);

		expect( savePolicies ).toHaveBeenCalledWith(
			12,
			{ district: 'allowed' },
			[]
		);
		expect(
			await notice( 'Saved. 1 of 4 fields are shared.' )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'No changes to save' } )
		).toBeInTheDocument();
	} );

	it( 'undo puts every field back to its saved policy', async () => {
		const { user } = await setup();

		await user.click( box( 'District' ) );
		await user.click(
			screen.getByRole( 'button', { name: 'Undo changes' } )
		);

		expect( box( 'District' ) ).not.toBeChecked();
		expect( savePolicies ).not.toHaveBeenCalled();
	} );

	it( 'shows a mapped message when saving fails', async () => {
		const { user } = await setup();
		savePolicies.mockRejectedValue( {
			code: 'qonnect_unknown_field',
			message: 'raw',
			data: { status: 400, paths: [ 'district' ] },
		} );

		await user.click( box( 'District' ) );
		await user.click(
			screen.getByRole( 'button', { name: 'Save 1 change' } )
		);

		expect(
			await screen.findByText( /no longer in this form/, {
				selector: '.components-notice__content',
			} )
		).toBeInTheDocument();
		expect( box( 'District' ) ).toBeChecked();
	} );
} );

describe( 'sensitive fields (FR-14)', () => {
	it( 'shows the privacy warnings next to the field', async () => {
		await setup();

		const warnings = screen.getByRole( 'list', {
			name: 'Privacy warnings for Name of household head',
		} );
		expect( warnings ).toHaveTextContent( /Free text/ );
		expect( warnings ).toHaveTextContent( /question name suggests/ );
	} );

	it( 'keeps the field blocked when the admin does not confirm', async () => {
		const { user } = await setup();

		await user.click( box( 'Name of household head' ) );
		const dialog = await screen.findByRole( 'alertdialog', {
			name: 'Share "Name of household head"?',
		} );
		await user.click(
			within( dialog ).getByRole( 'button', { name: 'Keep it blocked' } )
		);

		expect( box( 'Name of household head' ) ).not.toBeChecked();
		expect(
			screen.getByText( '0 of 4 fields shared' )
		).toBeInTheDocument();
	} );

	it( 'shares it after confirmation and sends confirm_sensitive', async () => {
		const { user } = await setup();
		savePolicies.mockResolvedValue( {
			form_id: 12,
			policies: { 'household/head_name': 'allowed' },
			orphaned_policies: [],
			summary: { fields: 4, shared: 1, sensitive_shared: 1 },
		} );

		await user.click( box( 'Name of household head' ) );
		const dialog = await screen.findByRole( 'alertdialog' );
		expect( dialog ).toHaveTextContent( /Free text/ );
		await user.click(
			within( dialog ).getByRole( 'button', { name: 'Share this field' } )
		);

		expect( box( 'Name of household head' ) ).toBeChecked();
		expect(
			screen.getByText( '1 shared field may contain personal data' )
		).toBeInTheDocument();
		await user.click(
			screen.getByRole( 'button', { name: 'Save 1 change' } )
		);

		expect( savePolicies ).toHaveBeenCalledWith(
			12,
			{ 'household/head_name': 'allowed' },
			[ 'household/head_name' ]
		);
	} );

	it( 'does not ask again for a sensitive field that is already shared', async () => {
		const fields = schema().fields.map( ( field ) =>
			'household/head_name' === field.path
				? { ...field, policy: 'allowed' }
				: field
		);
		const { user } = await setup( {
			schemaResponse: schema( { fields } ),
		} );

		await user.click( box( 'Name of household head' ) );
		await user.click( box( 'Name of household head' ) );

		expect( screen.queryByRole( 'alertdialog' ) ).not.toBeInTheDocument();
		expect( box( 'Name of household head' ) ).toBeChecked();
	} );
} );

describe( 'orphaned policies', () => {
	it( 'lists them separately and says they are never shared', async () => {
		await setup( {
			schemaResponse: schema( {
				orphaned_policies: [
					{
						path: 'old_question',
						policy: 'allowed',
						orphaned_at: '2026-11-01T10:00:00Z',
					},
				],
			} ),
		} );

		const section = screen.getByRole( 'region', {
			name: 'Fields no longer in the form',
		} );
		expect( section ).toHaveTextContent( 'old_question' );
		expect( section ).toHaveTextContent( /never shared/ );
		expect( section ).toHaveTextContent(
			/was shared before it was removed/
		);
		expect(
			screen.queryByRole( 'checkbox', { name: /old_question/ } )
		).not.toBeInTheDocument();
	} );

	it( 'shows no section when there are none', async () => {
		await setup();

		expect(
			screen.queryByRole( 'region', {
				name: 'Fields no longer in the form',
			} )
		).not.toBeInTheDocument();
	} );
} );

describe( 'login warning (FR-25)', () => {
	it( 'warns when visitors would have to log in to Kobo', async () => {
		await setup( {
			schemaResponse: schema( {
				embed: {
					anonymous_submissions: false,
					account_requires_login: true,
					login_warning: 'login_required',
				},
			} ),
		} );

		expect(
			screen.getByText( /Kobo login screen/, {
				selector: '.qonnect-login-warning p',
			} )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'link', {
				name: /How to allow submissions without a login in Kobo/,
			} )
		).toHaveAttribute(
			'href',
			expect.stringContaining( 'support.kobotoolbox.org' )
		);
	} );

	it( 'says nothing when anyone can submit', async () => {
		await setup();

		expect( document.querySelector( '.qonnect-login-warning' ) ).toBeNull();
	} );
} );

describe( 'loading', () => {
	it( 'shows a mapped error and a way back when the form is missing', async () => {
		getSchema.mockRejectedValue( {
			code: 'qonnect_form_not_found',
			message: 'raw',
			data: { status: 404 },
		} );
		getSettings.mockResolvedValue( settings() );
		const onBack = jest.fn();
		const user = userEvent.setup();
		render( <FieldSelector formId={ 99 } onBack={ onBack } /> );

		expect(
			await screen.findByText( /not registered on this site/, {
				selector: '.components-notice__content',
			} )
		).toBeInTheDocument();
		await user.click(
			screen.getByRole( 'button', { name: '← Back to forms' } )
		);
		await waitFor( () => expect( onBack ).toHaveBeenCalled() );
	} );
} );
