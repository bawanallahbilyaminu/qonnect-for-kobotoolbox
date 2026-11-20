/**
 * "Publish data" on the Field Selector (FR-16): off by default, the wording
 * says shared fields become public, and the switch saves at once.
 */
import { createElement } from '@wordpress/element';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import FieldSelector from './FieldSelector';
import PublishSwitch from './PublishSwitch';
import { getSchema, getSettings, publishForm } from '../api';
import { schema, settings } from './fixtures';

jest.mock( '../api' );

afterEach( () => jest.resetAllMocks() );

const NOTICE = '.components-notice__content';

const toggle = () =>
	screen.getByRole( 'checkbox', {
		name: 'Publish this form’s shared fields on this site',
	} );

describe( 'Publish data (FR-16)', () => {
	it( 'is off for a new form and explains that published fields are public', async () => {
		getSchema.mockResolvedValue( schema() );
		getSettings.mockResolvedValue( settings() );
		render( <FieldSelector formId={ 12 } onBack={ jest.fn() } /> );

		await screen.findByRole( 'heading', { name: 'Publish data' } );
		expect( toggle() ).not.toBeChecked();
		expect(
			screen.getByText( /Once published, every shared field is public/ )
		).toBeInTheDocument();
		expect(
			screen.getByText(
				'Not published: blocks and the data API show nothing from this form.'
			)
		).toBeInTheDocument();
	} );

	it( 'publishes and unpublishes at once', async () => {
		const user = userEvent.setup();
		const onChange = jest.fn();
		publishForm.mockResolvedValueOnce( {
			form_id: 12,
			published: true,
			published_at: '2026-11-11T09:00:00Z',
		} );
		render(
			<PublishSwitch
				formId={ 12 }
				published={ false }
				publishedAt={ null }
				shared={ 2 }
				onChange={ onChange }
			/>
		);

		await user.click( toggle() );

		expect( publishForm ).toHaveBeenCalledWith( 12, true );
		expect(
			await screen.findByText(
				'Published. The shared fields of this form are now public.',
				{ selector: NOTICE }
			)
		).toBeInTheDocument();
		expect( toggle() ).toBeChecked();
		expect(
			screen.getByText( /Published: 2 shared fields are public/ )
		).toBeInTheDocument();
		expect( onChange ).toHaveBeenLastCalledWith( true );

		publishForm.mockResolvedValueOnce( {
			form_id: 12,
			published: false,
			published_at: null,
		} );
		await user.click( toggle() );

		expect( publishForm ).toHaveBeenLastCalledWith( 12, false );
		expect(
			await screen.findByText(
				'Unpublished. Visitors can no longer see this form’s data.',
				{ selector: NOTICE }
			)
		).toBeInTheDocument();
		expect( toggle() ).not.toBeChecked();
	} );

	it( 'keeps the saved state when saving fails', async () => {
		const user = userEvent.setup();
		publishForm.mockRejectedValueOnce( {
			code: 'qonnect_save_failed',
			message: 'x',
		} );
		render(
			<PublishSwitch
				formId={ 12 }
				published={ true }
				publishedAt="2026-11-11T09:00:00Z"
				shared={ 1 }
			/>
		);

		await user.click( toggle() );

		await screen.findByText( /could not be saved|database/i, {
			selector: NOTICE,
		} );
		expect( toggle() ).toBeChecked();
	} );
} );
