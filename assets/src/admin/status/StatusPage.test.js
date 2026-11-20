/**
 * Status page (FR-71, R7) and the debug log (NFR-12).
 */
import { createElement } from '@wordpress/element';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import StatusPage, { groupByConnection, systemReport } from './StatusPage';
import { cronCommand, cronStale, reasonText } from './statusText';
import {
	clearLog,
	deleteStoredData,
	getLog,
	getStatus,
	listConnections,
	setLogEnabled,
	syncNow,
} from '../api';

jest.mock( '../api' );

const NOTICE = '.components-notice__content';

function status( overrides = {} ) {
	return {
		cron: {
			wp_cron_disabled: false,
			alternate_wp_cron: false,
			watchdog_checked_at: '2026-11-11T13:00:00Z',
			next_watchdog: '2026-11-11T14:00:00Z',
			last_watchdog: null,
			cron_url: 'https://site.test/wp-cron.php',
			now: '2026-11-11T13:30:00Z',
			...( overrides.cron || {} ),
		},
		environment: {
			php: '8.2.0',
			wordpress: '6.8',
			plugin: '0.1.0',
			sodium: true,
			debug_log: false,
		},
		rate_limit: {
			client_address: 'remote_addr',
			trusted_proxies: 0,
			invalid_trusted_proxies: 0,
			limit_per_minute: 60,
			...( overrides.rate_limit || {} ),
		},
		forms: overrides.forms || [
			{
				form_id: 5,
				name: 'Water points',
				connection_id: 1,
				published: true,
				sync_status: 'error',
				running: false,
				failures: 3,
				last_error: {
					reason: 'server_error',
					http_status: 500,
					retry_after: null,
					at: '2026-11-11T12:00:00Z',
				},
				last_synced_at: '2026-11-10T12:00:00Z',
				next_run: '2026-11-11T14:00:00Z',
				interval: 'hourly',
				reconciled_at: null,
				sweep_in_progress: false,
				submissions: 7,
			},
		],
	};
}

const CONNECTIONS = [
	{ id: 1, name: 'Sandbox', status: 'active' },
	{ id: 2, name: 'Empty', status: 'active' },
];

function log( overrides = {} ) {
	return { enabled: false, count: 0, max: 1000, entries: [], ...overrides };
}

async function setup( statusBody = status(), logBody = log() ) {
	getStatus.mockResolvedValue( statusBody );
	listConnections.mockResolvedValue( CONNECTIONS );
	getLog.mockResolvedValue( logBody );
	const user = userEvent.setup();
	render( <StatusPage /> );
	await screen.findByRole( 'heading', { name: 'Status', level: 1 } );
	return user;
}

afterEach( () => jest.resetAllMocks() );

