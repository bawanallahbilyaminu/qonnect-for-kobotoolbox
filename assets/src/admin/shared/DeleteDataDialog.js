/**
 * Confirms deleting a form's stored data (FR-54). The administrator types
 * the form's name, so the right form is deleted on purpose. Only this
 * site's copy goes; nothing changes in Kobo.
 */
import { createElement, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button, Modal, Notice, TextControl } from '@wordpress/components';
import { deleteStoredData } from '../api';
import { describeError } from '../errors';

/**
 * Whether the typed text names the form (ignoring case and outer spaces).
 *
 * @param {string} typed Typed text.
 * @param {string} name  Form name.
 * @return {boolean} Matches.
 */
export function namesForm( typed, name ) {
	return (
		( typed || '' ).trim().toLocaleLowerCase() ===
		( name || '' ).trim().toLocaleLowerCase()
	);
}

/**
 * @param {Object}                     props
 * @param {Object}                     props.form      Form: form_id, name, submissions.
 * @param {(response: Object) => void} props.onDeleted Called with the API response.
 * @param {() => void}                 props.onClose   Closes the dialog.
 */
export default function DeleteDataDialog( { form, onDeleted, onClose } ) {
	const [ typed, setTyped ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );
	const matches = namesForm( typed, form.name );

	const confirm = async ( event ) => {
		event.preventDefault();
		if ( ! matches || busy ) {
			return;
		}
		setBusy( true );
		setError( null );
		try {
			onDeleted( await deleteStoredData( form.form_id ) );
		} catch ( e ) {
			setError( describeError( e ).message );
			setBusy( false );
		}
	};

	return (
		<Modal
			title={ sprintf(
				/* translators: %s: form name. */
				__(
					'Delete the stored data of %s?',
					'qonnect-for-kobotoolbox'
				),
				form.name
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
				{ 'number' === typeof form.submissions
					? sprintf(
							/* translators: %d: number of submissions. */
							_n(
								'This deletes the %d submission this site copied from Kobo, with its cached pages.',
								'This deletes the %d submissions this site copied from Kobo, with their cached pages.',
								form.submissions,
								'qonnect-for-kobotoolbox'
							),
							form.submissions
						)
					: __(
							'This deletes the submissions this site copied from Kobo, with their cached pages.',
							'qonnect-for-kobotoolbox'
						) }
			</p>
			<p>
				<strong>
					{ __(
						'Nothing is deleted in Kobo.',
						'qonnect-for-kobotoolbox'
					) }
				</strong>{ ' ' }
				{ __(
					'The form, its field choices and its settings stay. The next sync copies the shared fields again; to stop that, unpublish the form or block its fields first.',
					'qonnect-for-kobotoolbox'
				) }
			</p>
			<form onSubmit={ confirm }>
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ sprintf(
						/* translators: %s: form name. */
						__(
							'Type the form’s name to confirm: %s',
							'qonnect-for-kobotoolbox'
						),
						form.name
					) }
					value={ typed }
					onChange={ setTyped }
					autoComplete="off"
				/>
				<div className="qonnect-modal__actions">
					<Button
						__next40pxDefaultSize
						type="submit"
						variant="primary"
						isDestructive
						isBusy={ busy }
						aria-disabled={ ! matches || busy }
					>
						{ __(
							'Delete stored data',
							'qonnect-for-kobotoolbox'
						) }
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
