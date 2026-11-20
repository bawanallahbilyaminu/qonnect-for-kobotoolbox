/**
 * Privacy page (FR-54): per form, what this site stores, which fields are
 * shared and whether they are public, and which shared fields may contain
 * personal data; "Delete stored data" (nothing is deleted in Kobo); a
 * checklist and where the suggested privacy policy text is.
 */
import {
	createElement,
	useCallback,
	useEffect,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button, ExternalLink, Notice, Spinner } from '@wordpress/components';
import { getPrivacy } from '../api';
import { describeError } from '../errors';
import { warningText } from '../forms/fieldText';
import { timeText } from '../status/statusText';
import DeleteDataDialog from '../shared/DeleteDataDialog';
import { Sections } from '../extend';

export const KOBO_SHARING_HELP_URL =
	'https://support.kobotoolbox.org/project_sharing_settings.html';

/**
 * Where visitors stand for a form, in plain words.
 *
 * @param {Object} form Privacy summary of a form.
 * @return {string} Text.
 */
export function publicText( form ) {
	if ( ! form.published ) {
		return __(
			'Not published: visitors see nothing from this form.',
			'qonnect-for-kobotoolbox'
		);
	}
	if ( ! form.shared_fields.length ) {
		return __(
			'Published, but no field is shared, so visitors see only the number of submissions.',
			'qonnect-for-kobotoolbox'
		);
	}
	return sprintf(
		/* translators: %d: number of fields. */
		_n(
			'Published: anyone can read the %d shared field below, on pages with Qonnect blocks or through this site’s data API.',
			'Published: anyone can read the %d shared fields below, on pages with Qonnect blocks or through this site’s data API.',
			form.shared_fields.length,
			'qonnect-for-kobotoolbox'
		),
		form.shared_fields.length
	);
}

/**
 * Link to the form's field choices.
 *
 * @param {Object} form Privacy summary of a form.
 * @return {string} Admin URL (relative).
 */
export function fieldsUrl( form ) {
	return `admin.php?page=qonnect-forms&connection=${ form.connection_id }&form=${ form.form_id }`;
}

/**
 * @param {Object}                 props
 * @param {Object}                 props.form     Privacy summary.
 * @param {(form: Object) => void} props.onDelete Opens the delete dialog.
 */
function FormPrivacy( { form, onDelete } ) {
	const sensitive = form.shared_fields.filter( ( field ) => field.sensitive );
	const titleId = `qonnect-privacy-form-${ form.form_id }`;
	return (
		<section
			className="qonnect-panel qonnect-privacy-form"
			aria-labelledby={ titleId }
		>
			<h2 id={ titleId }>
				{ form.name }{ ' ' }
				<span
					className={
						form.published && form.shared_fields.length
							? 'qonnect-badge qonnect-badge--warning'
							: 'qonnect-badge'
					}
				>
					{ form.published
						? __( 'Published', 'qonnect-for-kobotoolbox' )
						: __( 'Not published', 'qonnect-for-kobotoolbox' ) }
				</span>
			</h2>
			<p>{ publicText( form ) }</p>
			<p>
				{ sprintf(
					/* translators: 1: number of submissions, 2: date. */
					_n(
						'%1$d submission stored on this site; last sync %2$s.',
						'%1$d submissions stored on this site; last sync %2$s.',
						form.submissions,
						'qonnect-for-kobotoolbox'
					),
					form.submissions,
					timeText(
						form.last_synced_at,
						__( 'never', 'qonnect-for-kobotoolbox' )
					)
				) }
			</p>

			{ sensitive.length > 0 && (
				<Notice status="warning" isDismissible={ false }>
					<p>
						{ sprintf(
							/* translators: %d: number of fields. */
							_n(
								'%d shared field may contain personal data:',
								'%d shared fields may contain personal data:',
								sensitive.length,
								'qonnect-for-kobotoolbox'
							),
							sensitive.length
						) }
					</p>
					<ul>
						{ sensitive.map( ( field ) => (
							<li key={ field.path }>
								<strong>{ field.label }</strong>
								{ ': ' }
								{ field.warnings
									.map( ( code ) => warningText( code ) )
									.join( ' ' ) }
							</li>
						) ) }
					</ul>
				</Notice>
			) }

			<h3>
				{ sprintf(
					/* translators: %d: number of fields. */
					__( 'Shared fields (%d)', 'qonnect-for-kobotoolbox' ),
					form.shared_fields.length
				) }
			</h3>
			{ form.shared_fields.length ? (
				<ul className="qonnect-field-list">
					{ form.shared_fields.map( ( field ) => (
						<li key={ field.path }>
							{ field.label } <code>{ field.path }</code>
							{ field.sensitive && (
								<span className="qonnect-badge qonnect-badge--warning">
									{ __(
										'May contain personal data',
										'qonnect-for-kobotoolbox'
									) }
								</span>
							) }
						</li>
					) ) }
				</ul>
			) : (
				<p>
					{ __(
						'No field is shared. Nothing from this form’s answers is copied to this site.',
						'qonnect-for-kobotoolbox'
					) }
				</p>
			) }

			<h3>{ __( 'Stored on this site', 'qonnect-for-kobotoolbox' ) }</h3>
			<p>
				{ form.stored_fields.length
					? sprintf(
							/* translators: %s: list of field labels. */
							__( 'Answers to: %s.', 'qonnect-for-kobotoolbox' ),
							form.stored_fields
								.map( ( field ) => field.label )
								.join( ', ' )
						)
					: __(
							'No answers yet (the form has not been synced since fields were shared).',
							'qonnect-for-kobotoolbox'
						) }{ ' ' }
				{ __(
					'For each submission also its Kobo ID, submission time and validation status, and its coordinates when a location question is shared. Nothing else from Kobo is stored.',
					'qonnect-for-kobotoolbox'
				) }
			</p>

			<div className="qonnect-modal__actions">
				<Button
					__next40pxDefaultSize
					variant="secondary"
					href={ fieldsUrl( form ) }
				>
					{ __( 'Choose fields', 'qonnect-for-kobotoolbox' ) }
					<span className="screen-reader-text"> { form.name }</span>
				</Button>
				<Button
					__next40pxDefaultSize
					variant="tertiary"
					isDestructive
					disabled={ ! form.submissions }
					onClick={ () => onDelete( form ) }
				>
					{ __( 'Delete stored data', 'qonnect-for-kobotoolbox' ) }
					<span className="screen-reader-text"> { form.name }</span>
				</Button>
			</div>
		</section>
	);
}

