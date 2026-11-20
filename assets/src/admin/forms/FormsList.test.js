/**
 * Forms list (UC-02; FR-10, FR-11, FR-12, FR-25): connection choice,
 * paging, import, re-import changes and the login warning.
 */
import { createElement } from '@wordpress/element';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import FormsList, { PER_PAGE } from './FormsList';
import { importForm, listAssets, listConnections } from '../api';
import { asset, assetPage, CONNECTION } from './fixtures';

jest.mock( '../api' );

afterEach( () => jest.resetAllMocks() );

function setup( props = {} ) {
	const onConnection = jest.fn();
	const onOpenForm = jest.fn();
	const user = userEvent.setup();
	render(
		<FormsList
			connectionId={ null }
			onConnection={ onConnection }
			onOpenForm={ onOpenForm }
			{ ...props }
		/>
	);
	return { user, onConnection, onOpenForm };
}

const rowOf = async ( name ) =>
	( await screen.findByRole( 'rowheader', { name, hidden: true } ) ).closest(
		'tr'
	);
const notice = ( text ) =>
	screen.findByText( text, { selector: '.components-notice__content *' } );

describe( 'choosing a connection', () => {
	it( 'uses the only connection without asking', async () => {
		listConnections.mockResolvedValue( [ CONNECTION ] );
		listAssets.mockResolvedValue( assetPage( [ asset() ] ) );
		setup();

		expect( await rowOf( 'Household survey' ) ).toBeInTheDocument();
		expect( listAssets ).toHaveBeenCalledWith( 3, {
			page: 1,
			perPage: PER_PAGE,
		} );
		expect(
			screen.queryByLabelText( 'Kobo connection' )
		).not.toBeInTheDocument();
	} );

	it( 'asks which connection when there are several', async () => {
		listConnections.mockResolvedValue( [
			CONNECTION,
			{ ...CONNECTION, id: 4, name: 'EU office' },
		] );
		const { user, onConnection } = setup();

		const select = await screen.findByLabelText( 'Kobo connection' );
		expect(
			screen.getByText( 'Choose a connection to see its forms.' )
		).toBeInTheDocument();
		expect( listAssets ).not.toHaveBeenCalled();

		await user.selectOptions( select, '4' );
		expect( onConnection ).toHaveBeenCalledWith( 4 );
	} );

	it( 'points to Connections when there is none', async () => {
		listConnections.mockResolvedValue( [] );
		setup();

		expect(
			await screen.findByRole( 'link', { name: 'Go to Connections' } )
		).toHaveAttribute( 'href', 'admin.php?page=qonnect' );
	} );
} );

