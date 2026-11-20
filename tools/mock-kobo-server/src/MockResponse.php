<?php
/**
 * Response from the mock Kobo server.
 *
 * @package Qonnect\Kobo\Tools
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Tools\MockKobo;

/**
 * Status, headers, body, and a delay the router sleeps before answering.
 */
final class MockResponse {

	/**
	 * Constructor.
	 *
	 * @param int                   $status       HTTP status.
	 * @param array<string, string> $headers      Headers.
	 * @param string                $body         Body.
	 * @param int                   $delaySeconds Seconds to wait before sending.
	 */
	public function __construct(
		public int $status,
		public array $headers,
		public string $body,
		public int $delaySeconds = 0
	) {
	}

	/**
	 * JSON response.
	 *
	 * @param int          $status  HTTP status.
	 * @param array<mixed> $data    Payload.
	 * @param array<string, string> $headers Extra headers.
	 */
	public static function json( int $status, array $data, array $headers = [] ): self {
		return new self(
			$status,
			[ 'Content-Type' => 'application/json' ] + $headers,
			(string) json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE )
		);
	}

	/**
	 * Decoded JSON body (for tests).
	 *
	 * @return array<mixed>
	 */
	public function decoded(): array {
		$data = json_decode( $this->body, true );
		return is_array( $data ) ? $data : [];
	}
}
