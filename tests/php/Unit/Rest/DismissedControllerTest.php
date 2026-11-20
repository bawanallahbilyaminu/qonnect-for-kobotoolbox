<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Rest;

use Brain\Monkey\Functions;
use Qonnect\Kobo\Rest\DismissedController;
use Qonnect\Kobo\Tests\Unit\TestCase;

/**
 * Boxes the current user has dismissed (the Status page's information box),
 * in their user meta.
 */
final class DismissedControllerTest extends TestCase {

	/** @var array<string, mixed> */
	private array $meta = [];

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'get_user_meta' )->alias( fn( int $user, string $key ) => 7 === $user ? ( $this->meta[ $key ] ?? '' ) : '' );
		Functions\when( 'update_user_meta' )->alias(
			function ( int $user, string $key, $value ): bool {
				$this->meta[ $key ] = $value;
				return true;
			}
		);
	}

	/**
	 * @param array<string, mixed> $params
	 * @return \WP_REST_Request<array<string, mixed>>
	 */
	private static function request( array $params = [] ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'POST', '/qonnect/v1/dismissed' );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return $request;
	}

	public function test_the_info_box_is_dismissed_for_the_current_user_only(): void {
		$controller = new DismissedController();
		self::assertSame( [ 'dismissed' => [] ], $controller->list()->get_data() );

		$response = $controller->dismiss( self::request( [ 'id' => 'info-box' ] ) );
		self::assertInstanceOf( \WP_REST_Response::class, $response );
		self::assertSame( [ 'info-box' ], $this->meta[ DismissedController::META ] );
		self::assertSame( [ 'dismissed' => [ 'info-box' ] ], $controller->list()->get_data() );

		$controller->dismiss( self::request( [ 'id' => 'info-box' ] ) );
		self::assertSame( [ 'info-box' ], $this->meta[ DismissedController::META ], 'Saved once' );
	}

	public function test_unknown_boxes_are_refused(): void {
		$response = ( new DismissedController() )->dismiss( self::request( [ 'id' => 'anything' ] ) );

		self::assertInstanceOf( \WP_Error::class, $response );
		self::assertSame( DismissedController::E_INVALID, $response->get_error_code() );
		self::assertSame( [], $this->meta );
	}

	public function test_sec08_needs_qonnect_manage_and_a_nonce(): void {
		Functions\when( 'current_user_can' )->alias( static fn( string $cap ): bool => 'qonnect_manage' === $cap );
		Functions\when( 'wp_verify_nonce' )->justReturn( 1 );
		Functions\when( 'rest_authorization_required_code' )->justReturn( 403 );
		$controller = new DismissedController();
		$request    = self::request();
		$request->set_header( 'X-WP-Nonce', 'synthetic' );
		self::assertTrue( $controller->canManage( $request ) );

		Functions\when( 'current_user_can' )->justReturn( false );
		self::assertInstanceOf( \WP_Error::class, $controller->canManage( $request ) );
	}
}