describe( 'the list (FR-10)', () => {
	beforeEach( () => listConnections.mockResolvedValue( [ CONNECTION ] ) );

	it( 'shows each survey’s status, counts and whether it is imported', async () => {
		listAssets.mockResolvedValue(
			assetPage( [
				asset(),
				asset( {
					uid: 'aSynthetic000000000002',
					name: 'Draft census',
					deployed: false,
					submission_count: 0,
					last_submission_time: null,
					anonymous_submissions: null,
					login_warning: 'login_possible',
				} ),
				asset( {
					uid: 'aSynthetic000000000003',
					name: 'Clinic visits',
					form_id: 12,
				} ),
			] )
		);
		setup();

		const survey = await rowOf( 'Household survey' );
		expect( survey ).toHaveTextContent( 'Yes' );
		expect( survey ).toHaveTextContent( '1,200' );
		expect( survey ).toHaveTextContent( 'Allowed' );
		expect( survey ).toHaveTextContent( 'Not imported' );
		expect(
			within( survey ).getByRole( 'button', {
				name: 'Import Household survey',
				hidden: true,
			} )
		).toBeInTheDocument();

		const draft = await rowOf( 'Draft census' );
		expect( draft ).toHaveTextContent( 'No, draft only' );
		expect( draft ).toHaveTextContent( 'None yet' );
		expect( draft ).toHaveTextContent( 'Unknown' );
		expect( draft ).toHaveTextContent( 'Deploy it in Kobo to import it.' );
		expect(
			within( draft ).queryByRole( 'button', { hidden: true } )
		).not.toBeInTheDocument();

		const imported = await rowOf( 'Clinic visits' );
		expect( imported ).toHaveTextContent( 'Imported' );
		expect(
			within( imported ).getByRole( 'button', {
				name: 'Refresh from Kobo Clinic visits',
				hidden: true,
			} )
		).toBeInTheDocument();
	} );

	it( 'opens the Field Selector of an imported form', async () => {
		listAssets.mockResolvedValue(
			assetPage( [ asset( { form_id: 12 } ) ] )
		);
		const { user, onOpenForm } = setup();

		await user.click(
			within( await rowOf( 'Household survey' ) ).getByRole( 'button', {
				name: 'Choose fields Household survey',
				hidden: true,
			} )
		);

		expect( onOpenForm ).toHaveBeenCalledWith( 12 );
	} );

	it( 'pages through the surveys', async () => {
		listAssets
			.mockResolvedValueOnce(
				assetPage( [ asset() ], { total: 30, total_pages: 2 } )
			)
			.mockResolvedValueOnce(
				assetPage(
					[
						asset( {
							uid: 'aSynthetic000000000026',
							name: 'Water points',
						} ),
					],
					{ page: 2, total: 30, total_pages: 2 }
				)
			);
		const { user } = setup();

		await rowOf( 'Household survey' );
		expect(
			screen.getByText( 'Page 1 of 2 (30 forms)' )
		).toBeInTheDocument();
		const previous = screen.getByRole( 'button', {
			name: 'Previous page',
		} );
		expect( previous ).toHaveAttribute( 'aria-disabled', 'true' );
		await user.click( previous );
		expect( listAssets ).toHaveBeenCalledTimes( 1 );

		await user.click( screen.getByRole( 'button', { name: 'Next page' } ) );

		expect( await rowOf( 'Water points' ) ).toBeInTheDocument();
		expect( listAssets ).toHaveBeenLastCalledWith( 3, {
			page: 2,
			perPage: PER_PAGE,
		} );
		expect(
			screen.getByRole( 'button', { name: 'Next page' } )
		).toHaveAttribute( 'aria-disabled', 'true' );
	} );

	it( 'explains a token problem and links to Connections', async () => {
		listAssets.mockRejectedValue( {
			code: 'qonnect_needs_reauth',
			message: 'raw',
			data: { status: 409 },
		} );
		setup();

		const link = await screen.findByRole( 'link', {
			name: 'Go to Connections',
		} );
		expect( link.closest( '.components-notice' ) ).toHaveTextContent(
			/token/i
		);
	} );
} );

describe( 'login warning (FR-25)', () => {
	beforeEach( () => listConnections.mockResolvedValue( [ CONNECTION ] ) );

	it( 'says in plain words when visitors must log in, with Kobo’s help link', async () => {
		listAssets.mockResolvedValue(
			assetPage( [
				asset( {
					anonymous_submissions: false,
					login_warning: 'login_required',
				} ),
			] )
		);
		setup();

		const row = await rowOf( 'Household survey' );
		expect( row ).toHaveTextContent( 'Visitors must log in to Kobo' );
		expect(
			within( row ).getByRole( 'link', {
				name: /How to allow submissions without a login in Kobo/,
				hidden: true,
			} )
		).toHaveAttribute(
			'href',
			'https://support.kobotoolbox.org/project_sharing_settings.html#allowing-submissions-without-authentication'
		);
	} );

	it( 'shows no warning when anyone can submit', async () => {
		listAssets.mockResolvedValue( assetPage( [ asset() ] ) );
		setup();

		const row = await rowOf( 'Household survey' );
		expect( row ).toHaveTextContent( 'Anyone can submit' );
		expect(
			within( row ).queryByRole( 'link', { hidden: true } )
		).not.toBeInTheDocument();
	} );
} );

