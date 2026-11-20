/**
 * Pick shared fields of a form, in the order they are ticked (columns of a
 * table, popup fields of a map). Only shared fields are offered (FR-13).
 */
import { createElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { CheckboxControl, Notice, Spinner } from '@wordpress/components';
import { fieldLabel } from '../../admin/forms/format';

export const SUBMITTED = '_submission_time';

/**
 * Shared fields with a path, in form order.
 *
 * @param {Object|null} schema Schema from the edit_posts schema route.
 * @return {Object[]} Fields.
 */
export function sharedFields( schema ) {
	return ( ( schema && schema.fields ) || [] ).filter(
		( field ) => 'allowed' === field.policy && field.path
	);
}

/**
 * Paths with one ticked or unticked; ticked paths go to the end.
 *
 * @param {string[]} paths   Current paths.
 * @param {string}   path    Path.
 * @param {boolean}  checked Ticked.
 * @return {string[]} New paths.
 */
export function withPath( paths, path, checked ) {
	const rest = ( paths || [] ).filter( ( item ) => item !== path );
	return checked ? [ ...rest, path ] : rest;
}

/**
 * @param {Object}                     props
 * @param {Object|null}                props.schema        Schema (null while loading).
 * @param {Object|null}                props.error         Load error.
 * @param {string[]}                   props.value         Chosen paths.
 * @param {(paths: string[]) => void}  props.onChange      Called with the new paths.
 * @param {boolean=}                   props.withSubmitted Offer the submission time.
 * @param {(field: Object) => boolean} [props.include]     Extra filter on fields.
 */
export default function FieldChecklist( {
	schema,
	error,
	value,
	onChange,
	withSubmitted = false,
	include = () => true,
} ) {
	if ( error ) {
		return (
			<Notice status="error" isDismissible={ false }>
				{ __(
					'The form’s fields could not be loaded.',
					'qonnect-for-kobotoolbox'
				) }
			</Notice>
		);
	}
	if ( ! schema ) {
		return <Spinner />;
	}
	const language = schema.languages ? schema.languages[ 0 ] : null;
	const fields = sharedFields( schema ).filter( include );
	const chosen = value || [];
	const missing = chosen.filter(
		( path ) =>
			SUBMITTED !== path && ! fields.some( ( f ) => f.path === path )
	);
	return (
		<div className="qonnect-field-checklist">
			{ withSubmitted && (
				<CheckboxControl
					__nextHasNoMarginBottom
					label={ __( 'Submitted', 'qonnect-for-kobotoolbox' ) }
					checked={ chosen.includes( SUBMITTED ) }
					onChange={ ( checked ) =>
						onChange( withPath( chosen, SUBMITTED, checked ) )
					}
				/>
			) }
			{ fields.map( ( field ) => (
				<CheckboxControl
					__nextHasNoMarginBottom
					key={ field.path }
					label={ fieldLabel( field, language ) }
					help={ field.path }
					checked={ chosen.includes( field.path ) }
					onChange={ ( checked ) =>
						onChange( withPath( chosen, field.path, checked ) )
					}
				/>
			) ) }
			{ ! fields.length && (
				<p className="qonnect-block-help">
					{ __(
						'This form shares no fields yet. Share fields under Qonnect, Forms, Choose fields.',
						'qonnect-for-kobotoolbox'
					) }
				</p>
			) }
			{ missing.length > 0 && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'Some chosen fields are no longer shared, so they are not shown.',
						'qonnect-for-kobotoolbox'
					) }
				</Notice>
			) }
		</div>
	);
}
