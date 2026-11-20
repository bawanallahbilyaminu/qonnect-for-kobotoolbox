/**
 * Submissions Map block in the editor (FR-42): a published form with a
 * shared location field, the shared fields to show in popups, the height
 * and an optional link to a table. The editor shows the server's text
 * alternative; the map itself is drawn on the published page.
 */
import { createElement, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import {
	Notice,
	PanelBody,
	Placeholder,
	TextControl,
} from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';
import { fieldLabel } from '../../admin/forms/format';
import FieldChecklist, { sharedFields } from '../shared/FieldChecklist';
import FormPicker from '../shared/FormPicker';
import { usePublishedForms, useSchema } from '../shared/forms';

export const HEIGHT_MIN = 200;
export const HEIGHT_MAX = 1200;

/**
 * Height clamped like the server.
 *
 * @param {string} value Input value.
 * @return {number} Height in pixels.
 */
export function clampHeight( value ) {
	const number = parseInt( value, 10 );
	if ( Number.isNaN( number ) ) {
		return 450;
	}
	return Math.min( HEIGHT_MAX, Math.max( HEIGHT_MIN, number ) );
}

/**
 * The shared location field the map uses: the first shared geopoint
 * outside a repeat, as on the server.
 *
 * @param {Object|null} schema Schema.
 * @return {Object|null} Field.
 */
export function locationField( schema ) {
	return (
		sharedFields( schema ).find(
			( field ) => 'geopoint' === field.type && ! field.repeat_path
		) || null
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
	const chosenButGone = forms && attributes.formId > 0 && ! form;
	const location = locationField( schema );
	const language = schema && schema.languages ? schema.languages[ 0 ] : null;
	const [ heightText, setHeightText ] = useState(
		String( attributes.height )
	);

	const picker = (
		<FormPicker
			forms={ forms }
			error={ error }
			value={ form ? attributes.formId : 0 }
			onChange={ ( formId ) =>
				setAttributes( { formId, popupFields: [] } )
			}
		/>
	);

	const inspector = (
		<InspectorControls>
			<PanelBody title={ __( 'Form', 'qonnect-for-kobotoolbox' ) }>
				{ picker }
				{ schema && location && (
					<p className="qonnect-block-help">
						{ sprintf(
							/* translators: %s: question label. */
							__(
								'Location field: %s',
								'qonnect-for-kobotoolbox'
							),
							fieldLabel( location, language )
						) }
					</p>
				) }
				{ schema && ! location && (
					<Notice status="warning" isDismissible={ false }>
						{ __(
							'This form shares no location field, so the map stays empty. Share a location question under Qonnect, Forms.',
							'qonnect-for-kobotoolbox'
						) }
					</Notice>
				) }
			</PanelBody>
			{ form && (
				<PanelBody
					title={ __( 'Popup fields', 'qonnect-for-kobotoolbox' ) }
				>
					<FieldChecklist
						schema={ schema }
						error={ schemaError }
						value={ attributes.popupFields }
						onChange={ ( popupFields ) =>
							setAttributes( { popupFields } )
						}
					/>
				</PanelBody>
			) }
			<PanelBody title={ __( 'Map', 'qonnect-for-kobotoolbox' ) }>
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					type="number"
					min={ HEIGHT_MIN }
					max={ HEIGHT_MAX }
					label={ __(
						'Height in pixels',
						'qonnect-for-kobotoolbox'
					) }
					value={ heightText }
					onChange={ ( value ) => {
						setHeightText( value );
						const number = parseInt( value, 10 );
						if ( number >= HEIGHT_MIN && number <= HEIGHT_MAX ) {
							setAttributes( { height: number } );
						}
					} }
					onBlur={ () => {
						const height = clampHeight( heightText );
						setHeightText( String( height ) );
						setAttributes( { height } );
					} }
				/>
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __(
						'Link to a table (optional)',
						'qonnect-for-kobotoolbox'
					) }
					help={ __(
						'Offers the same data as a table, for people who cannot use the map. For example #submissions, the HTML anchor of a Data Table block on this page.',
						'qonnect-for-kobotoolbox'
					) }
					value={ attributes.tableUrl }
					onChange={ ( tableUrl ) => setAttributes( { tableUrl } ) }
				/>
			</PanelBody>
		</InspectorControls>
	);

	if ( ! form ) {
		return (
			<div { ...blockProps }>
				{ inspector }
				<Placeholder
					icon="location-alt"
					label={ __( 'Submissions Map', 'qonnect-for-kobotoolbox' ) }
					instructions={ __(
						'Choose a published form with a shared location field.',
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
			<p className="qonnect-block-help">
				{ __(
					'The map is drawn on the published page. Here you see its text alternative.',
					'qonnect-for-kobotoolbox'
				) }
			</p>
			<ServerSideRender block="qonnect/map" attributes={ attributes } />
		</div>
	);
}