describe( 'import and refresh (FR-11, FR-12)', () => {
	beforeEach( () => listConnections.mockResolvedValue( [ CONNECTION ] ) );

	const imported = ( overrides = {} ) => ( {
		id: 12,
		connection_id: 3,
		asset_uid: 'aSynthetic000000000001',
		name: 'Household survey',
		field_count: 4,
		embed: {
			anonymous_submissions: true,
			account_requires_login: true,
			login_warning: 'none',
		},
		created: true,
		changes: {
			added: [],
			removed: [],
			changed: [],
			orphaned_policies: [],
			reblocked: [],
		},
		...overrides,
	} );

	it( 'imports a form, says every field starts blocked and offers the selector', async () => {
		listAssets.mockResolvedValue( assetPage( [ asset() ] ) );
		importForm.mockResolvedValue( imported() );
		const { user, onOpenForm } = setup();

		const row = await rowOf( 'Household survey' );
		await user.click(
			within( row ).getByRole( 'button', {
				name: 'Import Household survey',
				hidden: true,
			} )
		);

		expect( importForm ).toHaveBeenCalledWith(
			3,
			'aSynthetic000000000001'
		);
		expect(
			await notice(
				'Imported Household survey with 4 fields. Every field is blocked until you choose to share it.'
			)
		).toBeInTheDocument();
		expect( row ).toHaveTextContent( 'Imported' );
		await user.click(
			screen.getByRole( 'button', { name: 'Choose fields to share' } )
		);
		expect( onOpenForm ).toHaveBeenCalledWith( 12 );
	} );

	it( 'shows what a re-import changed and what was blocked again', async () => {
		listAssets.mockResolvedValue(
			assetPage( [ asset( { form_id: 12 } ) ] )
		);
		importForm.mockResolvedValue(
			imported( {
				created: false,
				changes: {
					added: [ 'household/phone' ],
					removed: [ 'old_question' ],
					changed: [
						{ path: 'district', what: [ 'choices', 'labels' ] },
					],
					orphaned_policies: [ 'old_question' ],
					reblocked: [ 'household/size' ],
				},
			} )
		);
		const { user } = setup();

		await user.click(
			within( await rowOf( 'Household survey' ) ).getByRole( 'button', {
				name: 'Refresh from Kobo Household survey',
				hidden: true,
			} )
		);

		const result = (
			await notice( 'Refreshed Household survey from Kobo.' )
		).closest( '.qonnect-import-result' );
		expect( result ).toHaveTextContent( '1 new field' );
		expect( result ).toHaveTextContent( 'household/phone' );
		expect( result ).toHaveTextContent( /blocked until you choose/ );
		expect( result ).toHaveTextContent( '1 field removed from the form' );
		expect( result ).toHaveTextContent( 'old_question' );
		expect( result ).toHaveTextContent( 'district: choices, labels' );
		expect( result ).toHaveTextContent( '1 field blocked again' );
		expect( result ).toHaveTextContent( 'household/size' );
	} );

	it( 'says when a re-import changed nothing', async () => {
		listAssets.mockResolvedValue(
			assetPage( [ asset( { form_id: 12 } ) ] )
		);
		importForm.mockResolvedValue( imported( { created: false } ) );
		const { user } = setup();

		await user.click(
			within( await rowOf( 'Household survey' ) ).getByRole( 'button', {
				name: 'Refresh from Kobo Household survey',
				hidden: true,
			} )
		);

		expect(
			await notice( 'No fields changed since the last import.' )
		).toBeInTheDocument();
	} );

	it( 'shows the login warning after an import that needs one', async () => {
		listAssets.mockResolvedValue( assetPage( [ asset() ] ) );
		importForm.mockResolvedValue(
			imported( {
				embed: {
					anonymous_submissions: false,
					account_requires_login: true,
					login_warning: 'login_required',
				},
			} )
		);
		const { user } = setup();

		const row = await rowOf( 'Household survey' );
		await user.click(
			within( row ).getByRole( 'button', {
				name: 'Import Household survey',
				hidden: true,
			} )
		);

		expect( await notice( /Kobo login screen/ ) ).toBeInTheDocument();
		expect( row ).toHaveTextContent( 'Visitors must log in to Kobo' );
	} );

	it( 'names the form in a mapped error', async () => {
		listAssets.mockResolvedValue( assetPage( [ asset() ] ) );
		importForm.mockRejectedValue( {
			code: 'qonnect_form_not_deployed',
			message: 'raw',
			data: { status: 400 },
		} );
		const { user } = setup();

		await user.click(
			within( await rowOf( 'Household survey' ) ).getByRole( 'button', {
				name: 'Import Household survey',
				hidden: true,
			} )
		);

		await waitFor( () =>
			expect(
				screen.getByText( /^Household survey: /, {
					selector: '.components-notice__content',
				} )
			).toHaveTextContent( /deploy/i )
		);
	} );
} );
