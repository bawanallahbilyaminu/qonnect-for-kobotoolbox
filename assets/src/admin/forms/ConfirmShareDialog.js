/**
 * Explicit confirmation before sharing a field with a privacy warning
 * (FR-14). Confirming adds the field to `confirm_sensitive` on save; the
 * server refuses the change without it.
 */
import { createElement } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Modal } from '@wordpress/components';
import { warningText } from './fieldText';

/**
 * @param {Object}     props
 * @param {Object}     props.field     Field from the schema.
 * @param {string}     props.label     Field label in the chosen language.
 * @param {() => void} props.onConfirm Shares the field.
 * @param {() => void} props.onCancel  Keeps it blocked.
 */
export default function ConfirmShareDialog( {
	field,
	label,
	onConfirm,
	onCancel,
} ) {
	return (
		<Modal
			title={ sprintf(
				/* translators: %s: field label. */
				__( 'Share "%s"?', 'qonnect-for-kobotoolbox' ),
				label
			) }
			onRequestClose={ onCancel }
			className="qonnect-modal"
			role="alertdialog"
		>
			<p>
				{ __(
					'This field may contain personal data:',
					'qonnect-for-kobotoolbox'
				) }
			</p>
			<ul className="qonnect-warnings">
				{ field.privacy_warnings.map( ( code ) => (
					<li key={ code }>{ warningText( code ) }</li>
				) ) }
			</ul>
			<p>
				{ __(
					'Shared fields are copied to this site and can be shown to visitors through blocks and shortcodes. Share it only if the people who answered agreed to that.',
					'qonnect-for-kobotoolbox'
				) }
			</p>
			<div className="qonnect-modal__actions">
				<Button
					__next40pxDefaultSize
					variant="primary"
					onClick={ onConfirm }
				>
					{ __( 'Share this field', 'qonnect-for-kobotoolbox' ) }
				</Button>
				<Button
					__next40pxDefaultSize
					variant="tertiary"
					onClick={ onCancel }
				>
					{ __( 'Keep it blocked', 'qonnect-for-kobotoolbox' ) }
				</Button>
			</div>
		</Modal>
	);
}
