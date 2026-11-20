/**
 * Field Selector (FR-12–FR-15): choose which fields of an imported
 * form are shared. Every field starts blocked; sharing a field with a privacy
 * warning needs an explicit confirmation; saving sends only what changed.
 *
 * Extension points (extend.js): `sections.fieldSelectorSide` under the
 * sharing summary, with `unshared`, `busy`, `language`,
 * `confirmationRequired` and `onShare( paths )` (shares those fields in
 * the draft); and
 * `sections.formScreen` after the display settings, with `formId`,
 * `connectionId` and `schema`.
 */
import { createElement, useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	Button,
	CheckboxControl,
	Notice,
	SelectControl,
	Spinner,
} from '@wordpress/components';
import { getSchema, getSettings, savePolicies } from '../api';
import { describeError } from '../errors';
import ConfirmShareDialog from './ConfirmShareDialog';
import DisplaySettings from './DisplaySettings';
import { fieldLabel, formatDateTime, languageName } from './format';
import { typeName, warningText } from './fieldText';
import LoginWarning, { WARNING_NONE } from './LoginWarning';
import PublishSwitch from './PublishSwitch';
import { Sections } from '../extend';
import {
	ALLOWED,
	BLOCKED,
	changesToSave,
	groupFields,
	policiesOf,
	summarise,
	valueFields,
} from './policies';

/**
 * Live counts, announced politely as they change.
 *
 * @param {Object} props
 * @param {Object} props.counts summarise() result.
 */
function Summary( { counts } ) {
	return (
		<div className="qonnect-summary" aria-live="polite" aria-atomic="true">
			<p>
				<strong>
					{ sprintf(
						/* translators: 1: shared fields, 2: all fields. */
						__(
							'%1$d of %2$d fields shared',
							'qonnect-for-kobotoolbox'
						),
						counts.shared,
						counts.fields
					) }
				</strong>
			</p>
			<ul>
				<li>
					{ sprintf(
						/* translators: %d: number of fields. */
						_n(
							'%d blocked',
							'%d blocked',
							counts.blocked,
							'qonnect-for-kobotoolbox'
						),
						counts.blocked
					) }
				</li>
				<li
					className={
						counts.sensitiveShared ? 'qonnect-warning-text' : ''
					}
				>
					{ sprintf(
						/* translators: %d: number of fields. */
						_n(
							'%d shared field may contain personal data',
							'%d shared fields may contain personal data',
							counts.sensitiveShared,
							'qonnect-for-kobotoolbox'
						),
						counts.sensitiveShared
					) }
				</li>
			</ul>
		</div>
	);
}

/**
 * One field: a "share" checkbox labelled with the question, its path and
 * type, and any privacy warnings.
 *
 * @param {Object}                     props
 * @param {Object}                     props.field    Schema field.
 * @param {string}                     props.label    Label in the chosen language.
 * @param {boolean}                    props.shared   Draft policy is allowed.
 * @param {boolean}                    props.changed  Differs from the saved policy.
 * @param {(checked: boolean) => void} props.onChange Toggles sharing.
 */
function FieldRow( { field, label, shared, changed, onChange } ) {
	const warnings = field.privacy_warnings || [];
	return (
		<li
			className={ [
				'qonnect-field-row',
				warnings.length ? 'is-sensitive' : '',
				changed ? 'is-changed' : '',
			]
				.filter( Boolean )
				.join( ' ' ) }
		>
			<CheckboxControl
				__nextHasNoMarginBottom
				label={ label }
				checked={ shared }
				onChange={ onChange }
				help={ `${ field.path } · ${ typeName( field.type ) }${
					changed
						? ` · ${ __( 'not saved', 'qonnect-for-kobotoolbox' ) }`
						: ''
				}` }
			/>
			{ warnings.length > 0 && (
				<ul
					className="qonnect-warnings"
					aria-label={ sprintf(
						/* translators: %s: field label. */
						__(
							'Privacy warnings for %s',
							'qonnect-for-kobotoolbox'
						),
						label
					) }
				>
					{ warnings.map( ( code ) => (
						<li key={ code }>{ warningText( code ) }</li>
					) ) }
				</ul>
			) }
		</li>
	);
}

