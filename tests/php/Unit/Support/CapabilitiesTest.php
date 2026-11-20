<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Support;

use Brain\Monkey\Functions;
use Qonnect\Kobo\Support\Capabilities;
use Qonnect\Kobo\Tests\Unit\TestCase;

final class CapabilitiesTest extends TestCase {

	/** @var array<string, \WP_Role> */
	private array $roles;

	protected function setUp(): void {
		parent::setUp();
		$this->roles           = [
			'administrator' => new \WP_Role( 'administrator', [ 'manage_options' => true ] ),
			'editor'        => new \WP_Role( 'editor', [ 'edit_posts' => true ] ),
		];
		$wpRoles               = new \stdClass();
		$wpRoles->role_objects = $this->roles;
		Functions\when( 'wp_roles' )->justReturn( $wpRoles );
	}

	public function test_fr70_grants_manage_capability_to_roles_with_manage_options(): void {
		( new Capabilities() )->grant();

		self::assertTrue( $this->roles['administrator']->has_cap( Capabilities::MANAGE ) );
		self::assertFalse( $this->roles['editor']->has_cap( Capabilities::MANAGE ) );
	}

	public function test_revoke_removes_capability_from_every_role(): void {
		$this->roles['editor']->add_cap( Capabilities::MANAGE );
		( new Capabilities() )->grant();
		( new Capabilities() )->revoke();

		self::assertFalse( $this->roles['administrator']->has_cap( Capabilities::MANAGE ) );
		self::assertFalse( $this->roles['editor']->has_cap( Capabilities::MANAGE ) );
	}
}
