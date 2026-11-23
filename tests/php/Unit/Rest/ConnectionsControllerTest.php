<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Rest;

use Brain\Monkey\Functions;
use Qonnect\Kobo\Connections\Connection;
use Qonnect\Kobo\Connections\ConnectionRemover;
use Qonnect\Kobo\Connections\ConnectionRepository;
use Qonnect\Kobo\Connections\TokenCipher;
use Qonnect\Kobo\Database\Transaction;
use Qonnect\Kobo\Forms\FieldPolicyRepository;
use Qonnect\Kobo\Forms\FormRepository;
use Qonnect\Kobo\Kobo\ClientFactory;
use Qonnect\Kobo\Kobo\Exceptions\TransportException;
use Qonnect\Kobo\Kobo\Http\HttpResponse;
use Qonnect\Kobo\Kobo\Http\HttpTransport;
use Qonnect\Kobo\Kobo\Http\ServerUrlPolicy;
use Qonnect\Kobo\Privacy\Policy;
use Qonnect\Kobo\Rest\ConnectionsController as C;
use Qonnect\Kobo\Store\SubmissionRepository;
use Qonnect\Kobo\Support\CacheVersion;
use Qonnect\Kobo\Support\Capabilities;
use Qonnect\Kobo\Tests\Support\FakeResolver;
use Qonnect\Kobo\Tests\Support\InMemoryOptions;
use Qonnect\Kobo\Tests\Support\InMemoryWpdb;
use Qonnect\Kobo\Tests\Support\InProcessTransport;
use Qonnect\Kobo\Tests\Support\RecordingLogger;
use Qonnect\Kobo\Tests\Unit\TestCase;

/**
 * /qonnect/v1/connections routes (FR-01–FR-03, FR-05; SEC-02, SEC-08, SEC-13).
 */
final class ConnectionsControllerTest extends TestCase {

	use InMemoryOptions;

	private const TOKEN  = 'Qx7Zp4Lm9Rt2Kw8Vb3Nj6Hc5';
	private const SERVER = 'https://mock-kobo.test';
	private const NONCE  = 'good-nonce';
	private const TABLE  = 'wp_qonnect_connections';
	private const KEYS   = [ 'id', 'name', 'server_url', 'kobo_username', 'status', 'created_at', 'updated_at', 'verified_at' ];

	private InMemoryWpdb $wpdb;
	private FakeResolver $resolver;
	private InProcessTransport $http;
	private RecordingLogger $log;
	private bool $canManage = true;

	protected function setUp(): void {
		parent::setUp();
		if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
			self::markTestSkipped( 'sodium is not available in this PHP build.' );
		}
		$this->wpdb     = new InMemoryWpdb();
		$this->resolver = new FakeResolver();
		$this->http     = new InProcessTransport();
		$this->log      = new RecordingLogger();
		$this->stubOptions( $this->wpdb );