describe( 'Status page', () => {
	it( 'shows each form under its connection with the last problem in plain words', async () => {
		await setup();

		expect(
			screen.getByRole( 'heading', { name: 'Sandbox' } )
		).toBeInTheDocument();
		expect(
			screen.queryByRole( 'heading', { name: 'Empty' } )
		).not.toBeInTheDocument();
		const row = screen.getByRole( 'row', { name: /Water points/ } );
		expect( row ).toHaveTextContent( 'Yes' );
		expect( row ).toHaveTextContent( '3' );
		expect( row ).toHaveTextContent(
			'The Kobo server reported an error. The next run tries again.'
		);
		expect( row ).toHaveTextContent(
			'Stopped after repeated failures. Sync now to try again.'
		);
		expect(
			screen.getByText( 'Visitors are counted by their IP address.', {
				exact: false,
			} )
		).toBeInTheDocument();
		expect( screen.getByText( 'PHP 8.2.0' ) ).toBeInTheDocument();
	} );

	it( 'gives the exact server cron line when WP-Cron is turned off', async () => {
		await setup( status( { cron: { wp_cron_disabled: true } } ) );

		expect(
			screen.getByText(
				'*/5 * * * * curl -fsS "https://site.test/wp-cron.php?doing_wp_cron" > /dev/null 2>&1'
			)
		).toBeInTheDocument();
		expect(
			screen.getByText(
				/WP-Cron is turned off on this site \(DISABLE_WP_CRON\)/,
				{ selector: `${ NOTICE } p` }
			)
		).toBeInTheDocument();
	} );

	it( 'warns when WP-Cron has not run for hours, and about bad proxy entries', async () => {
		await setup(
			status( {
				cron: { watchdog_checked_at: '2026-11-11T09:00:00Z' },
				rate_limit: {
					client_address: 'x_forwarded_for_via_trusted_proxies',
					trusted_proxies: 2,
					invalid_trusted_proxies: 1,
				},
			} )
		);

		expect(
			screen.getByText( /WP-Cron has not run for over two hours/, {
				selector: NOTICE,
			} )
		).toBeInTheDocument();
		expect(
			screen.getByText( /forwarded by 2 trusted proxy ranges/ )
		).toBeInTheDocument();
		expect(
			screen.getByText(
				/1 entry in QONNECT_TRUSTED_PROXIES is not a valid/,
				{ selector: NOTICE }
			)
		).toBeInTheDocument();
	} );

	it( 'starts a sync and refreshes', async () => {
		const user = await setup();
		syncNow.mockResolvedValue( { queued: true } );

		await user.click(
			screen.getByRole( 'button', { name: 'Sync now Water points' } )
		);

		expect( syncNow ).toHaveBeenCalledWith( 5 );
		expect(
			await screen.findByText( /Sync of Water points started/, {
				selector: NOTICE,
			} )
		).toBeInTheDocument();
		await waitFor( () => expect( getStatus ).toHaveBeenCalledTimes( 2 ) );
	} );

	it( 'deletes stored data only after the form name is typed', async () => {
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
		expect( dialog ).toHaveTextContent( 'Nothing is deleted in Kobo.' );
		const confirm = within( dialog ).getByRole( 'button', {
			name: 'Delete stored data',
		} );
		expect( confirm ).toHaveAttribute( 'aria-disabled', 'true' );
		await user.click( confirm );
		expect( deleteStoredData ).not.toHaveBeenCalled();

		await user.type(
			within( dialog ).getByLabelText(
				/Type the form’s name to confirm/
			),
			'water points'
		);
		expect( confirm ).toHaveAttribute( 'aria-disabled', 'false' );
		await user.click( confirm );

		expect( deleteStoredData ).toHaveBeenCalledWith( 5 );
		expect(
			await screen.findByText(
				'Deleted 7 stored submissions of Water points. Nothing was deleted in Kobo.',
				{ selector: NOTICE }
			)
		).toBeInTheDocument();
	} );

	it( 'turns the debug log on, shows entries and clears it', async () => {
		const user = await setup();
		setLogEnabled.mockResolvedValue(
			log( {
				enabled: true,
				count: 1,
				entries: [
					{
						id: 1,
						level: 'warning',
						context: 'sync',
						message: 'Form 5 sync stopped (server_error).',
						form_id: 5,
						created_at: '2026-11-11T12:00:00Z',
					},
				],
			} )
		);
		clearLog.mockResolvedValue( log( { enabled: true, cleared: 1 } ) );

		const toggle = await screen.findByRole( 'checkbox', {
			name: 'Record sync events and errors',
		} );
		expect( toggle ).not.toBeChecked();
		await user.click( toggle );

		expect( setLogEnabled ).toHaveBeenCalledWith( true );
		expect(
			await screen.findByText( 'Form 5 sync stopped (server_error).' )
		).toBeInTheDocument();
		expect( toggle ).toBeChecked();

		await user.click( screen.getByRole( 'button', { name: 'Clear log' } ) );
		expect( clearLog ).toHaveBeenCalled();
		expect(
			await screen.findByText( 'The debug log is empty.', {
				selector: NOTICE,
			} )
		).toBeInTheDocument();
		expect( screen.getByText( 'No entries.' ) ).toBeInTheDocument();
	} );
} );

describe( 'status helpers', () => {
	it( 'puts reasons in plain words', () => {
		expect( reasonText( 'auth' ) ).toMatch(
			/did not accept the saved token/
		);
		expect( reasonText( 'interrupted' ) ).toMatch(
			/stopped before it finished/
		);
		expect( reasonText( 'something_new' ) ).toBe(
			'The sync failed (something_new).'
		);
		expect( reasonText( null ) ).toBe( 'None' );
	} );

	it( 'builds the cron line and spots a stalled WP-Cron', () => {
		expect( cronCommand( 'https://a.test/wp-cron.php' ) ).toBe(
			'*/5 * * * * curl -fsS "https://a.test/wp-cron.php?doing_wp_cron" > /dev/null 2>&1'
		);
		expect( cronStale( null, '2026-11-11T13:00:00Z' ) ).toBe( true );
		expect(
			cronStale( '2026-11-11T12:30:00Z', '2026-11-11T13:00:00Z' )
		).toBe( false );
		expect(
			cronStale( '2026-11-11T10:00:00Z', '2026-11-11T13:00:00Z' )
		).toBe( true );
	} );

	it( 'groups forms by connection and writes a report without answers or tokens', () => {
		const body = status();
		expect(
			groupByConnection( CONNECTIONS, body.forms ).map(
				( g ) => g.connection.name
			)
		).toEqual( [ 'Sandbox' ] );
		const report = systemReport( body, CONNECTIONS );
		expect( report ).toContain( 'Plugin 0.1.0, WordPress 6.8, PHP 8.2.0' );
		expect( report ).toContain(
			'Form 5 (connection 1): error, published yes, 7 stored, failures 3, last error server_error'
		);
		expect( report ).not.toMatch( /token/i );
	} );
} );
