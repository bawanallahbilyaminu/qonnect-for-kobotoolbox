/**
 * Screen ids in the URL, and the shell picking the screen from data-page.
 */
import { createElement } from '@wordpress/element';
import { act, render, renderHook, screen } from '@testing-library/react';
import { readId, urlWith, useUrlIds } from './navigation';
import App from './App';
import { listConnections } from './api';

jest.mock( './api' );

const START = '/wp-admin/admin.php?page=qonnect-forms';

beforeEach( () => window.history.replaceState( null, '', START ) );
afterEach( () => jest.resetAllMocks() );

describe( 'URL ids', () => {
	it( 'reads positive integers only', () => {
		window.history.replaceState(
			null,
			'',
			`${ START }&connection=3&form=abc&other=-2`
		);

		expect( readId( 'connection' ) ).toBe( 3 );
		expect( readId( 'form' ) ).toBeNull();
		expect( readId( 'other' ) ).toBeNull();
		expect( readId( 'missing' ) ).toBeNull();
	} );

	it( 'sets and removes arguments and keeps the page', () => {
		window.history.replaceState( null, '', `${ START }&form=12` );

		const url = new URL( urlWith( { connection: 3, form: null } ) );

		expect( url.searchParams.get( 'page' ) ).toBe( 'qonnect-forms' );
		expect( url.searchParams.get( 'connection' ) ).toBe( '3' );
		expect( url.searchParams.has( 'form' ) ).toBe( false );
	} );

	it( 'adds history entries and follows Back', () => {
		const { result } = renderHook( () =>
			useUrlIds( [ 'connection', 'form' ] )
		);

		act( () => result.current[ 1 ]( { connection: 3 } ) );
		act( () => result.current[ 1 ]( { form: 12 } ) );
		expect( result.current[ 0 ] ).toEqual( { connection: 3, form: 12 } );

		act( () => {
			window.history.replaceState( null, '', `${ START }&connection=3` );
			window.dispatchEvent( new window.PopStateEvent( 'popstate' ) );
		} );
		expect( result.current[ 0 ] ).toEqual( { connection: 3, form: null } );
	} );
} );

describe( 'app shell', () => {
	it( 'shows the Forms screen on the Forms page', async () => {
		listConnections.mockResolvedValue( [] );
		render( <App page="forms" /> );

		expect(
			await screen.findByRole( 'heading', { name: 'Kobo forms' } )
		).toBeInTheDocument();
	} );

	it( 'shows Connections otherwise', async () => {
		listConnections.mockResolvedValue( [] );
		render( <App page="connections" /> );

		expect(
			await screen.findByRole( 'heading', { name: 'Kobo connections' } )
		).toBeInTheDocument();
	} );
} );
