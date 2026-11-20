<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Kobo;

use Brain\Monkey\Functions;
use Mockery;
use Qonnect\Kobo\Kobo\Exceptions\TransportException;
use Qonnect\Kobo\Kobo\Http\WpHttpTransport;
use Qonnect\Kobo\Tests\Unit\TestCase;

final class WpHttpTransportTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'is_wp_error' )->alias( static fn( $thing ): bool => $thing instanceof \WP_Error );
	}

	public function test_disables_redirects_and_passes_headers_and_timeout(): void {
		Functions\expect( 'wp_remote_get' )
			->once()
			->with(
				'https://kf.example.org/me/',
				Mockery::on(
					static fn( array $args ): bool => 0 === $args['redirection']
						&& 20 === $args['timeout']
						&& 'Token abc' === $args['headers']['Authorization']
						&& str_starts_with( $args['user-agent'], 'QonnectForKoboToolbox/' )
					&& true === $args['reject_unsafe_urls']
				)
			)
			->andReturn( [ 'response' => [ 'code' => 200 ] ] );
		Functions\when( 'wp_remote_retrieve_headers' )->justReturn(
			[
				'Content-Type' => 'application/json',
				'Set-Cookie'   => [ 'a=1', 'b=2' ],
			]
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( '{"username":"u"}' );

		$response = ( new WpHttpTransport() )->get( 'https://kf.example.org/me/', [ 'Authorization' => 'Token abc' ], 20 );

		self::assertSame( 200, $response->status() );
		self::assertSame( 'application/json', $response->header( 'content-type' ) );
		self::assertSame( 'a=1, b=2', $response->header( 'set-cookie' ) );
		self::assertSame( '{"username":"u"}', $response->body() );
	}

	public function test_maps_curl_timeout_to_timed_out_transport_exception(): void {
		Functions\when( 'wp_remote_get' )->justReturn( new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 20001 milliseconds' ) );

		try {
			( new WpHttpTransport() )->get( 'https://kf.example.org/me/', [], 20 );
			self::fail( 'Expected TransportException.' );
		} catch ( TransportException $e ) {
			self::assertTrue( $e->timedOut() );
			self::assertSame( 'server_unreachable', $e->errorCode() );
		}
	}

	public function test_maps_dns_failure_to_transport_exception_without_echoing_wp_error(): void {
		Functions\when( 'wp_remote_get' )->justReturn( new \WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host: kf.example.org' ) );

		try {
			( new WpHttpTransport() )->get( 'https://kf.example.org/me/', [], 20 );
			self::fail( 'Expected TransportException.' );
		} catch ( TransportException $e ) {
			self::assertFalse( $e->timedOut() );
			self::assertStringNotContainsString( 'cURL', $e->getMessage() );
		}
	}

	public function test_sec13_private_servers_turn_off_reject_unsafe_urls(): void {
		Functions\expect( 'wp_remote_get' )
			->once()
			->with( 'http://192.168.0.20:8000/me/', Mockery::on( static fn( array $args ): bool => false === $args['reject_unsafe_urls'] ) )
			->andReturn( [ 'response' => [ 'code' => 200 ] ] );
		Functions\when( 'wp_remote_retrieve_headers' )->justReturn( [] );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( '{}' );

		self::assertSame( 200, ( new WpHttpTransport( false ) )->get( 'http://192.168.0.20:8000/me/', [], 20 )->status() );
	}
}
