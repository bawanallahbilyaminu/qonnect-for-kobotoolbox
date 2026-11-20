/**
 * Submission Count block in the editor (FR-40): a published form, optional
 * filters on its shared choice, number and date fields, and text around the
 * number. The preview is the server's own rendering.
 */
import { createElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import {
	Notice,
	PanelBody,
	Placeholder,
	SelectControl,
	Spinner,
	TextControl,
} from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';
import { fieldLabel } from '../../admin/forms/format';
import FormPicker from '../shared/FormPicker';
import {
	filterableFields,
	usePublishedForms,
	useSchema,
} from '../shared/forms';

/**
 * Filters with one value changed; an empty value removes the filter.
 *
 * @param {Object<string, string>} filters Current filters.
 * @param {string}                 path    Field path.
 * @param {string}                 value   New value ('' for any).
 * @return {Object<string, string>} New filters.
 */
export function withFilter( filters, path, value ) {
	const next = { ...( filters || {} ) };
	if ( '' === value || null === value || undefined === value ) {
		delete next[ path ];
	} else {
		next[ path ] = value;
	}
	return next;
}

/**
 * One filter input: a choice list for select_one, text otherwise.
 *
 * @param {Object}                  props
 * @param {Object}                  props.field    Schema field.
 * @param {string|null}             props.language Label language.
 * @param {string}                  props.value    Current value.
 * @param {(value: string) => void} props.onChange Called with the new value.
 */
function FilterControl( { field, language, value, onChange } ) {
	const label = fieldLabel( field, language );
	if ( 'select_one' === field.type ) {
		return (
			<SelectControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				label={ label }
				value={ value }
				options={ [
					{
						label: __( 'Any', 'qonnect-for-kobotoolbox' ),
						value: '',
					},
					...( field.choices || [] ).map( ( choice ) => ( {
						label: fieldLabel( choice, language ),
						value: choice.name,
					} ) ),
				] }
				onChange={ onChange }
			/>
		);
	}
	return (
		<TextControl
			__next40pxDefaultSize
			__nextHasNoMarginBottom
			type={ 'date' === field.type ? 'date' : 'text' }
			label={ label }
			help={ __(
				'Count only submissions with exactly this answer. Leave empty for any.',
				'qonnect-for-kobotoolbox'
			) }
			value={ value }
			onChange={ onChange }
		/>
	);
}

/**
 * @param {Object}                       props
 * @param {Object}                       props.attributes    Block attributes.
 * @param {(attributes: Object) => void} props.setAttributes Updates attributes.
 */
export default function Edit( { attributes, setAttributes } ) {
	const blockProps = useBlockProps();
	const { forms, error } = usePublishedForms();
	const form =
		forms && forms.find( ( item ) => item.id === attributes.formId );
	const { schema, error: schemaError } = useSchema( form ? form.id : 0 );
	const fields = filterableFields( schema );
	const language = schema && schema.languages ? schema.languages[ 0 ] : null;
	const filters = attributes.filters || {};
	const chosenButGone = forms && attributes.formId > 0 && ! form;

	const picker = (
		<FormPicker
			forms={ forms }
			error={ error }
			value={ form ? attributes.formId : 0 }
			onChange={ ( formId ) => setAttributes( { formId, filters: {} } ) }
		/>
	);

	let filterPanel = null;
	if ( form ) {
		if ( schemaError ) {
			filterPanel = (
				<Notice status="error" isDismissible={ false }>
					{ __(
						'The form’s fields could not be loaded.',
						'qonnect-for-kobotoolbox'
					) }
				</Notice>
			);
		} else if ( ! schema ) {
			filterPanel = <Spinner />;
		} else if ( ! fields.length ) {
			filterPanel = (
				<p className="qonnect-block-help">
					{ __(
						'This form shares no choice, number or date fields to filter on.',
						'qonnect-for-kobotoolbox'
					) }
				</p>
			);
		} else {
			filterPanel = fields.map( ( field ) => (
				<FilterControl
					key={ field.path }
					field={ field }
					language={ language }
					value={ filters[ field.path ] || '' }
					onChange={ ( value ) =>
						setAttributes( {
							filters: withFilter( filters, field.path, value ),
						} )
					}
				/>
			) );
		}
	}

	const inspector = (
		<InspectorControls>
			<PanelBody title={ __( 'Form', 'qonnect-for-kobotoolbox' ) }>
				{ picker }
			</PanelBody>
			<PanelBody title={ __( 'Text', 'qonnect-for-kobotoolbox' ) }>
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __(
						'Before the number',
						'qonnect-for-kobotoolbox'
					) }
					value={ attributes.prefix }
					onChange={ ( prefix ) => setAttributes( { prefix } ) }
				/>
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __(
						'After the number',
						'qonnect-for-kobotoolbox'
					) }
					value={ attributes.suffix }
					onChange={ ( suffix ) => setAttributes( { suffix } ) }
				/>
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Label', 'qonnect-for-kobotoolbox' ) }
					help={ __(
						'Shown under the number, for example “households surveyed”.',
						'qonnect-for-kobotoolbox'
					) }
					value={ attributes.label }
					onChange={ ( label ) => setAttributes( { label } ) }
				/>
			</PanelBody>
			{ form && (
				<PanelBody
					title={ __( 'Filters', 'qonnect-for-kobotoolbox' ) }
					initialOpen={ Object.keys( filters ).length > 0 }
				>
					{ filterPanel }
				</PanelBody>
			) }
		</InspectorControls>
	);

	if ( ! form ) {
		return (
			<div { ...blockProps }>
				{ inspector }
				<Placeholder
					icon="chart-bar"
					label={ __(
						'Submission Count',
						'qonnect-for-kobotoolbox'
					) }
					instructions={ __(
						'Choose a published form to show how many submissions it has.',
						'qonnect-for-kobotoolbox'
					) }
				>
					{ chosenButGone && (
						<Notice status="warning" isDismissible={ false }>
							{ __(
								'The form chosen before is no longer published, so visitors see nothing here. Choose another form.',
								'qonnect-for-kobotoolbox'
							) }
						</Notice>
					) }
					{ picker }
				</Placeholder>
			</div>
		);
	}

	return (
		<div { ...blockProps }>
			{ inspector }
			<ServerSideRender block="qonnect/count" attributes={ attributes } />
		</div>
	);
}
