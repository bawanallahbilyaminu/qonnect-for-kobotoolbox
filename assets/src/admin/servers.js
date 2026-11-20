/**
 * Kobo server choices for the connection forms. Other servers (self-hosted,
 * or humanitarian instances) are entered as a custom URL; the plugin checks
 * every address server-side before using it (SEC-13).
 */
import { __ } from '@wordpress/i18n';

export const SERVERS = {
	global: 'https://kf.kobotoolbox.org',
	eu: 'https://eu.kobotoolbox.org',
};

/**
 * Radio options for the server field.
 *
 * @return {Array<{label: string, value: string}>} Options.
 */
export function serverOptions() {
	return [
		{
			label: __(
				'Global (kf.kobotoolbox.org)',
				'qonnect-for-kobotoolbox'
			),
			value: 'global',
		},
		{
			label: __(
				'European Union (eu.kobotoolbox.org)',
				'qonnect-for-kobotoolbox'
			),
			value: 'eu',
		},
		{
			label: __( 'Custom URL', 'qonnect-for-kobotoolbox' ),
			value: 'custom',
		},
	];
}

/**
 * The radio choice and custom URL for a saved server address.
 *
 * @param {string} url Saved server URL.
 * @return {{ choice: string, custom: string }} Choice and custom URL.
 */
export function choiceFor( url ) {
	const match = Object.keys( SERVERS ).find(
		( key ) => SERVERS[ key ] === url
	);
	return match
		? { choice: match, custom: '' }
		: { choice: 'custom', custom: url || '' };
}

/**
 * Server URL from a choice and the custom field.
 *
 * @param {string} choice Radio value.
 * @param {string} custom Custom URL.
 * @return {string} URL to send.
 */
export function urlFor( choice, custom ) {
	return SERVERS[ choice ] || custom.trim();
}

/**
 * Host name for display, e.g. "kf.kobotoolbox.org".
 *
 * @param {string} url Server URL.
 * @return {string} Host, or the URL when it cannot be parsed.
 */
export function hostOf( url ) {
	try {
		return new URL( url ).host;
	} catch {
		return url;
	}
}
