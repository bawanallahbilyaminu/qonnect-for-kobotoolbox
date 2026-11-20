/**
 * The Status page's information box: shown until the user dismisses it,
 * which is saved for that user.
 */
import { createElement } from '@wordpress/element';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import ProInfoBox, { BOX_ID } from './ProInfoBox';
import { dismiss, getDismissed } from '../api';

jest.mock( '../api' );

afterEach( () => jest.resetAllMocks() );

describe( 'information box', () => {
	it( 'lists three features and one link, and can be dismissed', async () => {
		getDismissed.mockResolvedValue( { dismissed: [] } );
		dismiss.mockResolvedValue( { dismissed: [ BOX_ID ] } );
		const user = userEvent.setup();
		render( <ProInfoBox /> );

		const box = await screen.findByRole( 'region', {
			name: 'Qonnect Pro',
		} );
		expect( box.querySelectorAll( 'li' ) ).toHaveLength( 3 );
		expect( box ).not.toHaveTextContent( /privacy/i );
		expect( screen.getAllByRole( 'link' ) ).toHaveLength( 1 );

		await user.click( screen.getByRole( 'button', { name: 'Dismiss' } ) );

		expect( dismiss ).toHaveBeenCalledWith( 'info-box' );
		expect(
			screen.queryByRole( 'region', { name: 'Qonnect Pro' } )
		).not.toBeInTheDocument();
	} );

	it( 'stays hidden once the user dismissed it', async () => {
		getDismissed.mockResolvedValue( { dismissed: [ 'info-box' ] } );
		const { container } = render( <ProInfoBox /> );

		await waitFor( () => expect( getDismissed ).toHaveBeenCalled() );
		expect( container ).toBeEmptyDOMElement();
	} );
} );
