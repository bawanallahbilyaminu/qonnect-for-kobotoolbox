/**
 * Per-form display settings (FR-15): labelled choices, only the changed keys
 * sent, mapped errors.
 */
import { createElement } from '@wordpress/element';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import DisplaySettings from './DisplaySettings';
import { saveSettings } from '../api';
import { settings } from './fixtures';

jest.mock( '../api' );

afterEach( () => jest.resetAllMocks() );

function setup( initial = settings() ) {
	const onSaved = jest.fn();
	const user = userEvent.setup();
	render(
		<DisplaySettings
			formId={ 12 }
			initial={ initial }
			onSaved={ onSaved }
		/>
	);
	return { user, onSaved };
}

const save = () =>
	screen.getByRole( 'button', { name: /Save display settings/ } );

describe( 'display settings (FR-15)', () => {
	it( 'labels each choice and shows examples of the formats', () => {
		setup();

		const language = screen.getByLabelText( 'Label language' );
		expect( language ).toHaveValue( '' );
		expect(
			screen.getByRole( 'option', { name: 'Hausa (ha)' } )
		).toBeInTheDocument();
		expect( screen.getByLabelText( 'Date format' ) ).toHaveValue( 'site' );
		expect(
			screen.getByRole( 'option', { name: '31/01/2026' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'option', { name: '1.234,5' } )
		).toBeInTheDocument();
		expect( save() ).toHaveAttribute( 'aria-disabled', 'true' );
	} );

	it( 'sends only the settings that changed', async () => {
		const { user, onSaved } = setup();
		const response = settings( { date_format: 'd/m/Y' } );
		saveSettings.mockResolvedValue( response );

		await user.selectOptions(
			screen.getByLabelText( 'Date format' ),
			'd/m/Y'
		);
		await user.click( save() );

		expect( saveSettings ).toHaveBeenCalledWith( 12, {
			date_format: 'd/m/Y',
		} );
		expect(
			await screen.findByText( 'Display settings saved.', {
				selector: '.components-notice__content',
			} )
		).toBeInTheDocument();
		expect( onSaved ).toHaveBeenCalledWith( response );
		expect( save() ).toHaveAttribute( 'aria-disabled', 'true' );
	} );

	it( 'sends an empty language to go back to the form default', async () => {
		const { user } = setup( settings( { label_language: 'Hausa (ha)' } ) );
		saveSettings.mockResolvedValue( settings() );

		await user.selectOptions(
			screen.getByLabelText( 'Label language' ),
			''
		);
		await user.click( save() );

		expect( saveSettings ).toHaveBeenCalledWith( 12, {
			label_language: '',
		} );
	} );

	it( 'does not call the server with nothing to save', async () => {
		const { user } = setup();

		await user.click( save() );

		expect( saveSettings ).not.toHaveBeenCalled();
	} );

	it( 'shows a mapped error and keeps the choice', async () => {
		const { user } = setup();
		saveSettings.mockRejectedValue( {
			code: 'qonnect_setting_invalid',
			message: 'raw',
			data: { status: 400, setting: 'number_format' },
		} );

		await user.selectOptions(
			screen.getByLabelText( 'Number format' ),
			'plain'
		);
		await user.click( save() );

		expect(
			await screen.findByText( /setting/i, {
				selector: '.components-notice__content',
			} )
		).toBeInTheDocument();
		expect( screen.getByLabelText( 'Number format' ) ).toHaveValue(
			'plain'
		);
	} );

	it( 'FR-51 FR-50: the minimum group size and aggregate only are saved with the rest', async () => {
		const { user } = setup();

		const size = screen.getByLabelText( 'Minimum group size' );
		expect( size ).toHaveValue( 5 );
		expect( size ).toHaveAttribute( 'min', '5' );
		expect( size ).toHaveAttribute( 'max', '100' );
		expect(
			screen.getByText( /5 to 100; 5 by default/ )
		).toBeInTheDocument();
		expect( document.querySelector( '.qonnect-pro-badge' ) ).toBeNull();
		expect(
			screen.queryByText( /\bPro\b|fixed at|licence/ )
		).not.toBeInTheDocument();

		await user.clear( size );
		await user.type( size, '12' );
		await user.click( screen.getByLabelText( 'Aggregate only' ) );
		saveSettings.mockResolvedValue(
			settings( { min_group_size: 12, aggregate_only: true } )
		);
		await user.click( save() );

		expect( saveSettings ).toHaveBeenCalledWith( 12, {
			min_group_size: 12,
			aggregate_only: true,
		} );
	} );

	it( 'FR-30: chooses how often the form syncs, hourly by default', async () => {
		const { user } = setup();

		const every = screen.getByLabelText( 'Sync every' );
		expect( every ).toHaveValue( 'hourly' );
		expect(
			Array.from( every.options ).map( ( option ) => option.textContent )
		).toEqual( [
			'Every 15 minutes',
			'Every 30 minutes',
			'Every hour (default)',
			'Every 6 hours',
			'Every 12 hours',
			'Once a day',
		] );

		await user.selectOptions( every, 'qonnect_6h' );
		saveSettings.mockResolvedValue(
			settings( { sync_interval: 'qonnect_6h' } )
		);
		await user.click( save() );

		expect( saveSettings ).toHaveBeenCalledWith( 12, {
			sync_interval: 'qonnect_6h',
		} );
		expect( every ).toHaveValue( 'qonnect_6h' );
	} );

	it( 'asks before an aggregate-only form shows exact groups, then sends the confirmation', async () => {
		const { user } = setup();
		saveSettings
			.mockRejectedValueOnce( {
				code: 'qonnect_exact_groups_unconfirmed',
				message: 'raw',
				data: { status: 400 },
			} )
			.mockResolvedValueOnce( settings( { aggregate_only: true } ) );

		await user.click( screen.getByLabelText( 'Aggregate only' ) );
		await user.click( save() );
		await user.click(
			await screen.findByRole( 'button', { name: 'Show exact groups' } )
		);

		expect( saveSettings ).toHaveBeenLastCalledWith( 12, {
			aggregate_only: true,
			confirm_exact_groups: true,
		} );
	} );
} );
