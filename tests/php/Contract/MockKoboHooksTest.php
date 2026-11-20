<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Contract;

use PHPUnit\Framework\TestCase;
use Qonnect\Kobo\Tools\MockKobo\HookStore;
use Qonnect\Kobo\Tools\MockKobo\MockKoboServer;
use Qonnect\Kobo\Tools\MockKobo\MockRequest;
use Qonnect\Kobo\Tools\MockKobo\MockResponse;

/**
 * The mock server's REST Services (hooks), as a real KoboToolbox server
 * answers them: create 201 with a uid and the
 * custom header kept, subset_fields in the answer, delete 204, gone after.
 */
final class MockKoboHooksTest extends TestCase {

	private const GEO = 'aGeoFixture00000000003';

	private MockKoboServer $server;

	protected function setUp(): void {
		HookStore::reset( MockKoboServer::defaultFixtureDir() );
		$this->server = new MockKoboServer( MockKoboServer::defaultFixtureDir() );
	}

	protected function tearDown(): void {
		HookStore::reset( MockKoboServer::defaultFixtureDir() );
	}

	/**
	 * @param array<string, mixed>|null $body
	 */
	private function call( string $method, string $path, ?array $body = null, string $token = 'synthetic-token' ): MockResponse {
		return $this->server->handle(
			MockRequest::fromUrl(
				'http://mock-kobo.test' . $path,
				'' === $token ? [] : [ 'Authorization' => 'Token ' . $token ],
				$method,
				null === $body ? '' : (string) json_encode( $body )
			)
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function hookBody(): array {
		return [
			'name'          => 'Qonnect (example.org)',
			'endpoint'      => 'https://example.org/wp-json/qonnect/v1/webhook/1',
			'active'        => true,
			'export_type'   => 'json',
			'auth_level'    => 'no_auth',
			'settings'      => [ 'custom_headers' => [ 'X-Qonnect-Secret' => 'synthetic-secret' ] ],
			'subset_fields' => [ '_id', 'site_name' ],
		];
	}

	public function test_create_read_update_delete(): void {
		$path = '/api/v2/assets/' . self::GEO . '/hooks/';
		self::assertSame( 0, $this->call( 'GET', $path )->decoded()['count'] );

		$created = $this->call( 'POST', $path . '?format=json', self::hookBody() );
		self::assertSame( 201, $created->status );
		$hook = $created->decoded();
		self::assertMatchesRegularExpression( '/^[A-Za-z0-9]+$/', $hook['uid'] );
		self::assertSame( [ 'X-Qonnect-Secret' ], array_keys( $hook['settings']['custom_headers'] ) );
		self::assertSame( [ '_id', 'site_name' ], $hook['subset_fields'] );
		foreach ( [ 'active', 'asset', 'auth_level', 'date_modified', 'email_notification', 'endpoint', 'export_type', 'failed_count', 'logs_url', 'name', 'payload_template', 'pending_count', 'settings', 'subset_fields', 'success_count', 'uid', 'url' ] as $key ) {
			self::assertArrayHasKey( $key, $hook, 'Recorded shape: ' . $key );
		}

		$one = $path . $hook['uid'] . '/';
		self::assertSame( 200, $this->call( 'GET', $one )->status );
		self::assertSame( 1, $this->call( 'GET', $path )->decoded()['count'] );

		$updated = $this->call( 'PATCH', $one, [ 'subset_fields' => [ '_id', 'status' ] ] )->decoded();
		self::assertSame( [ '_id', 'status' ], $updated['subset_fields'] );
		self::assertSame( 'https://example.org/wp-json/qonnect/v1/webhook/1', $updated['endpoint'], 'PATCH keeps the rest' );

		$deleted = $this->call( 'DELETE', $one );
		self::assertSame( 204, $deleted->status );
		self::assertSame( '', $deleted->body );
		self::assertSame( 404, $this->call( 'GET', $one )->status );
		self::assertSame( 404, $this->call( 'DELETE', $one )->status );
		self::assertSame( 0, $this->call( 'GET', $path )->decoded()['count'] );
	}

	public function test_errors(): void {
		$path = '/api/v2/assets/' . self::GEO . '/hooks/';
		self::assertSame( 401, $this->call( 'POST', $path, self::hookBody(), '' )->status );
		self::assertSame( 404, $this->call( 'POST', '/api/v2/assets/aNoSuchAsset000000000/hooks/', self::hookBody() )->status );
		self::assertSame( 400, $this->call( 'POST', $path, [ 'name' => 'x' ] )->status );
		self::assertSame( 405, $this->call( 'POST', '/api/v2/assets/' . self::GEO . '/data/', [] )->status, 'Only hooks accept writes' );
	}

	public function test_a_working_copy_keeps_its_state_inside_the_copy(): void {
		$copy = sys_get_temp_dir() . '/qonnect-mock-copy-' . bin2hex( random_bytes( 4 ) );
		self::assertStringStartsWith( $copy . '/_state/', HookStore::path( $copy ) );
		self::assertStringNotContainsString( 'tests/fixtures', str_replace( '\\', '/', HookStore::path( MockKoboServer::defaultFixtureDir() ) ) );
	}
}
