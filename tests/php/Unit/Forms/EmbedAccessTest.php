<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Forms;

use Qonnect\Kobo\Forms\EmbedAccess;
use Qonnect\Kobo\Kobo\Dto\Asset;
use Qonnect\Kobo\Tests\Unit\TestCase;

/**
 * FR-25 login-warning rule, as a real KoboToolbox account behaves, and how Asset reads the
 * anonymous grant from Kobo's permissions list.
 */
final class EmbedAccessTest extends TestCase {

	/**
	 * @return array<string, array{0: bool|null, 1: bool|null, 2: string}>
	 */
	public static function rule(): array {
		return [
			'require_auth, no anonymous grant'     => [ true, false, EmbedAccess::WARNING_REQUIRED ],
			'require_auth, anonymous grant'        => [ true, true, EmbedAccess::WARNING_NONE ],
			'no require_auth, no grant'            => [ false, false, EmbedAccess::WARNING_NONE ],
			'no require_auth, grant'               => [ false, true, EmbedAccess::WARNING_NONE ],
			'require_auth unknown, no grant'       => [ null, false, EmbedAccess::WARNING_POSSIBLE ],
			'require_auth unknown, grant'          => [ null, true, EmbedAccess::WARNING_NONE ],
			'require_auth, permissions unknown'    => [ true, null, EmbedAccess::WARNING_POSSIBLE ],
			'no require_auth, permissions unknown' => [ false, null, EmbedAccess::WARNING_NONE ],
			'both unknown'                         => [ null, null, EmbedAccess::WARNING_POSSIBLE ],
		];
	}

	/**
	 * @dataProvider rule
	 */
	public function test_fr25_login_warning_needs_both_facts( ?bool $requireAuth, ?bool $anonymous, string $warning ): void {
		$access = new EmbedAccess( $requireAuth, $anonymous );

		self::assertSame( $warning, $access->loginWarning() );
		self::assertSame( $access->toArray(), EmbedAccess::fromArray( $access->toArray() )->toArray(), 'Round-trips through storage' );
	}

	public function test_fr25_require_auth_alone_never_warns_when_the_form_allows_anonymous(): void {
		// As on a real account: require_auth true, the form grants add_submissions.
		self::assertSame( EmbedAccess::WARNING_NONE, ( new EmbedAccess( true, true ) )->loginWarning() );
	}

	/**
	 * @param array<int, array<string, mixed>>|null $permissions
	 */
	private static function asset( ?array $permissions ): Asset {
		$data = [
			'uid'        => 'aPermFixture000000001',
			'asset_type' => 'survey',
		];
		if ( null !== $permissions ) {
			$data['permissions'] = $permissions;
		}
		return Asset::fromArray( $data );
	}

	/**
	 * Entry in the recorded shape: API URLs ending in ?format=json.
	 *
	 * @return array<string, string>
	 */
	private static function perm( string $user, string $codename ): array {
		$base = 'https://kf.mock-kobo.test/api/v2';
		return [
			'url'        => $base . '/assets/aPermFixture000000001/permission-assignments/pX/?format=json',
			'user'       => $base . '/users/' . $user . '/?format=json',
			'permission' => $base . '/permissions/' . $codename . '/?format=json',
			'label'      => 'Synthetic',
		];
	}

	public function test_anonymous_add_submissions_is_read_from_url_paths(): void {
		self::assertTrue( self::asset( [ self::perm( 'synthetic_user', 'view_asset' ), self::perm( 'AnonymousUser', 'add_submissions' ) ] )->allowsAnonymousSubmissions() );
	}

	public function test_other_anonymous_permissions_or_owner_grants_do_not_count(): void {
		self::assertFalse( self::asset( [ self::perm( 'AnonymousUser', 'view_asset' ) ] )->allowsAnonymousSubmissions() );
		self::assertFalse( self::asset( [ self::perm( 'synthetic_user', 'add_submissions' ) ] )->allowsAnonymousSubmissions() );
		self::assertFalse( self::asset( [ self::perm( 'NotAnonymousUser', 'add_submissions' ) ] )->allowsAnonymousSubmissions() );
		self::assertFalse( self::asset( [] )->allowsAnonymousSubmissions() );
	}

	public function test_missing_permissions_list_means_unknown(): void {
		self::assertNull( self::asset( null )->allowsAnonymousSubmissions() );
	}

	public function test_malformed_entries_are_ignored(): void {
		$asset = self::asset( [ [ 'user' => 42 ], [ 'permission' => 'x' ], self::perm( 'AnonymousUser', 'add_submissions' ) ] );

		self::assertTrue( $asset->allowsAnonymousSubmissions() );
	}
}
