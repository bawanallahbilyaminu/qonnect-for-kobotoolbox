/**
 * Confirms deleting a connection (FR-05: its registered forms and field
 * settings go with it; nothing changes in Kobo).
 */
import { createElement, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Modal, Notice } from '@wordpress/components';
import { deleteConnection } from '../api';
import { describeError } from '../errors';

/**
 * @param {Object}                     props
 * @param {Object}                     props.connection Connection to delete.
 * @param {(response: Object) => void} props.onDeleted  Called with the API response.
 * @param {() => void}                 props.onClose    Closes the dialog.
 */
export default function DeleteConnectionDialog( {
	connection,
	onDeleted,
	onClose,
} ) {
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );

	const confirm = async () => {
		setBusy( true );
		setError( null );
		try {
			onDeleted( await deleteConnection( connection.id ) );
		} catch ( e ) {
			setError( describeError( e ).message );
			setBusy( false );
		}
	};

	return (
		<Modal
			title={ sprintf(
				/* translators: %s: connection name. */
				__( 'Delete %s?', 'qonnect-for-kobotoolbox' ),
				connection.name
			) }
			onRequestClose={ busy ? () => {} : onClose }
			className="qonnect-modal"
			role="alertdialog"
		>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			<p>
				{ __(
					'This deletes the connection from this site, together with its registered forms and their field settings. Synced data for those forms will no longer be shown. Nothing is deleted in Kobo.',
					'qonnect-for-kobotoolbox'
				) }
			</p>
			<div className="qonnect-modal__actions">
				<Button
					__next40pxDefaultSize
					variant="primary"
					isDestructive
					isBusy={ busy }
					aria-disabled={ busy }
					onClick={ busy ? undefined : confirm }
				>
					{ __( 'Delete connection', 'qonnect-for-kobotoolbox' ) }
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
		</Modal>
	);
}
