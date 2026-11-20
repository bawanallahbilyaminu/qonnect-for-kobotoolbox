<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Admin;

use Brain\Monkey\Functions;
use Qonnect\Kobo\Admin\PrivacyPolicy;
use Qonnect\Kobo\Tests\Unit\TestCase;

/**
 * The suggested privacy policy text (FR-54; NFR-07): stored submissions,
 * the embedded Kobo form, map tiles from OpenStreetMap, and the rate limit.
 */
final class PrivacyPolicyTest extends TestCase {

	public function test_it_registers_the_plugins_section_of_the_policy_guide(): void {
		Functions\when( 'wpautop' )->returnArg();
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\expect( 'wp_add_privacy_policy_content' )->once()->with( 'Qonnect for KoboToolbox', PrivacyPolicy::text() );

		( new PrivacyPolicy() )->register();
	}

	public function test_the_text_covers_stored_answers_the_embed_and_map_tiles(): void {
		$text = PrivacyPolicy::text();
		foreach ( [
			'copies answers to some KoboToolbox survey questions',
			'Only the questions the site administrator chose to share are copied',
			'does not delete anything in KoboToolbox',
			'loads that form directly from the KoboToolbox form server',
			'OpenStreetMap unless this site chose another',
			'receives your IP address',
			'osmfoundation.org/wiki/Privacy_Policy',
			'salted one-way hash of the IP address',
		] as $needle ) {
			self::assertStringContainsString( $needle, $text );
		}
	}
}
