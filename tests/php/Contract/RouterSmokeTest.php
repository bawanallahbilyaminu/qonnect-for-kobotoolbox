<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Contract;

use PHPUnit\Framework\TestCase;

/**
 * Starts `php -S` with the real router on a free local port and makes a few
 * HTTP requests, so `npm run mock-kobo` is known to work.
 */
final class RouterSmokeTest extends TestCase {

	/** @var resource|null */
	private static $process = null;

	/** @var array<int, resource> */
	private static array $pipes = [];

	private static int $port = 0;

	public static function setUpBeforeClass(): void {
		if ( ! function_exists( 'proc_open' ) || ! function_exists( 'curl_init' ) ) {
			return;
		}
		$socket = stream_socket_server( 'tcp://127.0.0.1:0' );
		if ( false === $socket ) {
			return;
		}
		$name       = (string) stream_socket_get_name( $socket, false );
		self::$port = (int) substr( $name, strrpos( $name, ':' ) + 1 );
		fclose( $socket );

		$root    = dirname( __DIR__, 3 );
		$command = [ PHP_BINARY, '-S', '127.0.0.1:' . self::$port, $root . '/tools/mock-kobo-server/router.php' ];
		// OS pipes, not 'file' descriptors: Brain Monkey's Patchwork replaces the
		// file stream wrapper, and on PHP 8.0 proc_open then cannot hand a real
		// fd for /dev/null to the child. The server logs a line per request to
		// stderr; a handful of requests stays far below the pipe buffer.
		$process = proc_open( $command, [ [ 'pipe', 'r' ], [ 'pipe', 'w' ], [ 'pipe', 'w' ] ], $pipes, $root );
		if ( ! is_resource( $process ) ) {
			return;
		}
		self::$process = $process;
		self::$pipes   = $pipes;
		foreach ( [ 1, 2 ] as $fd ) {
			stream_set_blocking( $pipes[ $fd ], false );
		}

		for ( $i = 0; $i < 50; $i++ ) {
			$conn = @fsockopen( '127.0.0.1', self::$port, $errno, $errstr, 0.1 );
			if ( false !== $conn ) {
				fclose( $conn );
				return;
			}
			usleep( 100000 );
		}
	}

	public static function tearDownAfterClass(): void {
		if ( is_resource( self::$process ) ) {
			proc_terminate( self::$process );
			foreach ( self::$pipes as $pipe ) {
				fclose( $pipe );
			}
			proc_close( self::$process );
		}
		self::$process = null;
		self::$pipes   = [];
	}

	/**
	 * @param string[] $headers
	 * @return array{status: int, body: string, headers: string}
	 */
	private function request( string $path, array $headers ): array {
		if ( ! is_resource( self::$process ) ) {
			self::markTestSkipped( 'Could not start php -S.' );
		}
		$ch = curl_init( 'http://127.0.0.1:' . self::$port . $path );
		self::assertNotFalse( $ch );
		curl_setopt_array(
			$ch,
			[
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_HEADER         => true,
				CURLOPT_HTTPHEADER     => $headers,
				CURLOPT_TIMEOUT        => 10,
			]
		);
		$raw  = (string) curl_exec( $ch );
		$size = (int) curl_getinfo( $ch, CURLINFO_HEADER_SIZE );
		$code = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
		curl_close( $ch );
		return [
			'status'  => $code,
			'headers' => substr( $raw, 0, $size ),
			'body'    => substr( $raw, $size ),
		];
	}

	public function test_serves_assets_over_http(): void {
		$res  = $this->request( '/api/v2/assets/?limit=2', [ 'Authorization: Token synthetic-token' ] );
		$body = json_decode( $res['body'], true );

		self::assertSame( 200, $res['status'] );
		self::assertIsArray( $body );
		self::assertSame( 5, $body['count'] );
		self::assertStringContainsString( 'http://127.0.0.1:' . self::$port . '/api/v2/assets/?', (string) $body['next'], 'next links use the request host' );
	}

	public function test_serves_error_modes_over_http(): void {
		$res = $this->request( '/me/', [ 'Authorization: Token synthetic-token', 'X-Mock-Error: 429', 'X-Mock-Retry-After: 5' ] );

		self::assertSame( 429, $res['status'] );
		self::assertMatchesRegularExpression( '/^Retry-After: 5\r?$/mi', $res['headers'] );
	}
}
