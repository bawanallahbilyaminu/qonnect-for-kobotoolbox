/**
 * One modal form for adding a connection, renaming one, or replacing its
 * server and token.
 *
 * Token rules: the token lives only in this component's state, is copied
 * into the request and cleared from the field as soon as the form is
 * submitted (whatever the outcome), and is never logged or passed up.
 * Name and server are kept after an error so the admin can fix them.
 */
import { createElement, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Modal, Notice } from '@wordpress/components';
import { speak } from '@wordpress/a11y';
import { NameField, ServerField, TokenField } from './fields';
import { choiceFor, urlFor } from '../servers';
import { describeError } from '../errors';
import { createConnection, renameConnection, replaceCredentials } from '../api';

export const MODES = {
	add: 'add',
	rename: 'rename',
	credentials: 'credentials',
};

const NAME_MAX = 100;

/**
 * Client-side checks before asking the server (which re-checks everything).
 *
 * @param {string} mode          Form mode.
 * @param {Object} values        Values.
 * @param {string} values.name   Connection name.
 * @param {string} values.choice Server radio value.
 * @param {string} values.custom Custom server URL.
 * @param {string} values.token  API token.
 * @return {Object} Error message by field.
 */
function validate( mode, { name, choice, custom, token } ) {
	const errors = {};
	const message = ( code ) => describeError( { code } ).message;
	if ( MODES.credentials !== mode ) {
		if ( '' === name.trim() ) {
			errors.name = message( 'qonnect_name_required' );
		} else if ( name.trim().length > NAME_MAX ) {
			errors.name = message( 'qonnect_name_too_long' );
		}
	}
	if ( MODES.rename !== mode ) {
		if ( 'custom' === choice ) {
			let valid = false;
			try {
				const url = new URL( custom.trim() );
				valid = 'https:' === url.protocol || 'http:' === url.protocol;
			} catch {
				valid = false;
			}
			if ( ! valid ) {
				errors.server = message( 'qonnect_server_url_invalid' );
			}
		}
		if ( '' === token.trim() ) {
			errors.token = message( 'qonnect_token_required' );
		} else if ( /\s/.test( token.trim() ) ) {
			errors.token = message( 'qonnect_token_malformed' );
		}
	}
	return errors;
}

/**
 * @param {Object}                       props
 * @param {string}                       props.mode       One of MODES.
 * @param {Object|null}                  props.connection Connection being changed (rename, credentials).
 * @param {(connection: Object) => void} props.onSaved    Called with the saved connection.
 * @param {() => void}                   props.onClose    Closes the modal.
 */
export default function ConnectionForm( {
	mode,
	connection = null,
	onSaved,
	onClose,
} ) {
	const initialServer = choiceFor(
		connection ? connection.server_url : 'https://kf.kobotoolbox.org'
	);
	const [ name, setName ] = useState( connection ? connection.name : '' );
	const [ choice, setChoice ] = useState( initialServer.choice );
	const [ custom, setCustom ] = useState( initialServer.custom );
	const [ token, setToken ] = useState( '' );
	const [ errors, setErrors ] = useState( {} );
	const [ busy, setBusy ] = useState( false );

	const titles = {
		[ MODES.add ]: __( 'Add a Kobo connection', 'qonnect-for-kobotoolbox' ),
		[ MODES.rename ]: sprintf(
			/* translators: %s: connection name. */
			__( 'Rename %s', 'qonnect-for-kobotoolbox' ),
			connection ? connection.name : ''
		),
		[ MODES.credentials ]: sprintf(
			/* translators: %s: connection name. */
			__( 'Replace credentials for %s', 'qonnect-for-kobotoolbox' ),
			connection ? connection.name : ''
		),
	};
	const submitLabels = {
		[ MODES.add ]: __( 'Connect and save', 'qonnect-for-kobotoolbox' ),
		[ MODES.rename ]: __( 'Save name', 'qonnect-for-kobotoolbox' ),
		[ MODES.credentials ]: __(
			'Check and save',
			'qonnect-for-kobotoolbox'
		),
	};

	const submit = async ( event ) => {
		event.preventDefault();
		if ( busy ) {
			return;
		}
		// Take the token out of state straight away: it now exists only in
		// this function call, for the one request below.
		const submittedToken = token;
		setToken( '' );

		const found = validate( mode, {
			name,
			choice,
			custom,
			token: submittedToken,
		} );
		if ( Object.keys( found ).length > 0 ) {
			setErrors( found );
			speak(
				__( 'Some fields need attention.', 'qonnect-for-kobotoolbox' ),
				'assertive'
			);
			return;
		}

		setErrors( {} );
		setBusy( true );
		try {
			const serverUrl = urlFor( choice, custom );
			let saved;
			if ( MODES.add === mode ) {
				saved = await createConnection( {
					name: name.trim(),
					serverUrl,
					token: submittedToken,
				} );
			} else if ( MODES.rename === mode ) {
				saved = await renameConnection( connection.id, name.trim() );
			} else {
				saved = await replaceCredentials( connection.id, {
					serverUrl,
					token: submittedToken,
				} );
			}
			onSaved( saved );
		} catch ( error ) {
			const described = describeError( error );
			setErrors(
				described.field
					? { [ described.field ]: described.message }
					: { general: described.message }
			);
			speak( described.message, 'assertive' );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Modal
			title={ titles[ mode ] }
			onRequestClose={ busy ? () => {} : onClose }
			className="qonnect-modal"
		>
			<form onSubmit={ submit } noValidate>
				{ errors.general && (
					<Notice
						status="error"
						isDismissible={ false }
						spokenMessage={ null }
					>
						{ errors.general }
					</Notice>
				) }
				{ MODES.credentials !== mode && (
					<NameField
						value={ name }
						onChange={ setName }
						error={ errors.name || null }
					/>
				) }
				{ MODES.rename !== mode && (
					<ServerField
						choice={ choice }
						custom={ custom }
						onChoiceChange={ setChoice }
						onCustomChange={ setCustom }
						error={ errors.server || null }
					/>
				) }
				{ MODES.rename !== mode && (
					<TokenField
						value={ token }
						onChange={ setToken }
						error={ errors.token || null }
					/>
				) }
				<div className="qonnect-modal__actions">
					<Button
						__next40pxDefaultSize
						variant="primary"
						type="submit"
						isBusy={ busy }
						aria-disabled={ busy }
					>
						{ busy && MODES.rename !== mode
							? __(
									'Checking with Kobo…',
									'qonnect-for-kobotoolbox'
								)
							: submitLabels[ mode ] }
					</Button>
					<Button
						__next40pxDefaultSize
						variant="tertiary"
						onClick={ onClose }
						disabled={ busy }
					>
						{ __( 'Cancel', 'qonnect-for-kobotoolbox' ) }
					</Button>
				</div>
			</form>
		</Modal>
	);
}