		Functions\when( 'current_user_can' )->alias( fn( string $cap ): bool => Capabilities::MANAGE === $cap && $this->canManage );
		Functions\when( 'wp_verify_nonce' )->alias( static fn( $nonce, $action ) => self::NONCE === $nonce && 'wp_rest' === $action ? 1 : false );
		Functions\when( 'rest_authorization_required_code' )->justReturn( 403 );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $text ): string => trim( (string) preg_replace( '/\s+/', ' ', strip_tags( (string) $text ) ) ) );
	}

	private static function cipher( string $salt = 'synthetic-secure-auth-salt-rest-0123456789' ): TokenCipher {
		return TokenCipher::fromSalts( 'synthetic-auth-key-rest-abcdefghijklmnopqrstuvwxyz', $salt );
	}

	private function repo( ?TokenCipher $cipher = null ): ConnectionRepository {
		return new ConnectionRepository( $this->wpdb, $cipher ?? self::cipher() );
	}

	private function controller( ?TokenCipher $cipher = null, ?HttpTransport $http = null, bool $allowPrivate = false ): C {
		$repo = $this->repo( $cipher );
		return new C(
			$repo,
			new ClientFactory( $http ?? $this->http, $this->log ),
			new ServerUrlPolicy( $this->resolver, $allowPrivate ),
			new ConnectionRemover( $repo, new FormRepository( $this->wpdb ), new FieldPolicyRepository( $this->wpdb ), new Transaction( $this->wpdb ), new SubmissionRepository( $this->wpdb, new Policy(), new Transaction( $this->wpdb ) ), new CacheVersion( $this->wpdb ) )
		);
	}

	/**
	 * @param array<string, mixed> $params
	 * @return \WP_REST_Request<array<string, mixed>>
	 */
	private static function request( string $method, array $params = [], ?string $nonce = self::NONCE ): \WP_REST_Request {
		$request = new \WP_REST_Request( $method, '/qonnect/v1/connections' );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		if ( null !== $nonce ) {
			$request->set_header( 'X-WP-Nonce', $nonce );
		}
		return $request;
	}

	/**
	 * Runs a handler the way the REST server does: permission first.
	 *
	 * @param array<string, mixed> $params
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function call( string $handler, array $params = [], ?C $controller = null, string $method = 'POST' ) {
		$controller = $controller ?? $this->controller();
		$request    = self::request( $method, $params );
		$allowed    = $controller->canManage( $request );
		if ( true !== $allowed ) {
			return $allowed;
		}
		$result = $controller->{$handler}( $request );
		self::assertNoSecrets( $result );
		return $result;
	}

	/**
	 * SEC-02: no response or error carries the token, part of it, or its ciphertext.
	 *
	 * @param mixed  $result Handler result.
	 * @param string $token  Token used in the request.
	 */
	private static function assertNoSecrets( $result, string $token = self::TOKEN ): void {
		$body = $result instanceof \WP_Error
			? (string) json_encode( [ $result->get_error_code(), $result->get_error_message(), $result->get_error_data() ] )
			: (string) json_encode( $result instanceof \WP_REST_Response ? $result->get_data() : $result );
		// Fragments of the token are checked for the distinctive test token;
		// mock control tokens such as "invalid-token" share words with messages.
		$fragments = self::TOKEN === $token ? [ substr( $token, 0, 8 ), substr( $token, -8 ), substr( $token, -4 ) ] : [];
		foreach ( array_merge( [ $token, '"v1:', 'token_cipher' ], $fragments ) as $secret ) {
			self::assertStringNotContainsString( $secret, $body, 'Response leaks ' . $secret );
		}
	}

	/**
	 * @param mixed $result
	 */
	private static function assertError( $result, string $code, int $status ): \WP_Error {
		self::assertInstanceOf( \WP_Error::class, $result, 'Expected ' . $code );
		self::assertSame( $code, $result->get_error_code() );
		$data = $result->get_error_data();
		self::assertIsArray( $data );
		self::assertSame( $status, $data['status'] );
		return $result;
	}

	/**
	 * @param mixed $result
	 * @return array<string, mixed>
	 */
	private static function assertConnection( $result, int $status = 200 ): array {
		self::assertInstanceOf( \WP_REST_Response::class, $result );
		self::assertSame( $status, $result->get_status() );
		$data = $result->get_data();
		self::assertIsArray( $data );
		self::assertSame( self::KEYS, array_keys( $data ) );
		return $data;
	}

	private function seed( string $token = self::TOKEN, ?TokenCipher $cipher = null, ?string $username = null ): int {
		return (int) $this->repo( $cipher )->create( 'Sandbox', self::SERVER, $token, $username )->id();
	}

	// ---- Registration and permissions -------------------------------------------------

	public function test_sec08_every_route_has_the_permission_callback(): void {
		$controller = $this->controller();
		$routes     = [];
		Functions\expect( 'register_rest_route' )->times( 4 )->andReturnUsing(
			static function ( string $ns, string $route, array $handlers ) use ( &$routes ): bool {
				$routes[ $ns . $route ] = $handlers;
				return true;
			}
		);

		$controller->registerRoutes();

		self::assertSame(
			[ 'qonnect/v1/connections', 'qonnect/v1/connections/(?P<id>\d+)', 'qonnect/v1/connections/(?P<id>\d+)/credentials', 'qonnect/v1/connections/(?P<id>\d+)/verify' ],
			array_keys( $routes )
		);
		$count = 0;
		foreach ( $routes as $handlers ) {
			foreach ( $handlers as $handler ) {
				self::assertSame( [ $controller, 'canManage' ], $handler['permission_callback'] );
				++$count;
			}
		}
		self::assertSame( 6, $count, 'list, create, rename, delete, credentials, verify' );
	}

	public function test_sec08_user_without_capability_is_refused(): void {
		$this->canManage = false;

		self::assertError( $this->controller()->canManage( self::request( 'GET' ) ), C::E_FORBIDDEN, 403 );
	}

	public function test_sec08_bad_or_missing_nonce_is_refused(): void {
		$controller = $this->controller();

		self::assertError( $controller->canManage( self::request( 'GET', [], 'stale-nonce' ) ), C::E_BAD_NONCE, 403 );
		self::assertError( $controller->canManage( self::request( 'GET', [], null ) ), C::E_BAD_NONCE, 403 );
	}

	public function test_sec08_nonce_may_come_as_wpnonce_param(): void {
		self::assertTrue( $this->controller()->canManage( self::request( 'GET', [ '_wpnonce' => self::NONCE ], null ) ) );
	}

	public function test_refused_requests_never_reach_kobo_or_the_database(): void {
		$this->canManage = false;

		$result = $this->call(
			'create',
			[
				'name'       => 'Sandbox',
				'server_url' => self::SERVER,
				'token'      => self::TOKEN,
			]
		);

		self::assertError( $result, C::E_FORBIDDEN, 403 );
		self::assertSame( [], $this->http->requests );
		self::assertSame( [], $this->wpdb->rows );
	}

	// ---- Create -----------------------------------------------------------------------

	public function test_fr02_create_checks_the_token_with_kobo_then_stores_it_encrypted(): void {
		$data = self::assertConnection(
			$this->call(
				'create',
				[
					'name'       => ' Sandbox ',
					'server_url' => 'HTTPS://Mock-Kobo.test/',
					'token'      => self::TOKEN,
				]
			),
			201
		);

		self::assertSame( 'Sandbox', $data['name'] );
		self::assertSame( self::SERVER, $data['server_url'], 'URL is stored in canonical form' );
		self::assertSame( 'synthetic_user', $data['kobo_username'], 'Username from /me/' );
		self::assertSame( Connection::STATUS_ACTIVE, $data['status'] );
		self::assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', (string) $data['created_at'] );
		self::assertSame( [ self::SERVER . '/me/' ], array_column( $this->http->requests, 'url' ) );
		self::assertSame( 'Token ' . self::TOKEN, $this->http->requests[0]['headers']['Authorization'] );
		$row = $this->wpdb->rows[ self::TABLE ][ $data['id'] ];
		self::assertStringStartsWith( 'v1:', (string) $row['token_cipher'] );
		self::assertSame( self::TOKEN, self::cipher()->decrypt( (string) $row['token_cipher'] ) );
	}

	public function test_fr02_invalid_token_is_reported_and_nothing_is_saved(): void {
		$result = $this->call(
			'create',
			[
				'name'       => 'Sandbox',
				'server_url' => self::SERVER,
				'token'      => 'invalid-token',
			]
		);

		self::assertError( $result, C::E_INVALID_TOKEN, 400 );
		self::assertNoSecrets( $result, 'invalid-token' );
		self::assertSame( [], $this->wpdb->rows );
	}

	public function test_fr02_connection_error_is_reported_separately_from_a_bad_token(): void {
		$down = new class() implements HttpTransport {
			public function get( string $url, array $headers, int $timeout ): HttpResponse {
				throw new TransportException( 'The Kobo server could not be reached.' );
			}
		};

		$result = $this->call(
			'create',
			[
				'name'       => 'Sandbox',
				'server_url' => self::SERVER,
				'token'      => self::TOKEN,
			],
			$this->controller( null, $down )
		);

		$error = self::assertError( $result, C::E_UNREACHABLE, 502 );
		self::assertStringContainsString( 'mock-kobo.test', $error->get_error_message() );
		self::assertSame( [], $this->wpdb->rows );
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: int}>
	 */
	public static function koboFailures(): array {
		return [
			'timeout'      => [ 'mock-error-timeout', C::E_TIMEOUT, 504 ],
			'server error' => [ 'mock-error-503', C::E_SERVER_ERROR, 502 ],
			'html page'    => [ 'mock-error-html', C::E_NOT_KOBO, 400 ],
			'404 at /me/'  => [ 'mock-error-404', C::E_NOT_KOBO, 400 ],
			'redirect'     => [ 'mock-error-redirect', C::E_NOT_KOBO, 400 ],
			'rate limited' => [ 'mock-error-429', C::E_RATE_LIMITED, 429 ],
			'forbidden'    => [ 'mock-error-403', C::E_INVALID_TOKEN, 400 ],
		];
	}

	/**
	 * @dataProvider koboFailures
	 */
	public function test_kobo_failures_map_to_stable_codes_and_save_nothing( string $token, string $code, int $status ): void {
		$result = $this->call(
			'create',
			[
				'name'       => 'Sandbox',
				'server_url' => self::SERVER,
				'token'      => $token,
			]
		);

		$error = self::assertError( $result, $code, $status );
		self::assertNoSecrets( $result, $token );
		self::assertSame( [], $this->wpdb->rows );
		if ( C::E_RATE_LIMITED === $code ) {
			self::assertSame( 30, ( (array) $error->get_error_data() )['retry_after'] );
		}
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function blockedUrls(): array {
		return [
			'plain http'            => [ 'http://mock-kobo.test', C::E_URL_INSECURE ],
			'loopback'              => [ 'https://127.0.0.1', C::E_URL_PRIVATE ],
			'localhost'             => [ 'https://localhost:8787', C::E_URL_PRIVATE ],
			'cloud metadata'        => [ 'https://169.254.169.254', C::E_URL_PRIVATE ],
			'private v6'            => [ 'https://[fd00::1]', C::E_URL_PRIVATE ],
			'name resolves private' => [ 'https://intranet.example.org', C::E_URL_PRIVATE ],
			'one private address'   => [ 'https://sneaky.example.org', C::E_URL_PRIVATE ],
			'does not resolve'      => [ 'https://nowhere.example.org', C::E_URL_UNRESOLVABLE ],
			'custom port'           => [ 'https://mock-kobo.test:8443', C::E_URL_PORT ],
			'not a url'             => [ 'mock-kobo.test', C::E_URL_INVALID ],
			'credentials in url'    => [ 'https://u:p@mock-kobo.test', C::E_URL_INVALID ],
			'missing'               => [ '', C::E_URL_INVALID ],
		];
	}

	/**
	 * @dataProvider blockedUrls
	 */
	public function test_sec13_blocked_server_urls_are_refused_before_any_request( string $url, string $code ): void {
		$result = $this->call(
			'create',
			[
				'name'       => 'Sandbox',
				'server_url' => $url,
				'token'      => self::TOKEN,
			]
		);

		self::assertError( $result, $code, 400 );
		self::assertSame( [], $this->http->requests, 'The site must not fetch a blocked URL' );
		self::assertSame( [], $this->wpdb->rows );
	}

	public function test_sec13_private_server_allowed_with_the_constant(): void {
		$this->resolver->table['kobo.lan'] = [ '192.168.10.5' ];

		$data = self::assertConnection(
			$this->call(
				'create',
				[
					'name'       => 'LAN',
					'server_url' => 'http://kobo.lan:8000',
					'token'      => self::TOKEN,
				],
				$this->controller( null, null, true )
			),
			201
		);

		self::assertSame( 'http://kobo.lan:8000', $data['server_url'] );
	}

	/**
	 * @return array<string, array{0: array<string, mixed>, 1: string}>
	 */
	public static function invalidInput(): array {
		return [
			'name missing'       => [
				[
					'server_url' => self::SERVER,
					'token'      => self::TOKEN,
				],
				C::E_NAME_REQUIRED,
			],
			'name blank'         => [
				[
					'name'       => '   ',
					'server_url' => self::SERVER,
					'token'      => self::TOKEN,
				],
				C::E_NAME_REQUIRED,
			],
			'name only tags'     => [
				[
					'name'       => '<b></b>',
					'server_url' => self::SERVER,
					'token'      => self::TOKEN,
				],
				C::E_NAME_REQUIRED,
			],
			'name not a string'  => [
				[
					'name'       => [ 'x' ],
					'server_url' => self::SERVER,
					'token'      => self::TOKEN,
				],
				C::E_NAME_REQUIRED,
			],
			'name too long'      => [
				[
					'name'       => str_repeat( 'n', C::NAME_MAX + 1 ),
					'server_url' => self::SERVER,
					'token'      => self::TOKEN,
				],
				C::E_NAME_TOO_LONG,
			],
			'token missing'      => [
				[
					'name'       => 'Sandbox',
					'server_url' => self::SERVER,
				],
				C::E_TOKEN_REQUIRED,
			],
			'token blank'        => [
				[
					'name'       => 'Sandbox',
					'server_url' => self::SERVER,
					'token'      => "  \n",
				],
				C::E_TOKEN_REQUIRED,
			],
			'token with space'   => [
				[
					'name'       => 'Sandbox',
					'server_url' => self::SERVER,
					'token'      => 'abc def',
				],
				C::E_TOKEN_MALFORMED,
			],
			'token non-ascii'    => [
				[
					'name'       => 'Sandbox',
					'server_url' => self::SERVER,
					'token'      => "tok\u{00E9}n",
				],
				C::E_TOKEN_MALFORMED,
			],
			'token too long'     => [
				[
					'name'       => 'Sandbox',
					'server_url' => self::SERVER,
					'token'      => str_repeat( 'a', C::TOKEN_MAX + 1 ),
				],
				C::E_TOKEN_MALFORMED,
			],
			'token not a string' => [
				[
					'name'       => 'Sandbox',
					'server_url' => self::SERVER,
					'token'      => 12345,
				],
				C::E_TOKEN_REQUIRED,
			],
		];
	}

	/**
	 * @dataProvider invalidInput
	 * @param array<string, mixed> $params
	 */
	public function test_input_is_validated_before_any_request( array $params, string $code ): void {
		self::assertError( $this->call( 'create', $params ), $code, 400 );
		self::assertSame( [], $this->http->requests );
		self::assertSame( [], $this->wpdb->rows );
	}

	public function test_name_at_the_limit_is_accepted(): void {
		$data = self::assertConnection(
			$this->call(
				'create',
				[
					'name'       => str_repeat( 'n', C::NAME_MAX ),
					'server_url' => self::SERVER,
					'token'      => self::TOKEN,
				]
			),
			201
		);

		self::assertSame( C::NAME_MAX, strlen( (string) $data['name'] ) );
	}

	// ---- List, rename, delete ---------------------------------------------------------

	public function test_fr01_list_returns_connections_without_tokens(): void {
		$this->seed( self::TOKEN, null, 'user_one' );
		$this->seed( self::TOKEN . 'B' );

		$result = $this->call( 'list', [], null, 'GET' );

		self::assertInstanceOf( \WP_REST_Response::class, $result );
		$data = (array) $result->get_data();
		self::assertCount( 2, $data );
		foreach ( $data as $item ) {
			self::assertSame( self::KEYS, array_keys( (array) $item ) );
		}
		self::assertSame( [], $this->http->requests, 'Listing never calls Kobo' );
	}

	public function test_r12_list_shows_needs_reauth_after_the_key_changes(): void {
		$this->seed();

		$result = $this->call( 'list', [], $this->controller( self::cipher( 'synthetic-secure-auth-salt-ROTATED-0001' ) ), 'GET' );

		self::assertInstanceOf( \WP_REST_Response::class, $result );
		self::assertSame( Connection::STATUS_NEEDS_REAUTH, ( (array) $result->get_data() )[0]['status'] );
		self::assertSame( [], $this->http->requests );
	}

	public function test_rename_changes_only_the_name(): void {
		$id     = $this->seed();
		$cipher = $this->wpdb->rows[ self::TABLE ][ $id ]['token_cipher'];

		$data = self::assertConnection(
			$this->call(
				'rename',
				[
					'id'   => (string) $id,
					'name' => 'Renamed',
				]
			)
		);

		self::assertSame( 'Renamed', $data['name'] );
		self::assertSame( $cipher, $this->wpdb->rows[ self::TABLE ][ $id ]['token_cipher'] );
		self::assertSame( [], $this->http->requests );
	}

	public function test_rename_validates_and_reports_unknown_ids(): void {
		$id = $this->seed();

		self::assertError(
			$this->call(
				'rename',
				[
					'id'   => (string) $id,
					'name' => '',
				]
			),
			C::E_NAME_REQUIRED,
			400
		);
		self::assertError(
			$this->call(
				'rename',
				[
					'id'   => '999',
					'name' => 'X',
				]
			),
			C::E_NOT_FOUND,
			404
		);
	}

	public function test_delete_returns_warnings_from_qonnect_connection_deleting(): void {
		$id = $this->seed();
		\Brain\Monkey\Filters\expectApplied( 'qonnect_connection_deleting' )
			->once()
			->with( [], $id )
			->andReturn( [ 'Something another plugin set up is left in KoboToolbox.', 42 ] );

		$result = $this->call( 'delete', [ 'id' => (string) $id ], null, 'DELETE' );

		self::assertInstanceOf( \WP_REST_Response::class, $result );
		self::assertSame( [ 'Something another plugin set up is left in KoboToolbox.' ], $result->get_data()['warnings'], 'Text only' );
	}

	public function test_fr05_delete_removes_the_connection(): void {
		$id = $this->seed();

		$result = $this->call( 'delete', [ 'id' => (string) $id ], null, 'DELETE' );

		self::assertInstanceOf( \WP_REST_Response::class, $result );
		self::assertSame(
			[
				'deleted'             => true,
				'id'                  => $id,
				'forms_deleted'       => 0,
				'policies_deleted'    => 0,
				'submissions_deleted' => 0,
				'warnings'            => [],
			],
			$result->get_data()
		);
		self::assertArrayNotHasKey( $id, $this->wpdb->rows[ self::TABLE ] );
		self::assertError( $this->call( 'delete', [ 'id' => (string) $id ], null, 'DELETE' ), C::E_NOT_FOUND, 404 );
	}

	// ---- Replace credentials ----------------------------------------------------------

	public function test_r12_replacing_credentials_checks_the_token_and_reactivates(): void {
		$id = $this->seed();
		$this->repo()->markNeedsReauth( $id );

		$data = self::assertConnection(
			$this->call(
				'replaceCredentials',
				[
					'id'         => (string) $id,
					'server_url' => self::SERVER,
					'token'      => self::TOKEN . 'New',
				]
			)
		);

		self::assertSame( Connection::STATUS_ACTIVE, $data['status'] );
		self::assertSame( 'synthetic_user', $data['kobo_username'] );
		self::assertSame( 'Token ' . self::TOKEN . 'New', $this->http->requests[0]['headers']['Authorization'] );
		self::assertSame( self::TOKEN . 'New', self::cipher()->decrypt( (string) $this->wpdb->rows[ self::TABLE ][ $id ]['token_cipher'] ) );
	}

	public function test_failed_replacement_leaves_the_stored_connection_unchanged(): void {
		$id     = $this->seed();
		$before = $this->wpdb->rows[ self::TABLE ][ $id ];

		$result = $this->call(
			'replaceCredentials',
			[
				'id'         => (string) $id,
				'server_url' => self::SERVER,
				'token'      => 'invalid-token',
			]
		);

		self::assertError( $result, C::E_INVALID_TOKEN, 400 );
		self::assertSame( $before, $this->wpdb->rows[ self::TABLE ][ $id ] );
	}

	public function test_replacement_guards_the_new_server_url(): void {
		$id = $this->seed();

		self::assertError(
			$this->call(
				'replaceCredentials',
				[
					'id'         => (string) $id,
					'server_url' => 'https://10.0.0.8',
					'token'      => self::TOKEN,
				]
			),
			C::E_URL_PRIVATE,
			400
		);
		self::assertError(
			$this->call(
				'replaceCredentials',
				[
					'id'         => '999',
					'server_url' => self::SERVER,
					'token'      => self::TOKEN,
				]
			),
			C::E_NOT_FOUND,
			404
		);
		self::assertSame( [], $this->http->requests );
	}

	// ---- Verify -----------------------------------------------------------------------

	public function test_fr02_verify_confirms_the_stored_token_and_refreshes_the_username(): void {
		$id = $this->seed();

		$data = self::assertConnection( $this->call( 'verify', [ 'id' => (string) $id ] ) );

		self::assertSame( 'synthetic_user', $data['kobo_username'] );
		self::assertSame( Connection::STATUS_ACTIVE, $data['status'] );
		self::assertSame( [ self::SERVER . '/me/' ], array_column( $this->http->requests, 'url' ) );
	}

	public function test_r12_verify_reports_needs_reauth_without_calling_kobo(): void {
		$id = $this->seed();

		$result = $this->call( 'verify', [ 'id' => (string) $id ], $this->controller( self::cipher( 'synthetic-secure-auth-salt-ROTATED-0002' ) ) );

		$error = self::assertError( $result, C::E_NEEDS_REAUTH, 409 );
		self::assertSame( Connection::STATUS_NEEDS_REAUTH, ( (array) $error->get_error_data() )['connection']['status'] );
		self::assertSame( Connection::STATUS_NEEDS_REAUTH, $this->wpdb->rows[ self::TABLE ][ $id ]['status'] );
		self::assertSame( [], $this->http->requests );
	}

	public function test_verify_marks_needs_reauth_when_kobo_rejects_the_stored_token(): void {
		$id = $this->seed( 'invalid-token' );

		$result = $this->call( 'verify', [ 'id' => (string) $id ] );

		self::assertError( $result, C::E_INVALID_TOKEN, 400 );
		self::assertNoSecrets( $result, 'invalid-token' );
		self::assertSame( Connection::STATUS_NEEDS_REAUTH, $this->wpdb->rows[ self::TABLE ][ $id ]['status'] );
	}

	public function test_sec13_verify_rechecks_the_stored_url_against_current_dns(): void {
		$id                                      = $this->seed();
		$this->resolver->table['mock-kobo.test'] = [ '10.0.0.9' ];

		self::assertError( $this->call( 'verify', [ 'id' => (string) $id ] ), C::E_URL_PRIVATE, 400 );
		self::assertSame( [], $this->http->requests );
	}

	public function test_verify_reports_a_site_without_encryption_separately(): void {
		$id = $this->seed();

		$result = $this->call( 'verify', [ 'id' => (string) $id ], $this->controller( TokenCipher::fromSalts( 'k', 's', false ) ) );

		self::assertError( $result, C::E_ENCRYPTION_UNAVAILABLE, 500 );
		self::assertSame( Connection::STATUS_ACTIVE, $this->wpdb->rows[ self::TABLE ][ $id ]['status'], 'Not a token problem' );
	}

	public function test_create_on_a_site_without_encryption_is_refused_after_the_kobo_check(): void {
		$result = $this->call(
			'create',
			[
				'name'       => 'Sandbox',
				'server_url' => self::SERVER,
				'token'      => self::TOKEN,
			],
			$this->controller( TokenCipher::fromSalts( '', '' ) )
		);

		self::assertError( $result, C::E_ENCRYPTION_UNAVAILABLE, 500 );
		self::assertSame( [], $this->wpdb->rows );
	}

	public function test_verify_unknown_id_is_404(): void {
		self::assertError( $this->call( 'verify', [ 'id' => '404' ] ), C::E_NOT_FOUND, 404 );
	}

	public function test_sec02_token_never_appears_in_logs(): void {
		$this->call(
			'create',
			[
				'name'       => 'Sandbox',
				'server_url' => self::SERVER,
				'token'      => self::TOKEN,
			]
		);
		$this->call(
			'create',
			[
				'name'       => 'Sandbox',
				'server_url' => self::SERVER,
				'token'      => 'invalid-token',
			]
		);

		self::assertNotEmpty( $this->log->entries );
		self::assertStringNotContainsString( substr( self::TOKEN, 0, 8 ), (string) json_encode( $this->log->entries ) );
		self::assertStringNotContainsString( 'invalid-token', (string) json_encode( $this->log->entries ) );
	}
}
