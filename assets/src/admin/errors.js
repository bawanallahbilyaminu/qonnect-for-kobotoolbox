/**
 * Plain-language messages for the stable error codes of the qonnect/v1
 * routes, plus the codes apiFetch itself uses.
 * Each entry may name the form field it belongs to, so the message can be
 * shown inline under that field. More messages can be added through the
 * `qonnect.admin.messages` extension point (extend.js).
 */
import { __, sprintf } from '@wordpress/i18n';
import { extended } from './extend';

/**
 * Message factories by code. Functions receive the error's `data`.
 */
const MESSAGES = {
	// Access.
	qonnect_forbidden: () =>
		__(
			'You do not have permission to manage Kobo connections.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_bad_nonce: () =>
		__(
			'Your session has expired. Reload the page and try again.',
			'qonnect-for-kobotoolbox'
		),
	rest_cookie_invalid_nonce: () =>
		__(
			'Your session has expired. Reload the page and try again.',
			'qonnect-for-kobotoolbox'
		),

	// Connections.
	qonnect_connection_not_found: () =>
		__(
			'That connection no longer exists. Reload the page.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_connection_id_invalid: () =>
		__( 'Choose a connection.', 'qonnect-for-kobotoolbox' ),
	qonnect_name_required: () =>
		__( 'Enter a name for this connection.', 'qonnect-for-kobotoolbox' ),
	qonnect_name_too_long: () =>
		__(
			'The name can be at most 100 characters.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_token_required: () =>
		__( 'Paste your Kobo API token.', 'qonnect-for-kobotoolbox' ),
	qonnect_token_malformed: () =>
		__(
			'That does not look like a Kobo API token. Copy it again from your Kobo account settings.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_invalid_token: () =>
		__(
			'Kobo did not accept this token. Create a new one in Kobo under Account Settings → Security and paste it here.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_needs_reauth: () =>
		__( 'Your token needs to be re-entered.', 'qonnect-for-kobotoolbox' ),
	qonnect_encryption_unavailable: () =>
		__(
			'Tokens cannot be stored safely on this site. Ask your host to check that the WordPress security keys (AUTH_KEY and SECURE_AUTH_SALT) are set in wp-config.php.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_save_failed: () =>
		__(
			'The change could not be saved. Try again.',
			'qonnect-for-kobotoolbox'
		),

	// Server address.
	qonnect_server_url_invalid: () =>
		__(
			'Enter the server address, for example https://kf.kobotoolbox.org.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_server_url_insecure: () =>
		__(
			'The server address must start with https://.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_server_url_private: () =>
		__(
			'This address points to a local or private network, which is not allowed. For a self-hosted Kobo server on a private network, your site administrator can add QONNECT_ALLOW_PRIVATE_SERVERS to wp-config.php.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_server_url_port: () =>
		__(
			'Public Kobo servers must use the standard https port.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_server_unresolvable: () =>
		__(
			'We could not find a server with that name. Check the address.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_not_kobo: () =>
		__(
			'This address does not look like a KoboToolbox server.',
			'qonnect-for-kobotoolbox'
		),

	// Talking to Kobo.
	qonnect_server_unreachable: () =>
		__(
			'We could not reach the Kobo server. Check the address and that your site can connect to the internet, then try again.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_server_timeout: () =>
		__(
			'The Kobo server did not answer in time. Try again in a minute.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_server_error: () =>
		__(
			'The Kobo server reported a problem. Try again in a few minutes.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_rate_limited: ( data ) =>
		data && data.retry_after
			? sprintf(
					/* translators: %d: number of seconds. */
					__(
						'Kobo asked us to slow down. Try again in %d seconds.',
						'qonnect-for-kobotoolbox'
					),
					data.retry_after
				)
			: __(
					'Kobo asked us to slow down. Try again shortly.',
					'qonnect-for-kobotoolbox'
				),
	qonnect_kobo_error: () =>
		__(
			'Kobo returned an unexpected error. Try again later.',
			'qonnect-for-kobotoolbox'
		),

	// Forms.
	qonnect_asset_uid_invalid: () =>
		__( 'Choose a form from the list.', 'qonnect-for-kobotoolbox' ),
	qonnect_asset_not_found: () =>
		__(
			'That form was not found in Kobo. It may have been deleted, or this account cannot see it.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_not_a_form: () =>
		__(
			'This Kobo item is a library item, not a form.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_form_not_deployed: () =>
		__(
			'This form is not deployed in Kobo yet. Deploy it in Kobo, then try again.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_form_not_found: () =>
		__(
			'That form is not registered on this site.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_policies_invalid: () =>
		__(
			'The field choices could not be read. Reload the page and try again.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_unknown_field: () =>
		__(
			'Some fields are no longer in this form. Re-import the form and try again.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_policy_invalid: () =>
		__(
			'Each field must be shared or not shared.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_sensitive_unconfirmed: () =>
		__(
			'Some fields may contain personal data. Confirm that you want to share them.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_setting_invalid: () =>
		__(
			'One of the settings has a value that is not allowed.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_aggregate_only: () =>
		__(
			'This form shares only summary counts, so its submissions cannot be shown here.',
			'qonnect-for-kobotoolbox'
		),

	qonnect_exact_groups_unconfirmed: () =>
		__(
			'This form shares only summary counts. Confirm that its filtered counts may show exact small groups.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_dismiss_invalid: () =>
		__(
			'That box cannot be dismissed. Reload the page and try again.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_log_invalid: () =>
		__(
			'The debug log setting could not be read. Reload the page and try again.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_publish_invalid: () =>
		__(
			'The publish setting could not be read. Reload the page and try again.',
			'qonnect-for-kobotoolbox'
		),

	// Sync and stored data.
	qonnect_sync_running: () =>
		__(
			'A sync of this form is running. Try again in a few minutes.',
			'qonnect-for-kobotoolbox'
		),

	// Public data routes (blocks and shortcodes).
	qonnect_field_not_shared: () =>
		__(
			'Some requested fields are not shared on this site.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_too_many_fields: () =>
		__(
			'Too many fields were requested. Choose fewer fields.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_sort_invalid: () =>
		__(
			'This table cannot be sorted by that field.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_filter_invalid: () =>
		__(
			'This table cannot be filtered by that field.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_date_invalid: () =>
		__(
			'The date range is not valid. Use dates in year, month, day order.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_search_unavailable: () =>
		__(
			'Search is unavailable until the next sync finishes.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_geo_unavailable: () =>
		__(
			'This form has no shared location field, so it cannot be shown on a map.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_geo_pending: () =>
		__(
			'The map will be available after the next sync.',
			'qonnect-for-kobotoolbox'
		),
	qonnect_bbox_invalid: () =>
		__( 'The map area is not valid.', 'qonnect-for-kobotoolbox' ),
	qonnect_too_many_requests: ( data ) =>
		data && data.retry_after
			? sprintf(
					/* translators: %d: number of seconds. */
					__(
						'Too many requests. Try again in %d seconds.',
						'qonnect-for-kobotoolbox'
					),
					data.retry_after
				)
			: __(
					'Too many requests. Try again shortly.',
					'qonnect-for-kobotoolbox'
				),

	// apiFetch and core REST.
	fetch_error: () =>
		__(
			'Your browser could not reach this site. Check your internet connection and try again.',
			'qonnect-for-kobotoolbox'
		),
	invalid_json: () =>
		__(
			'The site sent an unexpected response. Reload the page and try again.',
			'qonnect-for-kobotoolbox'
		),
	rest_no_route: () =>
		__(
			'The site did not recognise this request. Check that the Qonnect plugin is active and up to date.',
			'qonnect-for-kobotoolbox'
		),
};

/**
 * Form field each code belongs to, for inline display.
 */
const FIELDS = {
	qonnect_name_required: 'name',
	qonnect_name_too_long: 'name',
	qonnect_token_required: 'token',
	qonnect_token_malformed: 'token',
	qonnect_invalid_token: 'token',
	qonnect_server_url_invalid: 'server',
	qonnect_server_url_insecure: 'server',
	qonnect_server_url_private: 'server',
	qonnect_server_url_port: 'server',
	qonnect_server_unresolvable: 'server',
	qonnect_not_kobo: 'server',
};

/**
 * Codes with a dedicated message (exported for tests).
 */
export const KNOWN_CODES = Object.keys( MESSAGES );

/**
 * Turns an apiFetch rejection into a message for the admin.
 *
 * @param {unknown} error Rejection value: a WP REST error ({ code, message, data }) or anything else.
 * @return {{ code: string, message: string, field: (string|null) }} Message and the field it belongs to.
 */
export function describeError( error ) {
	const code =
		error && typeof error.code === 'string' ? error.code : 'unknown';
	const messages = { ...extended( 'messages', {} ), ...MESSAGES };
	const factory =
		'function' === typeof messages[ code ] ? messages[ code ] : null;
	if ( factory ) {
		return {
			code,
			// The server's own message is the second argument (already translated).
			message: factory(
				error.data,
				typeof error.message === 'string' ? error.message : ''
			),
			field: FIELDS[ code ] || null,
		};
	}
	return {
		code,
		message: sprintf(
			/* translators: %s: error code, for support. */
			__(
				'Something went wrong (%s). Try again, and contact support if it keeps happening.',
				'qonnect-for-kobotoolbox'
			),
			code
		),
		field: null,
	};
}
