/**
 * Display helpers for the Forms screens.
 */
import { __ } from '@wordpress/i18n';

/**
 * Date and time for display.
 *
 * @param {string|null} iso   ISO 8601 time.
 * @param {string}      empty Text when there is no time.
 * @return {string} Formatted time.
 */
export function formatDateTime( iso, empty ) {
	if ( ! iso ) {
		return empty;
	}
	const date = new Date( iso );
	if ( Number.isNaN( date.getTime() ) ) {
		return iso;
	}
	return new Intl.DateTimeFormat( undefined, {
		dateStyle: 'medium',
		timeStyle: 'short',
	} ).format( date );
}

/**
 * Whole number for display, or "Unknown".
 *
 * @param {number|null} value Number.
 * @return {string} Formatted number.
 */
export function formatCount( value ) {
	return 'number' === typeof value
		? new Intl.NumberFormat().format( value )
		: __( 'Unknown', 'qonnect-for-kobotoolbox' );
}

/**
 * Name of a form language. Forms without translations have one language,
 * keyed "default" by the server.
 *
 * @param {string} language Language key, e.g. "Hausa (ha)".
 * @return {string} Display name.
 */
export function languageName( language ) {
	return 'default' === language
		? __( 'Default', 'qonnect-for-kobotoolbox' )
		: language;
}

/**
 * A field's label in a language, falling back to any label, then its name
 * (the same order as the server, FR-48).
 *
 * @param {{name: string, labels: Object<string, string>}} field    Field.
 * @param {string|null}                                    language Language key.
 * @return {string} Label.
 */
export function fieldLabel( field, language ) {
	const labels = field.labels || {};
	if ( language && labels[ language ] ) {
		return labels[ language ];
	}
	const any = Object.values( labels ).find( ( label ) => !! label );
	return any || field.name;
}
