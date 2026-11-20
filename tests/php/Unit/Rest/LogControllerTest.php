<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Rest;

use Brain\Monkey\Functions;
use Qonnect\Kobo\Rest\LogController as L;
use Qonnect\Kobo\Support\Capabilities;
use Qonnect\Kobo\Support\DebugLog;
use Qonnect\Kobo\Tests\Support\FixedClock;
use Qonnect\Kobo\Tests\Support\InMemoryOptions;
use Qonnect\Kobo\Tests\Support\InMemoryWpdb;
use Qonnect\Kobo\Tests\Unit\TestCase;

/**
 * GET, PUT and DELETE /log (NFR-12; SEC-08).
 */
final class LogControllerTest extends TestCase {

	use InMemoryOptions;

	private const NONCE = 'good-nonce';

	private InMemoryWpdb $wpdb;
	private DebugLog $log;

	/** @var array<string, bool> */
	private array $caps = [ Capabilities::MANAGE => true ];

	protected function setUp(): void {
		parent::setUp();
		$this->wpdb = new InMemoryWpdb();
		$this->stubOptions( $this->wpdb );
		$this->log = new DebugLog( $this->wpdb, new FixedClock() );
		Functions\when( 'current_user_can' )->alias( fn( string $cap ): bool => $this->caps[ $cap ] ?? false );
		Functions\when( 'wp_verify_nonce' )->alias( static fn( $nonce, $action ) => self::NONCE === $nonce && 'wp_rest' === $action ? 1 : false );
		Functions\when( 'rest_authorization_required_code' )->justReturn( 403 );
	}

	/**
	 * @param array<string, mixed> $params
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function call( string $handler, array $params = [], ?string $nonce = self::NONCE ) {
		$controller = new L( $this->log );
		$request    = new \WP_REST_Request( 'PUT', '/qonnect/v1/log' );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		if ( null !== $nonce ) {
			$request->set_header( 'X-WP-Nonce', $nonce );
		}
		$allowed = $controller->canManage( $request );
		return true === $allowed ? $controller->{$handler}( $request ) : $allowed;
	}

	/**
	 * @param mixed $result
	 * @return array<string, mixed>
	 */
	private static function body( $result ): array {
		self::assertInstanceOf( \WP_REST_Response::class, $result, $result instanceof \WP_Error ? $result->get_error_code() : '' );
		self::assertSame( 200, $result->get_status() );
		return (array) json_decode( (string) json_encode( $result->get_data() ), true );
	}

	public function test_sec08_the_log_needs_manage_and_a_nonce(): void {
		$routes = [];
		Functions\expect( 'register_rest_route' )->once()->andReturnUsing(
			static function ( string $ns, string $route, array $args ) use ( &$routes ): bool {
				$routes = array_column( $args, 'methods' );
				foreach ( $args as $handler ) {
					self::assertSame( 'canManage', $handler['permission_callback'][1] );
				}
				return true;
			}
		);
		( new L( $this->log ) )->registerRoutes();
		self::assertSame( [ 'GET', 'PUT, PATCH', 'DELETE' ], $routes );

		$this->caps = [ 'edit_posts' => true ];
		foreach ( [ 'show', 'update', 'clear' ] as $handler ) {
			$error = $this->call( $handler );
			self::assertInstanceOf( \WP_Error::class, $error );
			self::assertSame( L::E_FORBIDDEN, $error->get_error_code() );
		}
		$this->caps = [ Capabilities::MANAGE => true ];
		$error      = $this->call( 'show', [], 'stale' );
		self::assertInstanceOf( \WP_Error::class, $error );
		self::assertSame( L::E_BAD_NONCE, $error->get_error_code() );
	}

	public function test_nfr12_off_by_default_switch_on_view_and_clear(): void {
		$body = self::body( $this->call( 'show' ) );
		self::assertFalse( $body['enabled'] );
		self::assertSame( 0, $body['count'] );
		self::assertSame( DebugLog::MAX_ROWS, $body['max'] );

		self::assertTrue( self::body( $this->call( 'update', [ 'enabled' => true ] ) )['enabled'] );
		$this->log->log( 'warning', 'sync', 'Form 3 sync stopped (timeout).', 3 );

		$body = self::body( $this->call( 'show' ) );
		self::assertSame( 1, $body['count'] );
		self::assertSame( 'Form 3 sync stopped (timeout).', $body['entries'][0]['message'] );
		self::assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) $body['entries'][0]['created_at'] );

		$cleared = self::body( $this->call( 'clear' ) );
		self::assertSame( 1, $cleared['cleared'] );
		self::assertSame( [], $cleared['entries'] );
		self::assertTrue( $cleared['enabled'], 'Clearing keeps the setting' );

		self::assertFalse( self::body( $this->call( 'update', [ 'enabled' => 'false' ] ) )['enabled'] );
	}

	public function test_enabled_must_be_a_boolean(): void {
		foreach ( [ null, 'yes', 2 ] as $bad ) {
			$error = $this->call( 'update', [ 'enabled' => $bad ] );
			self::assertInstanceOf( \WP_Error::class, $error );
			self::assertSame( L::E_LOG_INVALID, $error->get_error_code() );
		}
	}
}
