/**
 * Per-form display settings (FR-15): label language, date format and number
 * format used when blocks show this form's data; the minimum group size
 * (FR-51; from the lowest value the server allows, 5 by default, to 100);
 * and aggregate only (FR-50). Saving sends only the settings that changed.
 * Turning aggregate only on while groups are exact asks first.
 *
 * Extension point (extend.js): `component.minGroupSize` replaces the
 * minimum group size field. It gets `formId`, `settings` (the latest
 * settings response), `value`, `onChange`, `busy`, `setBusy` and
 * `setNotice`.
 */
import { createElement, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	CheckboxControl,
	Notice,
	SelectControl,
	TextControl,
} from '@wordpress/components';
import { saveSettings } from '../api';
import { describeError } from '../errors';
import { componentFor } from '../extend';
import ExactGroupsDialog from './ExactGroupsDialog';
import { languageName } from './format';

export const KEYS = [
	'label_language',
	'date_format',
	'number_format',
	'min_group_size',
	'aggregate_only',
	'sync_interval',
];

/**
 * Option label for a sync interval (FR-30).
 *
 * @param {string} interval Recurrence name from the settings route.
 * @return {string} Label.
 */
export function syncIntervalLabel( interval ) {
	const labels = {
		qonnect_15min: __( 'Every 15 minutes', 'qonnect-for-kobotoolbox' ),
		qonnect_30min: __( 'Every 30 minutes', 'qonnect-for-kobotoolbox' ),
		hourly: __( 'Every hour (default)', 'qonnect-for-kobotoolbox' ),
		qonnect_6h: __( 'Every 6 hours', 'qonnect-for-kobotoolbox' ),
		twicedaily: __( 'Every 12 hours', 'qonnect-for-kobotoolbox' ),
		daily: __( 'Once a day', 'qonnect-for-kobotoolbox' ),
	};
	return labels[ interval ] || interval;
}

/**
 * Option label for a date format, with an example.
 *
 * @param {string} format Format value.
 * @return {string} Label.
 */
export function dateFormatLabel( format ) {
	const examples = {
		site: __(
			'Site default (Settings, General)',
			'qonnect-for-kobotoolbox'
		),
		'Y-m-d': '2026-01-31',
		'd/m/Y': '31/01/2026',
		'm/d/Y': '01/31/2026',
		'j F Y': __( '31 January 2026', 'qonnect-for-kobotoolbox' ),
	};
	return examples[ format ] || format;
}

/**
 * Option label for a number format, with an example.
 *
 * @param {string} format Format value.
 * @return {string} Label.
 */
export function numberFormatLabel( format ) {
	const examples = {
		site: __( 'Site default (site language)', 'qonnect-for-kobotoolbox' ),
		plain: '1234.5',
		comma_dot: '1,234.5',
		dot_comma: '1.234,5',
		space_comma: '1 234,5',
	};
	return examples[ format ] || format;
}

/**
 * Settings as form values ('' is the form's default language).
 *
 * @param {Object} settings `settings` from the settings route.
 * @return {Object<string, string>} Values.
 */
function valuesOf( settings ) {
	return {
		label_language: settings.label_language || '',
		date_format: settings.date_format,
		number_format: settings.number_format,
		min_group_size: Number.isInteger( Number( settings.min_group_size ) )
			? Number( settings.min_group_size )
			: 5,
		aggregate_only: !! settings.aggregate_only,
		sync_interval: settings.sync_interval || 'hourly',
	};
}

/**
 * The minimum group size field.
 *
 * @param {Object}                  props
 * @param {Object}                  props.settings Latest settings route response.
 * @param {number}                  props.value    Size being edited.
 * @param {(value: number) => void} props.onChange Changes it.
 */
function MinGroupSizeField( { settings, value, onChange } ) {
	const range = ( settings.options && settings.options.min_group_size ) || {
		min: 5,
		max: 100,
		default: 5,
	};
	return (
		<div className="qonnect-min-group">
			<TextControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				type="number"
				min={ range.min }
				max={ range.max }
				label={ __( 'Minimum group size', 'qonnect-for-kobotoolbox' ) }
				help={ sprintf(
					/* translators: 1: lowest size; 2: highest; 3: default. */
					__(
						'Counts combine answers given by fewer people than this, so no small group can identify anyone. %1$d to %2$d; %3$d by default.',
						'qonnect-for-kobotoolbox'
					),
					range.min,
					range.max,
					range.default
				) }
				value={ String( value ) }
				onChange={ ( next ) => onChange( Number( next ) ) }
			/>
		</div>
	);
}

/**
 * @param {Object}                     props
 * @param {number}                     props.formId   Form id.
 * @param {string}                     props.formName Form name, for the exact-groups question.
 * @param {Object}                     props.initial  Settings route response.
 * @param {(response: Object) => void} props.onSaved  Called with the saved settings.
 */
