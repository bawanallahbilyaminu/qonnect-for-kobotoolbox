/**
 * Kobo Form block in the editor (FR-20, FR-21, FR-22, FR-25). The editor
 * shows a static summary (name, size) and never loads the form itself: no
 * iframe and no request to Kobo from the editor. The FR-25 login warning is
 * shown here only, never to visitors. The block has no language or return
 * page setting.
 */
import { createElement, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import {
	Notice,
	PanelBody,
	Placeholder,
	TextControl,
	TextareaControl,
} from '@wordpress/components';
import LoginWarning, { WARNING_NONE } from '../../admin/forms/LoginWarning';
import FormPicker from '../shared/FormPicker';
import { usePublishedForms } from '../shared/forms';

export const HEIGHT_MIN = 200;
export const HEIGHT_MAX = 3000;

/**
 * Height clamped like the server does.
 *
 * @param {string} value Input value.
 * @return {number} Height in pixels.
 */
export function clampHeight( value ) {
	const number = parseInt( value, 10 );
	if ( Number.isNaN( number ) ) {
		return 800;
	}
	return Math.min( HEIGHT_MAX, Math.max( HEIGHT_MIN, number ) );
}

/**
 * @param {Object}                       props
 * @param {Object}                       props.attributes    Block attributes.
 * @param {(attributes: Object) => void} props.setAttributes Updates attributes.
 */
export default function Edit( { attributes, setAttributes } ) {
	const blockProps = useBlockProps( { className: 'qonnect-form-editor' } );
	// The typed height; it is clamped when the field loses focus.
	const [ heightText, setHeightText ] = useState(
		String( attributes.height )
	);
	const { forms, error } = usePublishedForms();
	const form =
		forms && forms.find( ( item ) => item.id === attributes.formId );
	const chosenButGone = forms && attributes.formId > 0 && ! form;

	const picker = (
		<FormPicker
			forms={ forms }
			error={ error }
			value={ form ? attributes.formId : 0 }
			onChange={ ( formId ) => setAttributes( { formId } ) }
		/>
	);

	const inspector = (
		<InspectorControls>
			<PanelBody title={ __( 'Form', 'qonnect-for-kobotoolbox' ) }>
				{ picker }
			</PanelBody>
			<PanelBody title={ __( 'Size', 'qonnect-for-kobotoolbox' ) }>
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
					help={ __(
						'Longer forms scroll inside the frame.',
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
					label={ __( 'Width', 'qonnect-for-kobotoolbox' ) }
					help={ __(
						'For example 100% or 640px.',
						'qonnect-for-kobotoolbox'
					) }
					value={ attributes.width }
					onChange={ ( width ) => setAttributes( { width } ) }
				/>
			</PanelBody>
			<PanelBody
				title={ __( 'Messages', 'qonnect-for-kobotoolbox' ) }
				initialOpen={ false }
			>
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Loading text', 'qonnect-for-kobotoolbox' ) }
					placeholder={ __(
						'Loading the form…',
						'qonnect-for-kobotoolbox'
					) }
					value={ attributes.loadingText }
					onChange={ ( loadingText ) =>
						setAttributes( { loadingText } )
					}
				/>
				<TextareaControl
					__nextHasNoMarginBottom
					label={ __(
						'Message when the form is not available',
						'qonnect-for-kobotoolbox'
					) }
					placeholder={ __(
						'This form is not available right now.',
						'qonnect-for-kobotoolbox'
					) }
					value={ attributes.unavailableMessage }
					onChange={ ( unavailableMessage ) =>
						setAttributes( { unavailableMessage } )
					}
				/>
			</PanelBody>
		</InspectorControls>
	);

	if ( ! form ) {
		return (
			<div { ...blockProps }>
				{ inspector }
				<Placeholder
					icon="feedback"
					label={ __( 'Kobo Form', 'qonnect-for-kobotoolbox' ) }
					instructions={ __(
						'Choose a published form to embed on this page.',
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
			<div
				className="qonnect-form-editor__summary"
				style={ { minHeight: Math.min( attributes.height, 320 ) } }
			>
				<p className="qonnect-form-editor__title">
					<strong>{ form.name }</strong>
				</p>
				<p>
					{ __(
						'The form appears here on the published page.',
						'qonnect-for-kobotoolbox'
					) }
				</p>
				<p>
					{ sprintf(
						/* translators: 1: height in pixels, 2: width. */
						__(
							'Height: %1$d pixels. Width: %2$s. Visitors also get a link to open it in a new tab.',
							'qonnect-for-kobotoolbox'
						),
						attributes.height,
						attributes.width || '100%'
					) }
				</p>
				{ ! form.embeddable && (
					<Notice status="warning" isDismissible={ false }>
						{ __(
							'This form is not deployed in Kobo, so visitors see the “not available” message instead.',
							'qonnect-for-kobotoolbox'
						) }
					</Notice>
				) }
				{ WARNING_NONE !== form.login_warning && (
					<Notice status="warning" isDismissible={ false }>
						<LoginWarning warning={ form.login_warning } />
					</Notice>
				) }
			</div>
		</div>
	);
}
