<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Rest;

use Brain\Monkey\Functions;
use Qonnect\Kobo\Connections\Connection;
use Qonnect\Kobo\Connections\ConnectionRepository;
use Qonnect\Kobo\Connections\TokenCipher;
use Qonnect\Kobo\Database\Transaction;
use Qonnect\Kobo\Forms\EmbedAccess;
use Qonnect\Kobo\Forms\FieldPolicyRepository;
use Qonnect\Kobo\Forms\FormImporter;
use Qonnect\Kobo\Forms\FormRepository;
use Qonnect\Kobo\Kobo\ClientFactory;
use Qonnect\Kobo\Kobo\Exceptions\TransportException;
use Qonnect\Kobo\Kobo\Http\HttpResponse;
use Qonnect\Kobo\Kobo\Http\HttpTransport;
use Qonnect\Kobo\Kobo\Http\ServerUrlPolicy;
use Qonnect\Kobo\Kobo\SchemaParser;
use Qonnect\Kobo\Rest\FormsController as F;
use Qonnect\Kobo\Support\Capabilities;
use Qonnect\Kobo\Tests\Support\FakeResolver;
use Qonnect\Kobo\Tests\Support\InMemoryWpdb;
use Qonnect\Kobo\Tests\Support\InProcessTransport;
use Qonnect\Kobo\Tests\Support\RecordingLogger;
use Qonnect\Kobo\Tests\Unit\TestCase;

/**
 * GET /connections/{id}/assets and POST /forms (FR-10, FR-11, FR-12, FR-14,
 * FR-25; SEC-02, SEC-08, SEC-13).
 */
final class FormsControllerTest extends TestCase {

	private const TOKEN   = 'Fz3Wq8Hk2Lp7Rv5Tn9Bx4Mc6';
	private const SERVER  = 'https://mock-kobo.test';
	private const NONCE   = 'good-nonce';
	private const SIMPLE  = 'aSimpleFixture00000001';
	private const GROUPED = 'aGroupedFixture0000002';
	private const GEO     = 'aGeoFixture00000000003';
	private const DRAFT   = 'aDraftFixture000000004';
	private const BLOCK   = 'aBlockFixture000000005';

	private InMemoryWpdb $wpdb;
	private FakeResolver $resolver;
	private InProcessTransport $http;
	private bool $canManage = true;

	protected function setUp(): void {
		parent::setUp();
		if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
			self::markTestSkipped( 'sodium is not available in this PHP build.' );
		}
		$this->wpdb     = new InMemoryWpdb();
		$this->resolver = new FakeResolver();
		$this->http     = new InProcessTransport();