export default function PrivacyPage() {
	const [ forms, setForms ] = useState( null );
	const [ loadError, setLoadError ] = useState( null );
	const [ deleting, setDeleting ] = useState( null );
	const [ notice, setNotice ] = useState( null );

	const load = useCallback( async () => {
		try {
			setForms( ( await getPrivacy() ).forms );
			setLoadError( null );
		} catch ( error ) {
			setLoadError( describeError( error ).message );
		}
	}, [] );

	useEffect( () => {
		load();
	}, [ load ] );

	if ( loadError ) {
		return (
			<Notice status="error" isDismissible={ false }>
				{ loadError }
			</Notice>
		);
	}
	if ( ! forms ) {
		return <Spinner />;
	}

	return (
		<div className="qonnect-privacy-page">
			<div className="qonnect-page-header">
				<h1 className="wp-heading-inline">
					{ __( 'Privacy', 'qonnect-for-kobotoolbox' ) }
				</h1>
			</div>
			<p>
				{ __(
					'This page shows, form by form, what this site copied from Kobo and what visitors can see. Only the fields you share are copied; everything else stays in Kobo. Deleting stored data here removes only this site’s copy: nothing is ever deleted in Kobo.',
					'qonnect-for-kobotoolbox'
				) }
			</p>
			<div className="qonnect-notices">
				{ notice && (
					<Notice
						status={ notice.status }
						politeness={
							'error' === notice.status ? 'assertive' : 'polite'
						}
						onRemove={ () => setNotice( null ) }
					>
						{ notice.message }
					</Notice>
				) }
			</div>

			<Sections screen="privacyPage" />

			{ ! forms.length && (
				<p>
					{ __(
						'No forms are registered, so nothing is stored.',
						'qonnect-for-kobotoolbox'
					) }
				</p>
			) }
			{ forms.map( ( form ) => (
				<FormPrivacy
					key={ form.form_id }
					form={ form }
					onDelete={ setDeleting }
				/>
			) ) }

			<section
				className="qonnect-panel"
				aria-labelledby="qonnect-privacy-checklist"
			>
				<h2 id="qonnect-privacy-checklist">
					{ __( 'Before you publish', 'qonnect-for-kobotoolbox' ) }
				</h2>
				<details>
					<summary>
						{ __(
							'Show the checklist',
							'qonnect-for-kobotoolbox'
						) }
					</summary>
					<ul className="qonnect-checklist">
						<li>
							{ __(
								'Is any shared field a name, phone number, address or ID number?',
								'qonnect-for-kobotoolbox'
							) }
						</li>
						<li>
							{ __(
								'Could a free-text answer contain names or other personal details?',
								'qonnect-for-kobotoolbox'
							) }
						</li>
						<li>
							{ __(
								'Could a location point to a person’s home, or identify someone in a small village?',
								'qonnect-for-kobotoolbox'
							) }
						</li>
						<li>
							{ __(
								'Did respondents agree that their answers may be published?',
								'qonnect-for-kobotoolbox'
							) }
						</li>
						<li>
							{ __(
								'Does your privacy policy say what this site stores and shows? WordPress suggests text for it under Settings, Privacy, Policy guide.',
								'qonnect-for-kobotoolbox'
							) }
						</li>
					</ul>
				</details>
				<p>
					{ __(
						'As the site owner you decide what is collected and published (you are the data controller under laws such as the GDPR and Nigeria’s Data Protection Act 2023); Qonnect is software you run.',
						'qonnect-for-kobotoolbox'
					) }
				</p>
				<p>
					<Button
						variant="link"
						href="options-privacy.php?tab=policyguide"
					>
						{ __(
							'Suggested privacy policy text (Policy guide)',
							'qonnect-for-kobotoolbox'
						) }
					</Button>
				</p>
				<p>
					<ExternalLink href={ KOBO_SHARING_HELP_URL }>
						{ __(
							'Kobo’s help on project sharing settings',
							'qonnect-for-kobotoolbox'
						) }
					</ExternalLink>
				</p>
			</section>

			{ deleting && (
				<DeleteDataDialog
					form={ deleting }
					onClose={ () => setDeleting( null ) }
					onDeleted={ async ( response ) => {
						setDeleting( null );
						setNotice( {
							status: 'success',
							message: sprintf(
								/* translators: 1: number of submissions, 2: form name. */
								_n(
									'Deleted %1$d stored submission of %2$s. Nothing was deleted in Kobo.',
									'Deleted %1$d stored submissions of %2$s. Nothing was deleted in Kobo.',
									response.submissions_deleted,
									'qonnect-for-kobotoolbox'
								),
								response.submissions_deleted,
								deleting.name
							),
						} );
						await load();
					} }
				/>
			) }
		</div>
	);
}