export default function DisplaySettings( {
	formId,
	formName = '',
	initial,
	onSaved,
} ) {
	const [ saved, setSaved ] = useState( () => valuesOf( initial.settings ) );
	const [ values, setValues ] = useState( saved );
	const [ busy, setBusy ] = useState( false );
	const [ notice, setNotice ] = useState( null );
	const options = initial.options;
	const [ latest, setLatest ] = useState( initial );
	const GroupSizeControl = componentFor( 'minGroupSize', MinGroupSizeField );
	const [ confirmExact, setConfirmExact ] = useState( false );

	const changed = Object.fromEntries(
		KEYS.filter( ( key ) => values[ key ] !== saved[ key ] ).map(
			( key ) => [ key, values[ key ] ]
		)
	);
	const dirty = Object.keys( changed ).length > 0;

	const set = ( key ) => ( value ) =>
		setValues( ( current ) => ( { ...current, [ key ]: value } ) );

	const save = async ( event, confirmed = false ) => {
		if ( event ) {
			event.preventDefault();
		}
		if ( ! dirty || busy ) {
			return;
		}
		setBusy( true );
		setNotice( null );
		try {
			const response = await saveSettings(
				formId,
				confirmed ? { ...changed, confirm_exact_groups: true } : changed
			);
			const next = valuesOf( response.settings );
			setSaved( next );
			setValues( next );
			setLatest( response );
			setNotice( {
				status: 'success',
				message: __(
					'Display settings saved.',
					'qonnect-for-kobotoolbox'
				),
			} );
			onSaved( response );
		} catch ( error ) {
			if ( error && 'qonnect_exact_groups_unconfirmed' === error.code ) {
				setConfirmExact( true );
			} else {
				setNotice( {
					status: 'error',
					message: describeError( error ).message,
				} );
			}
		} finally {
			setBusy( false );
		}
	};

	return (
		<section
			className="qonnect-panel qonnect-display-settings"
			aria-labelledby="qonnect-display-settings-title"
		>
			<h2 id="qonnect-display-settings-title">
				{ __( 'Display settings', 'qonnect-for-kobotoolbox' ) }
			</h2>
			<p className="qonnect-help">
				{ __(
					'How blocks and shortcodes show this form’s data on your site.',
					'qonnect-for-kobotoolbox'
				) }
			</p>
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
			<form onSubmit={ save } className="qonnect-settings-form">
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Label language', 'qonnect-for-kobotoolbox' ) }
					value={ values.label_language }
					options={ [
						{
							label: __(
								'Form default',
								'qonnect-for-kobotoolbox'
							),
							value: '',
						},
						...( options.label_language || [] ).map(
							( language ) => ( {
								label: languageName( language ),
								value: language,
							} )
						),
					] }
					onChange={ set( 'label_language' ) }
				/>
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Date format', 'qonnect-for-kobotoolbox' ) }
					value={ values.date_format }
					options={ ( options.date_format || [] ).map(
						( format ) => ( {
							label: dateFormatLabel( format ),
							value: format,
						} )
					) }
					onChange={ set( 'date_format' ) }
				/>
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Number format', 'qonnect-for-kobotoolbox' ) }
					value={ values.number_format }
					options={ ( options.number_format || [] ).map(
						( format ) => ( {
							label: numberFormatLabel( format ),
							value: format,
						} )
					) }
					onChange={ set( 'number_format' ) }
				/>
				<GroupSizeControl
					formId={ formId }
					settings={ latest }
					value={ values.min_group_size }
					onChange={ set( 'min_group_size' ) }
					busy={ busy }
					setBusy={ setBusy }
					setNotice={ setNotice }
				/>
				<CheckboxControl
					__nextHasNoMarginBottom
					label={ __( 'Aggregate only', 'qonnect-for-kobotoolbox' ) }
					help={ __(
						'Visitors see only summary counts of this form: tables and maps show nothing, and a count can use one filter at most.',
						'qonnect-for-kobotoolbox'
					) }
					checked={ values.aggregate_only }
					onChange={ set( 'aggregate_only' ) }
				/>
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Sync every', 'qonnect-for-kobotoolbox' ) }
					help={ __(
						'How often new and changed submissions are copied from Kobo.',
						'qonnect-for-kobotoolbox'
					) }
					value={ values.sync_interval }
					options={ ( options.sync_interval || [] ).map(
						( interval ) => ( {
							label: syncIntervalLabel( interval ),
							value: interval,
						} )
					) }
					onChange={ set( 'sync_interval' ) }
				/>
				{ confirmExact && (
					<ExactGroupsDialog
						formName={ formName }
						onConfirm={ () => {
							setConfirmExact( false );
							save( null, true );
						} }
						onCancel={ () => setConfirmExact( false ) }
					/>
				) }
				<div className="qonnect-modal__actions">
					<Button
						__next40pxDefaultSize
						type="submit"
						variant="primary"
						isBusy={ busy }
						aria-disabled={ ! dirty }
					>
						{ dirty
							? sprintf(
									/* translators: %d: number of changed settings. */
									__(
										'Save display settings (%d changed)',
										'qonnect-for-kobotoolbox'
									),
									Object.keys( changed ).length
								)
							: __(
									'Save display settings',
									'qonnect-for-kobotoolbox'
								) }
					</Button>
				</div>
			</form>
		</section>
	);
}
