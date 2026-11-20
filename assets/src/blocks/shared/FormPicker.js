/**
 * Choose one of the published forms, or learn how to publish one.
 */
import { createElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Notice, SelectControl, Spinner } from '@wordpress/components';

/**
 * @param {Object}                   props
 * @param {Object[]|null}            props.forms    Published forms (null while loading).
 * @param {Object|null}              props.error    Load error.
 * @param {number}                   props.value    Chosen form id (0 for none).
 * @param {(formId: number) => void} props.onChange Called with the new id.
 */
export default function FormPicker( { forms, error, value, onChange } ) {
	if ( null === forms ) {
		return <Spinner />;
	}
	if ( error ) {
		return (
			<Notice status="error" isDismissible={ false }>
				{ __(
					'The list of forms could not be loaded. Reload the editor and try again.',
					'qonnect-for-kobotoolbox'
				) }
			</Notice>
		);
	}
	if ( ! forms.length ) {
		return (
			<p className="qonnect-block-help">
				{ __(
					'No form is published yet. An administrator can publish a form’s data under Qonnect, Forms, Choose fields.',
					'qonnect-for-kobotoolbox'
				) }
			</p>
		);
	}
	return (
		<SelectControl
			__next40pxDefaultSize
			__nextHasNoMarginBottom
			label={ __( 'Form', 'qonnect-for-kobotoolbox' ) }
			value={ String( value || '' ) }
			options={ [
				{
					label: __( 'Choose a form', 'qonnect-for-kobotoolbox' ),
					value: '',
				},
				...forms.map( ( form ) => ( {
					label: form.name,
					value: String( form.id ),
				} ) ),
			] }
			onChange={ ( id ) => onChange( id ? Number( id ) : 0 ) }
		/>
	);
}
