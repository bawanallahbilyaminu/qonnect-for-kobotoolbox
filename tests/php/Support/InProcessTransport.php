<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Support;

use Qonnect\Kobo\Kobo\Exceptions\TransportException;
use Qonnect\Kobo\Kobo\Http\HttpResponse;
use Qonnect\Kobo\Kobo\Http\HttpTransport;
use Qonnect\Kobo\Tools\MockKobo\MockKoboServer;
use Qonnect\Kobo\Tools\MockKobo\MockRequest;

/**
 * Routes Client requests straight into the mock server, no sockets. Simulates
 * a timeout when the mock asks for a delay longer than the client timeout.
 * Records every request so tests can inspect headers and URLs. send()
 * serves the mock's write routes for tests of code that writes to Kobo.
 */
final class InProcessTransport implements HttpTransport {

	/** @var array<int, array{url: string, headers: array<string, string>, timeout: int, method?: string, body?: string|null}> */
	public array $requests = [];

	/** @var array<string, string> Extra headers added to every request (e.g. X-Mock-Error). */
	public array $extraHeaders = [];

	private MockKoboServer $server;

	public function __construct( ?MockKoboServer $server = null ) {
		$this->server = $server ?? new MockKoboServer( MockKoboServer::defaultFixtureDir() );
	}

	/**
	 * @param array<string, string> $headers
	 */
	public function get( string $url, array $headers, int $timeout ): HttpResponse {
		$this->requests[] = [
			'url'     => $url,
			'headers' => $headers,
			'timeout' => $timeout,
		];
		$response         = $this->server->handle( MockRequest::fromUrl( $url, $headers + $this->extraHeaders ) );
		if ( $response->delaySeconds >= $timeout ) {
			throw new TransportException( 'The Kobo server did not answer in time.', true );
		}
		return new HttpResponse( $response->status, $response->headers, $response->body );
	}

	/**
	 * @param array<string, string> $headers
	 */
	public function send( string $method, string $url, array $headers, ?string $body, int $timeout ): HttpResponse {
		$this->requests[] = [
			'url'     => $url,
			'headers' => $headers,
			'timeout' => $timeout,
			'method'  => $method,
			'body'    => $body,
		];
		$response         = $this->server->handle( MockRequest::fromUrl( $url, $headers + $this->extraHeaders, $method, (string) $body ) );
		if ( $response->delaySeconds >= $timeout ) {
			throw new TransportException( 'The Kobo server did not answer in time.', true );
		}
		return new HttpResponse( $response->status, $response->headers, $response->body );
	}

	/**
	 * Decoded query parameters of the last request.
	 *
	 * @return array<string, mixed>
	 */
	public function lastQuery(): array {
		$last = end( $this->requests );
		self::assertTrue( false !== $last );
		parse_str( (string) parse_url( $last['url'], PHP_URL_QUERY ), $query );
		$out = [];
		foreach ( $query as $k => $v ) {
			$out[ (string) $k ] = $v;
		}
		return $out;
	}

	private static function assertTrue( bool $condition ): void {
		if ( ! $condition ) {
			throw new \LogicException( 'No request recorded.' );
		}
	}
}