/**
 * Policies kept for fields no longer in the form.
 *
 * @param {Object}   props
 * @param {Object[]} props.orphans orphaned_policies from the server.
 */
function OrphanedPolicies( { orphans } ) {
	if ( ! orphans.length ) {
		return null;
	}
	return (
		<section
			className="qonnect-panel qonnect-orphans"
			aria-labelledby="qonnect-orphans-title"
		>
			<h2 id="qonnect-orphans-title">
				{ __(
					'Fields no longer in the form',
					'qonnect-for-kobotoolbox'
				) }
			</h2>
			<p className="qonnect-help">
				{ __(
					'These fields were removed in Kobo. Their settings are kept in case they come back, but they are never shared while they are missing.',
					'qonnect-for-kobotoolbox'
				) }
			</p>
			<ul>
				{ orphans.map( ( orphan ) => (
					<li key={ orphan.path }>
						<code>{ orphan.path }</code>
						{ ' · ' }
						{ ALLOWED === orphan.policy
							? __(
									'was shared before it was removed',
									'qonnect-for-kobotoolbox'
								)
							: __( 'was blocked', 'qonnect-for-kobotoolbox' ) }
						{ ' · ' }
						{ sprintf(
							/* translators: %s: date. */
							__( 'missing since %s', 'qonnect-for-kobotoolbox' ),
							formatDateTime(
								orphan.orphaned_at,
								__( 'unknown', 'qonnect-for-kobotoolbox' )
							)
						) }
					</li>
				) ) }
			</ul>
		</section>
	);
}

/**
 * @param {Object}     props
 * @param {number}     props.formId Imported form id.
 * @param {() => void} props.onBack Returns to the forms list.
 */
