<?php
/**
 * Suggested text for the site's privacy policy.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the plugin's section to Settings, Privacy, "Policy guide" through
 * wp_add_privacy_policy_content(), so the site owner (the data controller)
 * can copy it into the policy. It covers what the plugin stores and the
 * requests a visitor's browser makes to others: KoboToolbox's form server
 * for an embedded form, and the map tile provider (OpenStreetMap unless the
 * site set its own). Runs on admin_init.
 */
final class PrivacyPolicy {

	/**
	 * Registers the text.
	 */
	public function register(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content( 'Qonnect for KoboToolbox', wp_kses_post( wpautop( self::text(), false ) ) );
	}

	/**
	 * The suggested text (HTML, with headings as paragraphs of strong text).
	 */
	public static function text(): string {
		$parts = [
			'<strong>' . __( 'Survey data from KoboToolbox', 'qonnect-for-kobotoolbox' ) . '</strong>',
			__( 'This site copies answers to some KoboToolbox survey questions into its own database, so it can show them on its pages. Only the questions the site administrator chose to share are copied; all other answers stay in KoboToolbox. For each copied submission the site also keeps its KoboToolbox ID, submission time and validation status. When the administrator publishes a form, its shared answers can be read by anyone visiting pages that show them, or through the site\'s data API. Deleting the copy on this site does not delete anything in KoboToolbox.', 'qonnect-for-kobotoolbox' ),
			'<strong>' . __( 'Forms embedded from KoboToolbox', 'qonnect-for-kobotoolbox' ) . '</strong>',
			__( 'When a page shows a survey form, your browser loads that form directly from the KoboToolbox form server (Enketo). What you enter there is sent to KoboToolbox, not to this site, and KoboToolbox receives your IP address and browser details. Its own privacy policy applies.', 'qonnect-for-kobotoolbox' ),
			'<strong>' . __( 'Maps', 'qonnect-for-kobotoolbox' ) . '</strong>',
			__( 'When a page shows a map, your browser downloads the map images (tiles) from the map tile provider, OpenStreetMap unless this site chose another. The provider receives your IP address and browser details and the area of the map you look at. OpenStreetMap\'s privacy policy is at https://osmfoundation.org/wiki/Privacy_Policy.', 'qonnect-for-kobotoolbox' ),
			'<strong>' . __( 'Limiting requests', 'qonnect-for-kobotoolbox' ) . '</strong>',
			__( 'To protect the site, the number of requests for survey data from one visitor is counted for one minute. Only a salted one-way hash of the IP address is kept for that minute; the address itself is not stored.', 'qonnect-for-kobotoolbox' ),
		];
		return implode( "\n\n", $parts );
	}
}
