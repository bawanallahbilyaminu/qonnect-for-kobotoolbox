/**
 * Data Table block in the editor (FR-41): a published form, its shared
 * fields as columns, rows per page, search and sorting. The preview is the
 * server's rendering of the first page.
 */
import { createElement, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import {
	Notice,
	PanelBody,
	Placeholder,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';
import FieldChecklist from '../shared/FieldChecklist';
import FormPicker from '../shared/FormPicker';
import { usePublishedForms, useSchema } from '../shared/forms';

export const PER_PAGE_MAX = 100;

/**
 * Rows per page clamped like the server (1 to 100).
 *
 * @param {string} value Input value.
 * @return {number} Rows per page.
 */
export function clampPerPage( value ) {
	const number = parseInt( value, 10 );
	if ( Number.isNaN( number ) ) {
		return 10;
	}
	return Math.min( PER_PAGE_MAX, Math.max( 1, number ) );
}

/**
 * @param {Object}                       props
 * @param {Object}                       props.attributes    Block attributes.
 * @param {(attributes: Object) => void} props.setAttributes Updates attributes.
 */
export default function Edit( { attributes, setAttributes } ) {
	const blockProps = useBlockProps();
	// The typed number; it is clamped when the field loses focus.
	const [ perPageText, setPerPageText ] = useState(
		String( attributes.perPage )
	);
	const { forms, error } = usePublishedForms();
	const form =
		forms && forms.find( ( item ) => item.id === attributes.formId );
	const { schema, error: schemaError } = useSchema( form ? form.id : 0 );
	const chosenButGone = forms && attributes.formId > 0 && ! form;

	const picker = (
		<FormPicker
			forms={ forms }
			error={ error }
			value={ form ? attributes.formId : 0 }
			onChange={ ( formId ) => setAttributes( { formId, fields: [] } ) }
		/>
	);

	const inspector = (
		<InspectorControls>
			<PanelBody title={ __( 'Form', 'qonnect-for-kobotoolbox' ) }>
				{ picker }
			</PanelBody>
			{ form && (
				<PanelBody title={ __( 'Columns', 'qonnect-for-kobotoolbox' ) }>
					<FieldChecklist
						schema={ schema }
						error={ schemaError }
						value={ attributes.fields }
						withSubmitted
						onChange={ ( fields ) => setAttributes( { fields } ) }
					/>
				</PanelBody>
			) }
			<PanelBody title={ __( 'Table', 'qonnect-for-kobotoolbox' ) }>
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					type="number"
					min={ 1 }
					max={ PER_PAGE_MAX }
					label={ __( 'Rows per page', 'qonnect-for-kobotoolbox' ) }
					value={ perPageText }
					onChange={ ( value ) => {
						setPerPageText( value );
						const number = parseInt( value, 10 );
						if ( number >= 1 && number <= PER_PAGE_MAX ) {
							setAttributes( { perPage: number } );
						}
					} }
					onBlur={ () => {
						const perPage = clampPerPage( perPageText );
						setPerPageText( String( perPage ) );
						setAttributes( { perPage } );
					} }
				/>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __(
						'Let visitors search',
						'qonnect-for-kobotoolbox'
					) }
					checked={ !! attributes.searchable }
					onChange={ ( searchable ) =>
						setAttributes( { searchable } )
					}
				/>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __(
						'Let visitors sort by column',
						'qonnect-for-kobotoolbox'
					) }
					checked={ false !== attributes.sortable }
					onChange={ ( sortable ) => setAttributes( { sortable } ) }
				/>
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Caption', 'qonnect-for-kobotoolbox' ) }
					help={ __(
						'Describes the table for everyone, including screen reader users. The form’s name when empty.',
						'qonnect-for-kobotoolbox'
					) }
					value={ attributes.caption }
					onChange={ ( caption ) => setAttributes( { caption } ) }
				/>
			</PanelBody>
		</InspectorControls>
	);

	if ( ! form ) {
		return (
			<div { ...blockProps }>
				{ inspector }
				<Placeholder
					icon="editor-table"
					label={ __( 'Data Table', 'qonnect-for-kobotoolbox' ) }
					instructions={ __(
						'Choose a published form, then the shared fields to show as columns.',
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
			<ServerSideRender block="qonnect/table" attributes={ attributes } />
		</div>
	);
}
