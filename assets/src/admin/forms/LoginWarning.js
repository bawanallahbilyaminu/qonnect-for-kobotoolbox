/**
 * FR-25: whether visitors can submit an embedded form without a Kobo login.
 * The server applies the rule (Forms\EmbedAccess) and sends
 * login_warning; this only puts it in plain words.
 */
import { createElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { ExternalLink } from '@wordpress/components';

export const WARNING_NONE = 'none';
export const WARNING_REQUIRED = 'login_required';
export const WARNING_POSSIBLE = 'login_possible';

/**
 * Kobo's own help page for the project setting.
 */
export const ANONYMOUS_HELP_URL =
	'https://support.kobotoolbox.org/project_sharing_settings.html#allowing-submissions-without-authentication';

/**
 * Short status for a table cell.
 *
 * @param {string} warning login_warning value.
 * @return {string} Status.
 */
export function loginStatus( warning ) {
	switch ( warning ) {
		case WARNING_REQUIRED:
			return __(
				'Visitors must log in to Kobo',
				'qonnect-for-kobotoolbox'
			);
		case WARNING_POSSIBLE:
			return __(
				'Visitors may have to log in to Kobo',
				'qonnect-for-kobotoolbox'
			);
		default:
			return __( 'Anyone can submit', 'qonnect-for-kobotoolbox' );
	}
}

/**
 * Explanation for a warning, or null when there is none.
 *
 * @param {string} warning login_warning value.
 * @return {string|null} Explanation.
 */
export function loginExplanation( warning ) {
	switch ( warning ) {
		case WARNING_REQUIRED:
			return __(
				'This form accepts submissions only from people logged in to Kobo, so visitors to your site would see a Kobo login screen instead of the form. In Kobo, turn on "Allow submissions to this form without a username and password" for the project, then refresh the form here.',
				'qonnect-for-kobotoolbox'
			);
		case WARNING_POSSIBLE:
			return __(
				'Qonnect could not confirm that visitors can submit this form without logging in to Kobo. If visitors see a Kobo login screen, turn on "Allow submissions to this form without a username and password" for the project in Kobo.',
				'qonnect-for-kobotoolbox'
			);
		default:
			return null;
	}
}

/**
 * Help link to Kobo's instructions.
 */
export function AnonymousHelpLink() {
	return (
		<ExternalLink href={ ANONYMOUS_HELP_URL }>
			{ __(
				'How to allow submissions without a login in Kobo',
				'qonnect-for-kobotoolbox'
			) }
		</ExternalLink>
	);
}

/**
 * The explanation and help link, for a warning; nothing otherwise.
 *
 * @param {Object} props
 * @param {string} props.warning login_warning value.
 */
export default function LoginWarning( { warning } ) {
	const explanation = loginExplanation( warning );
	if ( ! explanation ) {
		return null;
	}
	return (
		<div className="qonnect-login-warning">
			<p>{ explanation }</p>
			<p>
				<AnonymousHelpLink />
			</p>
		</div>
	);
}
