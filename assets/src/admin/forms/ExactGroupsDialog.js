/**
 * Confirmation before an aggregate-only form shows exact small groups (its
 * minimum group size off). The server refuses it without
 * `confirm_exact_groups`.
 */
import { createElement } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Modal } from '@wordpress/components';

/**
 * The warning shown wherever the minimum group size is off.
 */
export const EXACT_GROUPS_WARNING = __(
	'Exact groups are shown; small groups may identify people.',
	'qonnect-for-kobotoolbox'
);

/**
 * @param {Object}     props
 * @param {string}     props.formName       Form name.
 * @param {string}     [props.confirmLabel] Label of the confirming button.
 * @param {() => void} props.onConfirm      Goes ahead.
 * @param {() => void} props.onCancel       Changes nothing.
 */
export default function ExactGroupsDialog( {
	formName,
	confirmLabel,
	onConfirm,
	onCancel,
} ) {
	return (
		<Modal
			title={ __(
				'Show exact small groups?',
				'qonnect-for-kobotoolbox'
			) }
			onRequestClose={ onCancel }
			className="qonnect-modal"
			role="alertdialog"
		>
			<p>
				{ sprintf(
					/* translators: %s: form name. */
					__(
						'“%s” shares only summary counts. With its minimum group size off, filtered counts will show exact small groups, even a group of one person, which can identify people.',
						'qonnect-for-kobotoolbox'
					),
					formName
				) }
			</p>
			<div className="qonnect-modal__actions">
				<Button
					__next40pxDefaultSize
					variant="primary"
					isDestructive
					onClick={ onConfirm }
				>
					{ confirmLabel ||
						__( 'Show exact groups', 'qonnect-for-kobotoolbox' ) }
				</Button>
				<Button
					__next40pxDefaultSize
					variant="tertiary"
					onClick={ onCancel }
				>
					{ __(
						'Keep the minimum group size',
						'qonnect-for-kobotoolbox'
					) }
				</Button>
			</div>
		</Modal>
	);
}
