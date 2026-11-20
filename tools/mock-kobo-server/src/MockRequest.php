<?php
/**
 * Request seen by the mock Kobo server.
 *
 * @package Qonnect\Kobo\Tools
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Tools\MockKobo;

/**
 * Method, path, query, lower-cased headers and the raw body.
 */
final class MockRequest {

	/**
	 * Constructor.
	 *
	 * @param string                $method  HTTP method.
	 * @param string                $path    URL path, e.g. /api/v2/assets/.
	 * @param array<string, string> $query   Decoded query parameters.
	 * @param array<string, string> $headers Headers (any case).
	 * @param string                $baseUrl Scheme and host for `next` links.
	 * @param string                $body    Raw request body.
	 */
	public function __construct(
		public string $method,
		public string $path,
		public array $query,
		public array $headers,
		public string $baseUrl = 'http://mock-kobo.test',
		public string $body = ''
	) {
		$this->headers = array_change_key_case( $headers, CASE_LOWER );
	}

	/**
	 * Builds a request from an absolute URL.
	 *
	 * @param string                $url     Absolute URL.
	 * @param array<string, string> $headers Headers.
	 * @param string                $method  Method.
	 * @param string                $body    Raw body.
	 */
	public static function fromUrl( string $url, array $headers, string $method = 'GET', string $body = '' ): self {
		$parts = parse_url( $url );
		$query = [];
		parse_str( $parts['query'] ?? '', $query );
		$base = ( $parts['scheme'] ?? 'http' ) . '://' . ( $parts['host'] ?? 'mock-kobo.test' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );

		$clean = [];
		foreach ( $query as $key => $value ) {
			if ( is_string( $value ) ) {
				$clean[ (string) $key ] = $value;
			}
		}
		return new self( strtoupper( $method ), $parts['path'] ?? '/', $clean, $headers, $base, $body );
	}

	/**
	 * A header value.
	 *
	 * @param string $name Header name.
	 */
	public function header( string $name ): ?string {
		return $this->headers[ strtolower( $name ) ] ?? null;
	}
}