		Functions\when( 'current_user_can' )->alias( fn( string $cap ): bool => Capabilities::MANAGE === $cap && $this->canManage );
		Functions\when( 'wp_verify_nonce' )->alias( static fn( $nonce, $action ) => self::NONCE === $nonce && 'wp_rest' === $action ? 1 : false );
		Functions\when( 'rest_authorization_required_code' )->justReturn( 403 );
	}

	private static function cipher( string $salt = 'synthetic-secure-auth-salt-forms-rest-01' ): TokenCipher {
		return TokenCipher::fromSalts( 'synthetic-auth-key-forms-rest-abcdefghijklmnop', $salt );
	}

	private function connections( ?TokenCipher $cipher = null ): ConnectionRepository {
		return new ConnectionRepository( $this->wpdb, $cipher ?? self::cipher() );
	}

	private function controller( ?TokenCipher $cipher = null, ?HttpTransport $http = null ): F {
		$forms = new FormRepository( $this->wpdb );
		return new F(
			$this->connections( $cipher ),
			$forms,
			new FormImporter( new SchemaParser(), $forms, new FieldPolicyRepository( $this->wpdb ), new Transaction( $this->wpdb ) ),
			new ClientFactory( $http ?? $this->http, new RecordingLogger() ),
			new ServerUrlPolicy( $this->resolver, false )
		);
	}

	private function seed( string $token = self::TOKEN ): int {
		return (int) $this->connections()->create( 'Sandbox', self::SERVER, $token, 'synthetic_user' )->id();
	}

	/**
	 * @param array<string, mixed> $params
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function call( string $handler, array $params, ?F $controller = null, ?string $nonce = self::NONCE ) {
		$controller = $controller ?? $this->controller();
		$request    = new \WP_REST_Request( 'POST', '/qonnect/v1/forms' );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		if ( null !== $nonce ) {
			$request->set_header( 'X-WP-Nonce', $nonce );
		}
		$allowed = $controller->canManage( $request );
		$result  = true === $allowed ? $controller->{$handler}( $request ) : $allowed;

		$body = $result instanceof \WP_Error
			? (string) json_encode( [ $result->get_error_code(), $result->get_error_message(), $result->get_error_data() ] )
			: (string) json_encode( $result instanceof \WP_REST_Response ? $result->get_data() : $result );
		foreach ( [ self::TOKEN, substr( self::TOKEN, 0, 8 ), substr( self::TOKEN, -4 ), '"v1:', 'token_cipher', 'webhook' ] as $secret ) {
			self::assertStringNotContainsString( $secret, $body, 'Response leaks ' . $secret );
		}
		return $result;
	}

	/**
	 * @param mixed $result
	 */
	private static function assertError( $result, string $code, int $status ): \WP_Error {
		self::assertInstanceOf( \WP_Error::class, $result, 'Expected ' . $code );
		self::assertSame( $code, $result->get_error_code() );
		$data = (array) $result->get_error_data();
		self::assertSame( $status, $data['status'] );
		return $result;
	}

	/**
	 * @param mixed $result
	 * @return array<string, mixed>
	 */
	private static function assertOk( $result, int $status = 200 ): array {
		self::assertInstanceOf( \WP_REST_Response::class, $result );
		self::assertSame( $status, $result->get_status() );
		return (array) $result->get_data();
	}

	// ---- Registration and permissions -------------------------------------------------

	public function test_sec08_both_routes_use_the_permission_callback(): void {
		$controller = $this->controller();
		$routes     = [];
		Functions\expect( 'register_rest_route' )->twice()->andReturnUsing(
			static function ( string $ns, string $route, array $handlers ) use ( &$routes ): bool {
				$routes[ $ns . $route ] = $handlers;
				return true;
			}
		);

		$controller->registerRoutes();

		self::assertSame( [ 'qonnect/v1/connections/(?P<id>\d+)/assets', 'qonnect/v1/forms' ], array_keys( $routes ) );
		foreach ( $routes as $handlers ) {
			self::assertSame( [ $controller, 'canManage' ], $handlers[0]['permission_callback'] );
		}
		self::assertSame( 'GET', $routes['qonnect/v1/connections/(?P<id>\d+)/assets'][0]['methods'] );
		self::assertSame( 'POST', $routes['qonnect/v1/forms'][0]['methods'] );
	}

	public function test_sec08_capability_and_nonce_are_required(): void {
		$id = $this->seed();

		self::assertError( $this->call( 'listAssets', [ 'id' => (string) $id ], null, 'stale' ), F::E_BAD_NONCE, 403 );
		self::assertError(
			$this->call(
				'import',
				[
					'connection_id' => $id,
					'asset_uid'     => self::SIMPLE,
				],
				null,
				null
			),
			F::E_BAD_NONCE,
			403
		);
		$this->canManage = false;
		self::assertError( $this->call( 'listAssets', [ 'id' => (string) $id ] ), F::E_FORBIDDEN, 403 );
		self::assertSame( [], $this->http->requests );
	}

	// ---- Listing ----------------------------------------------------------------------

	public function test_fr10_lists_surveys_with_status_counts_and_paging(): void {
		$id = $this->seed();

		$data = self::assertOk(
			$this->call(
				'listAssets',
				[
					'id'       => (string) $id,
					'per_page' => '2',
				]
			)
		);

		self::assertSame( 4, $data['total'], 'Surveys only: the library block is not listed' );
		self::assertSame( 2, $data['total_pages'] );
		self::assertSame( 1, $data['page'] );
		self::assertCount( 2, $data['items'] );
		self::assertSame( [ 'uid', 'name', 'deployed', 'deployment_status', 'submission_count', 'last_submission_time', 'anonymous_submissions', 'login_warning', 'form_id' ], array_keys( $data['items'][0] ) );
		self::assertSame( 'asset_type:survey', $this->http->lastQuery()['q'] );

		$page2 = self::assertOk(
			$this->call(
				'listAssets',
				[
					'id'       => (string) $id,
					'per_page' => '2',
					'page'     => '2',
				]
			)
		);
		self::assertSame( '2', $this->http->lastQuery()['offset'] );
		$uids = array_merge( array_column( $data['items'], 'uid' ), array_column( $page2['items'], 'uid' ) );
		sort( $uids );
		self::assertSame( [ self::DRAFT, self::GEO, self::GROUPED, self::SIMPLE ], $uids );
	}

	public function test_list_items_show_deployment_counts_and_anonymous_access(): void {
		$id    = $this->seed();
		$items = array_column( self::assertOk( $this->call( 'listAssets', [ 'id' => (string) $id ] ) )['items'], null, 'uid' );

		self::assertTrue( $items[ self::SIMPLE ]['deployed'] );
		self::assertSame( 1200, $items[ self::SIMPLE ]['submission_count'] );
		self::assertFalse( $items[ self::DRAFT ]['deployed'] );
		self::assertTrue( $items[ self::GROUPED ]['anonymous_submissions'] );
		self::assertFalse( $items[ self::SIMPLE ]['anonymous_submissions'] );
		self::assertNull( $items[ self::SIMPLE ]['form_id'] );
	}

	public function test_fr25_list_items_carry_the_login_warning_from_one_me_call(): void {
		$id   = $this->seed();
		$data = self::assertOk( $this->call( 'listAssets', [ 'id' => (string) $id ] ) );

		self::assertTrue( $data['account_requires_login'] );
		$items = array_column( $data['items'], null, 'uid' );
		self::assertSame( EmbedAccess::WARNING_REQUIRED, $items[ self::SIMPLE ]['login_warning'], 'require_auth and no anonymous grant' );
		self::assertSame( EmbedAccess::WARNING_NONE, $items[ self::GROUPED ]['login_warning'], 'The per-form grant overrides require_auth' );
		foreach ( $data['items'] as $item ) {
			$expected = ( new EmbedAccess( true, $item['anonymous_submissions'] ) )->loginWarning();
			self::assertSame( $expected, $item['login_warning'], $item['uid'] . ' follows the FR-25 rule' );
		}
		$me = array_filter( $this->http->requests, static fn( array $r ): bool => false !== strpos( $r['url'], '/me/' ) );
		self::assertCount( 1, $me, 'One /me/ call per page, not one per form' );
	}

	public function test_list_marks_forms_that_are_already_imported(): void {
		$id     = $this->seed();
		$formId = self::assertOk(
			$this->call(
				'import',
				[
					'connection_id' => $id,
					'asset_uid'     => self::GEO,
				]
			),
			201
		)['id'];

		$items = array_column( self::assertOk( $this->call( 'listAssets', [ 'id' => (string) $id ] ) )['items'], null, 'uid' );

		self::assertSame( $formId, $items[ self::GEO ]['form_id'] );
		self::assertNull( $items[ self::GROUPED ]['form_id'] );
	}

	public function test_paging_parameters_are_clamped(): void {
		$id = $this->seed();

		$data = self::assertOk(
			$this->call(
				'listAssets',
				[
					'id'       => (string) $id,
					'per_page' => '5000',
					'page'     => '-3',
				]
			)
		);

		self::assertSame( F::PER_PAGE_MAX, $data['per_page'] );
		self::assertSame( 1, $data['page'] );
		$defaults = self::assertOk(
			$this->call(
				'listAssets',
				[
					'id'       => (string) $id,
					'per_page' => 'lots',
				]
			)
		);
		self::assertSame( F::PER_PAGE_DEFAULT, $defaults['per_page'] );
	}

	public function test_listing_an_unknown_connection_is_404(): void {
		self::assertError( $this->call( 'listAssets', [ 'id' => '77' ] ), F::E_NOT_FOUND, 404 );
		self::assertError( $this->call( 'listAssets', [ 'id' => 'x' ] ), F::E_CONNECTION_INVALID, 400 );
	}

	// ---- Import -----------------------------------------------------------------------

	public function test_fr11_import_returns_fields_with_warnings_and_embed_access(): void {
		$id = $this->seed();

		$data = self::assertOk(
			$this->call(
				'import',
				[
					'connection_id' => (string) $id,
					'asset_uid'     => self::GROUPED,
				]
			),
			201
		);

		self::assertTrue( $data['created'] );
		self::assertSame( self::GROUPED, $data['asset_uid'] );
		self::assertSame( [ 'English (en)', 'Hausa (ha)' ], $data['languages'] );
		self::assertSame( EmbedAccess::WARNING_NONE, $data['embed']['login_warning'] );
		self::assertTrue( $data['embed']['anonymous_submissions'] );
		$fields = array_column( $data['fields'], null, 'path' );
		self::assertSame( [ 'free_text', 'identifier_name' ], $fields['household/head_name']['privacy_warnings'] );
		self::assertSame( 'Yawan iyali', $fields['household/size']['labels']['Hausa (ha)'] ?? null );
		self::assertFalse( $fields['thanks']['has_value'], 'Notes carry no value' );
		self::assertSame( count( array_filter( $data['fields'], static fn( array $f ): bool => $f['has_value'] ) ), $data['field_count'] );
		self::assertArrayNotHasKey( 'content', $data, 'The raw Kobo definition stays server-side' );
	}

	public function test_fr25_import_warns_when_login_is_required(): void {
		$id = $this->seed();

		$data = self::assertOk(
			$this->call(
				'import',
				[
					'connection_id' => $id,
					'asset_uid'     => self::SIMPLE,
				]
			),
			201
		);

		self::assertSame(
			[
				'anonymous_submissions'  => false,
				'account_requires_login' => true,
				'login_warning'          => EmbedAccess::WARNING_REQUIRED,
			],
			$data['embed']
		);
	}

	public function test_reimport_is_200_with_the_same_id(): void {
		$id    = $this->seed();
		$first = self::assertOk(
			$this->call(
				'import',
				[
					'connection_id' => $id,
					'asset_uid'     => self::GEO,
				]
			),
			201
		);

		$again = self::assertOk(
			$this->call(
				'import',
				[
					'connection_id' => $id,
					'asset_uid'     => self::GEO,
				]
			),
			200
		);

		self::assertSame( $first['id'], $again['id'] );
		self::assertFalse( $again['created'] );
		self::assertContains( 'location', $first['changes']['added'], 'First import: every field is new' );
		self::assertSame(
			[
				'added'             => [],
				'removed'           => [],
				'changed'           => [],
				'orphaned_policies' => [],
				'reblocked'         => [],
			],
			$again['changes'],
			'Unchanged form: nothing to report'
		);
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: int}>
	 */
	public static function importFailures(): array {
		return [
			'not deployed'  => [ self::DRAFT, F::E_FORM_NOT_DEPLOYED, 400 ],
			'library block' => [ self::BLOCK, F::E_NOT_A_FORM, 400 ],
			'unknown asset' => [ 'aNoSuchAsset0000', F::E_ASSET_NOT_FOUND, 404 ],
			'invalid uid'   => [ '../../me', F::E_ASSET_UID_INVALID, 400 ],
			'empty uid'     => [ '', F::E_ASSET_UID_INVALID, 400 ],
		];
	}

	/**
	 * @dataProvider importFailures
	 */
	public function test_import_failures_have_stable_codes_and_save_nothing( string $uid, string $code, int $status ): void {
		$id = $this->seed();

		self::assertError(
			$this->call(
				'import',
				[
					'connection_id' => $id,
					'asset_uid'     => $uid,
				]
			),
			$code,
			$status
		);
		self::assertArrayNotHasKey( 'wp_qonnect_forms', $this->wpdb->rows );
	}

	public function test_import_needs_a_known_connection(): void {
		self::assertError(
			$this->call(
				'import',
				[
					'connection_id' => 42,
					'asset_uid'     => self::SIMPLE,
				]
			),
			F::E_NOT_FOUND,
			404
		);
		self::assertError( $this->call( 'import', [ 'asset_uid' => self::SIMPLE ] ), F::E_CONNECTION_INVALID, 400 );
	}

	// ---- Kobo and token failures ------------------------------------------------------

	public function test_r12_unreadable_token_is_needs_reauth_without_calling_kobo(): void {
		$id = $this->seed();

		$result = $this->call(
			'import',
			[
				'connection_id' => $id,
				'asset_uid'     => self::SIMPLE,
			],
			$this->controller( self::cipher( 'synthetic-secure-auth-salt-ROTATED-forms' ) )
		);

		$error = self::assertError( $result, F::E_NEEDS_REAUTH, 409 );
		self::assertSame( Connection::STATUS_NEEDS_REAUTH, ( (array) $error->get_error_data() )['connection']['status'] );
		self::assertSame( [], $this->http->requests );
	}

	public function test_rejected_token_marks_the_connection_needs_reauth(): void {
		$id = $this->seed( 'invalid-token' );

		self::assertError( $this->call( 'listAssets', [ 'id' => (string) $id ] ), F::E_INVALID_TOKEN, 400 );
		self::assertSame( Connection::STATUS_NEEDS_REAUTH, $this->wpdb->rows['wp_qonnect_connections'][ $id ]['status'] );
	}

	public function test_connection_error_is_reported_as_unreachable(): void {
		$id   = $this->seed();
		$down = new class() implements HttpTransport {
			public function get( string $url, array $headers, int $timeout ): HttpResponse {
				throw new TransportException( 'The Kobo server could not be reached.' );
			}
		};

		self::assertError( $this->call( 'listAssets', [ 'id' => (string) $id ], $this->controller( null, $down ) ), F::E_UNREACHABLE, 502 );
	}

	public function test_kobo_server_error_during_import(): void {
		$id                       = $this->seed();
		$this->http->extraHeaders = [ 'X-Mock-Error' => '503' ];

		self::assertError(
			$this->call(
				'import',
				[
					'connection_id' => $id,
					'asset_uid'     => self::SIMPLE,
				]
			),
			F::E_SERVER_ERROR,
			502
		);
	}

	public function test_sec13_saved_url_is_rechecked_before_any_request(): void {
		$id                                      = $this->seed();
		$this->resolver->table['mock-kobo.test'] = [ '10.1.1.1' ];

		self::assertError( $this->call( 'listAssets', [ 'id' => (string) $id ] ), F::E_URL_PRIVATE, 400 );
		self::assertError(
			$this->call(
				'import',
				[
					'connection_id' => $id,
					'asset_uid'     => self::SIMPLE,
				]
			),
			F::E_URL_PRIVATE,
			400
		);
		self::assertSame( [], $this->http->requests );
	}

	public function test_stale_needs_reauth_status_does_not_block_a_working_token(): void {
		$id = $this->seed();
		$this->connections()->markNeedsReauth( $id );

		self::assertOk( $this->call( 'listAssets', [ 'id' => (string) $id ] ) );
		self::assertSame( Connection::STATUS_ACTIVE, $this->wpdb->rows['wp_qonnect_connections'][ $id ]['status'], 'Repository corrects the status on use' );
	}
}
