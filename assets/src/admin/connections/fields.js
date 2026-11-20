/**
 * Labelled inputs for the connection forms. Errors are shown under their
 * field (via TextControl's help text, which is tied to the input with
 * aria-describedby) and the input is marked aria-invalid.
 */
import { createElement, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button, RadioControl, TextControl } from '@wordpress/components';
import { serverOptions } from '../servers';

/**
 * Connection name.
 *
 * @param {Object}                  props
 * @param {string}                  props.value    Value.
 * @param {(value: string) => void} props.onChange Change handler.
 * @param {string|null}             props.error    Error message.
 */
export function NameField( { value, onChange, error } ) {
	return (
		<TextControl
			__next40pxDefaultSize
			__nextHasNoMarginBottom
			className={ error ? 'qonnect-field has-error' : 'qonnect-field' }
			label={ __( 'Name', 'qonnect-for-kobotoolbox' ) }
			value={ value }
			onChange={ onChange }
			maxLength={ 100 }
			aria-invalid={ error ? 'true' : 'false' }
			help={
				error ||
				__(
					'For your reference, for example "Field survey account".',
					'qonnect-for-kobotoolbox'
				)
			}
		/>
	);
}

/**
 * Kobo server: Global, EU or a custom URL.
 *
 * @param {Object}                  props
 * @param {string}                  props.choice         Radio value.
 * @param {string}                  props.custom         Custom URL.
 * @param {(value: string) => void} props.onChoiceChange Choice handler.
 * @param {(value: string) => void} props.onCustomChange Custom URL handler.
 * @param {string|null}             props.error          Error message.
 */
export function ServerField( {
	choice,
	custom,
	onChoiceChange,
	onCustomChange,
	error,
} ) {
	return (
		<div className={ error ? 'qonnect-field has-error' : 'qonnect-field' }>
			<RadioControl
				label={ __( 'Kobo server', 'qonnect-for-kobotoolbox' ) }
				selected={ choice }
				options={ serverOptions() }
				onChange={ onChoiceChange }
				help={ 'custom' === choice ? undefined : error || undefined }
			/>
			{ 'custom' === choice && (
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					type="url"
					label={ __( 'Server address', 'qonnect-for-kobotoolbox' ) }
					value={ custom }
					onChange={ onCustomChange }
					placeholder="https://kobo.example.org"
					aria-invalid={ error ? 'true' : 'false' }
					help={
						error ||
						__(
							'The address you open Kobo at, starting with https://.',
							'qonnect-for-kobotoolbox'
						)
					}
				/>
			) }
		</div>
	);
}

/**
 * Attributes that keep browsers and password managers away from the token
 * input. Exported for the tests.
 */
export const TOKEN_INPUT_ATTRIBUTES = {
	name: 'qonnect_kobo_api_key',
	autoComplete: 'new-password',
	'data-1p-ignore': '',
	'data-lpignore': 'true',
	'data-bwignore': 'true',
	'data-form-type': 'other',
};

/**
 * API token: a password input that is never pre-filled and does not ask the
 * browser to remember it. The value lives only in the form that owns it.
 *
 * Password managers must not offer saved site logins here: one wrong click
 * would send a website password to Kobo as a token. "new-password" stops
 * browsers autofilling a saved login, the data-* attributes are the opt-outs
 * of 1Password, LastPass, Bitwarden and Dashlane, and the name and id avoid
 * the words ("password", "pass", "login") that their heuristics look for.
 *
 * @param {Object}                  props
 * @param {string}                  props.value    Value.
 * @param {(value: string) => void} props.onChange Change handler.
 * @param {string|null}             props.error    Error message.
 */
export function TokenField( { value, onChange, error } ) {
	const [ showHelp, setShowHelp ] = useState( false );
	return (
		<div className={ error ? 'qonnect-field has-error' : 'qonnect-field' }>
			<TextControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				type="password"
				{ ...TOKEN_INPUT_ATTRIBUTES }
				spellCheck={ false }
				label={ __( 'API token', 'qonnect-for-kobotoolbox' ) }
				value={ value }
				onChange={ onChange }
				aria-invalid={ error ? 'true' : 'false' }
				help={
					error ||
					__(
						'Stored encrypted. It is never shown again after saving.',
						'qonnect-for-kobotoolbox'
					)
				}
			/>
			<Button
				variant="link"
				aria-expanded={ showHelp }
				onClick={ () => setShowHelp( ! showHelp ) }
			>
				{ __( 'Where do I find this?', 'qonnect-for-kobotoolbox' ) }
			</Button>
			{ showHelp && (
				<p className="qonnect-help">
					{ __(
						'In Kobo, open Account Settings, then Security, and copy your API key.',
						'qonnect-for-kobotoolbox'
					) }
				</p>
			) }
		</div>
	);
}
