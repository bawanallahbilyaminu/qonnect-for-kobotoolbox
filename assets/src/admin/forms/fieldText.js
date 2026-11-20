/**
 * Plain words for field types and privacy warnings (FR-14).
 */
import { __ } from '@wordpress/i18n';

/**
 * Question type for display.
 *
 * @param {string} type Normalised type from the server.
 * @return {string} Type name.
 */
export function typeName( type ) {
	const names = {
		text: __( 'Text', 'qonnect-for-kobotoolbox' ),
		integer: __( 'Whole number', 'qonnect-for-kobotoolbox' ),
		decimal: __( 'Decimal number', 'qonnect-for-kobotoolbox' ),
		select_one: __( 'Single choice', 'qonnect-for-kobotoolbox' ),
		select_multiple: __( 'Multiple choice', 'qonnect-for-kobotoolbox' ),
		date: __( 'Date', 'qonnect-for-kobotoolbox' ),
		datetime: __( 'Date and time', 'qonnect-for-kobotoolbox' ),
		geopoint: __( 'Location', 'qonnect-for-kobotoolbox' ),
		image: __( 'Photo', 'qonnect-for-kobotoolbox' ),
		audio: __( 'Audio', 'qonnect-for-kobotoolbox' ),
		video: __( 'Video', 'qonnect-for-kobotoolbox' ),
		file: __( 'File', 'qonnect-for-kobotoolbox' ),
		calculate: __( 'Calculation', 'qonnect-for-kobotoolbox' ),
	};
	return names[ type ] || __( 'Other', 'qonnect-for-kobotoolbox' );
}

/**
 * Why a field may hold personal data.
 *
 * @param {string} code Warning code: free_text, location, media or identifier_name.
 * @return {string} Explanation.
 */
export function warningText( code ) {
	switch ( code ) {
		case 'free_text':
			return __(
				'Free text: people may type names or other personal details.',
				'qonnect-for-kobotoolbox'
			);
		case 'location':
			return __(
				'Location: shows where someone was.',
				'qonnect-for-kobotoolbox'
			);
		case 'media':
			return __(
				'Photo, audio, video or file: may show or identify people.',
				'qonnect-for-kobotoolbox'
			);
		case 'identifier_name':
			return __(
				'The question name suggests personal data, such as a name, phone number or ID.',
				'qonnect-for-kobotoolbox'
			);
		default:
			return __(
				'May contain personal data.',
				'qonnect-for-kobotoolbox'
			);
	}
}