export default function FieldSelector( { formId, onBack } ) {
	const [ schema, setSchema ] = useState( null );
	const [ settings, setSettings ] = useState( null );
	const [ loadError, setLoadError ] = useState( null );
	const [ saved, setSaved ] = useState( {} );
	const [ draft, setDraft ] = useState( {} );
	const [ orphans, setOrphans ] = useState( [] );
	const [ language, setLanguage ] = useState( null );
	const [ confirming, setConfirming ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ notice, setNotice ] = useState( null );
	const heading = useRef();

	useEffect( () => {
		let current = true;
		setSchema( null );
		setLoadError( null );
		Promise.all( [ getSchema( formId ), getSettings( formId ) ] )
			.then( ( [ schemaResponse, settingsResponse ] ) => {
				if ( ! current ) {
					return;
				}
				const policies = policiesOf( schemaResponse.fields );
				setSchema( schemaResponse );
				setSettings( settingsResponse );
				setSaved( policies );
				setDraft( policies );
				setOrphans( schemaResponse.orphaned_policies || [] );
				setLanguage(
					settingsResponse.settings.label_language ||
						schemaResponse.languages[ 0 ] ||
						null
				);
			} )
			.catch( ( error ) => {
				if ( current ) {
					setLoadError( describeError( error ).message );
				}
			} );
		return () => {
			current = false;
		};
	}, [ formId ] );

	// Move focus to the screen's heading when it opens (keyboard and screen
	// reader users land on the new screen, not on the old button).
	useEffect( () => {
		if ( schema && heading.current ) {
			heading.current.focus();
		}
	}, [ schema ] );

	const fields = schema ? schema.fields : [];
	const { policies, confirmSensitive } = changesToSave(
		fields,
		saved,
		draft
	);
	const changeCount = Object.keys( policies ).length;

	// Warn before leaving with unsaved choices.
	useEffect( () => {
		if ( ! changeCount ) {
			return undefined;
		}
		const onLeave = ( event ) => {
			event.preventDefault();
			event.returnValue = '';
		};
		window.addEventListener( 'beforeunload', onLeave );
		return () => window.removeEventListener( 'beforeunload', onLeave );
	}, [ changeCount ] );

	const setPolicy = ( path, policy ) =>
		setDraft( ( current ) => ( { ...current, [ path ]: policy } ) );

	// Whether sharing a sensitive field needs its own confirmation (the
	// server's privacy rules); its warning shows either way.
	const confirmationRequired =
		! schema || false !== schema.confirmation_required;
	const unshared = valueFields( fields ).filter(
		( field ) => ALLOWED !== draft[ field.path ]
	);
	const shareFields = ( paths ) =>
		setDraft( ( current ) => {
			const next = { ...current };
			paths.forEach( ( path ) => {
				next[ path ] = ALLOWED;
			} );
			return next;
		} );

	const toggle = ( field ) => ( checked ) => {
		if ( ! checked ) {
			setPolicy( field.path, BLOCKED );
			return;
		}
		// Sharing a sensitive field that is not already shared needs a
		// confirmation; re-ticking a saved choice does not.
		if (
			confirmationRequired &&
			field.needs_confirmation &&
			ALLOWED !== saved[ field.path ]
		) {
			setConfirming( field );
			return;
		}
		setPolicy( field.path, ALLOWED );
	};

	const save = async () => {
		if ( ! changeCount || busy ) {
			return;
		}
		setBusy( true );
		setNotice( null );
		try {
			const response = await savePolicies(
				formId,
				policies,
				confirmSensitive
			);
			const next = { ...saved, ...response.policies };
			setSaved( next );
			setDraft( next );
			setOrphans( response.orphaned_policies || [] );
			setNotice( {
				status: 'success',
				message: sprintf(
					/* translators: 1: shared fields, 2: all fields. */
					__(
						'Saved. %1$d of %2$d fields are shared.',
						'qonnect-for-kobotoolbox'
					),
					response.summary.shared,
					response.summary.fields
				),
			} );
		} catch ( error ) {
			setNotice( {
				status: 'error',
				message: describeError( error ).message,
			} );
		} finally {
			setBusy( false );
		}
	};

	if ( loadError ) {
		return (
			<div className="qonnect-field-selector">
				<BackButton onBack={ onBack } />
				<Notice status="error" isDismissible={ false }>
					{ loadError }
				</Notice>
			</div>
		);
	}
	if ( ! schema || ! settings ) {
		return <Spinner />;
	}

	const groups = groupFields( fields );
	const counts = summarise( fields, draft );
	const embedWarning = schema.embed
		? schema.embed.login_warning
		: WARNING_NONE;

	return (
		<div className="qonnect-field-selector">
			<BackButton onBack={ onBack } />
			<div className="qonnect-page-header">
				<h1
					className="wp-heading-inline"
					tabIndex={ -1 }
					ref={ heading }
				>
					{ sprintf(
						/* translators: %s: form name. */
						__( 'Choose fields: %s', 'qonnect-for-kobotoolbox' ),
						schema.name
					) }
				</h1>
			</div>
			<p>
				{ __(
					'Only the fields you share are copied to this site. Everything else stays in Kobo. New fields start blocked.',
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
				{ WARNING_NONE !== embedWarning && (
					<Notice status="warning" isDismissible={ false }>
						<LoginWarning warning={ embedWarning } />
					</Notice>
				) }
			</div>

			<div className="qonnect-selector-layout">
				<div className="qonnect-selector-fields">
					{ schema.languages.length > 1 && (
						<SelectControl
							__next40pxDefaultSize
							__nextHasNoMarginBottom
							className="qonnect-language"
							label={ __(
								'Show labels in',
								'qonnect-for-kobotoolbox'
							) }
							value={ language || '' }
							options={ schema.languages.map( ( lang ) => ( {
								label: languageName( lang ),
								value: lang,
							} ) ) }
							onChange={ setLanguage }
						/>
					) }
					{ ! groups.length && (
						<p>
							{ __(
								'This form has no questions that store answers.',
								'qonnect-for-kobotoolbox'
							) }
						</p>
					) }
					{ groups.map( ( group ) => (
						<fieldset
							key={ group.path || '__top' }
							className="qonnect-group"
						>
							<legend>
								{ null === group.path
									? __(
											'Questions',
											'qonnect-for-kobotoolbox'
										)
									: group.path.split( '/' ).join( ' › ' ) }
								{ group.repeat && (
									<span className="qonnect-badge">
										{ __(
											'Repeat group',
											'qonnect-for-kobotoolbox'
										) }
									</span>
								) }
							</legend>
							<ul>
								{ group.fields.map( ( field ) => (
									<FieldRow
										key={ field.path }
										field={ field }
										label={ fieldLabel( field, language ) }
										shared={
											ALLOWED === draft[ field.path ]
										}
										changed={
											draft[ field.path ] !==
											saved[ field.path ]
										}
										onChange={ toggle( field ) }
									/>
								) ) }
							</ul>
						</fieldset>
					) ) }
				</div>

				<aside
					className="qonnect-selector-side"
					aria-label={ __(
						'Sharing summary',
						'qonnect-for-kobotoolbox'
					) }
				>
					<Summary counts={ counts } />
					<Sections
						screen="fieldSelectorSide"
						schema={ schema }
						unshared={ unshared }
						busy={ busy }
						language={ language }
						confirmationRequired={ confirmationRequired }
						onShare={ shareFields }
					/>
					<div className="qonnect-modal__actions">
						<Button
							__next40pxDefaultSize
							variant="primary"
							isBusy={ busy }
							aria-disabled={ ! changeCount }
							onClick={ save }
						>
							{ changeCount
								? sprintf(
										/* translators: %d: number of changed fields. */
										_n(
											'Save %d change',
											'Save %d changes',
											changeCount,
											'qonnect-for-kobotoolbox'
										),
										changeCount
									)
								: __(
										'No changes to save',
										'qonnect-for-kobotoolbox'
									) }
						</Button>
						{ changeCount > 0 && (
							<Button
								__next40pxDefaultSize
								variant="tertiary"
								disabled={ busy }
								onClick={ () => setDraft( saved ) }
							>
								{ __(
									'Undo changes',
									'qonnect-for-kobotoolbox'
								) }
							</Button>
						) }
					</div>
				</aside>
			</div>

			<PublishSwitch
				formId={ formId }
				published={ !! schema.published }
				publishedAt={ schema.published_at || null }
				shared={ summarise( fields, saved ).shared }
			/>

			<OrphanedPolicies orphans={ orphans } />

			<DisplaySettings
				formId={ formId }
				formName={ schema.name }
				initial={ settings }
				onSaved={ setSettings }
			/>

			<Sections
				screen="formScreen"
				formId={ formId }
				connectionId={ schema.connection_id }
				schema={ schema }
			/>

			{ confirming && (
				<ConfirmShareDialog
					field={ confirming }
					label={ fieldLabel( confirming, language ) }
					onConfirm={ () => {
						setPolicy( confirming.path, ALLOWED );
						setConfirming( null );
					} }
					onCancel={ () => setConfirming( null ) }
				/>
			) }
		</div>
	);
}

/**
 * Back to the forms list.
 *
 * @param {Object}     props
 * @param {() => void} props.onBack Handler.
 */
function BackButton( { onBack } ) {
	return (
		<Button variant="link" onClick={ onBack } className="qonnect-back">
			{ __( '← Back to forms', 'qonnect-for-kobotoolbox' ) }
		</Button>
	);
}
