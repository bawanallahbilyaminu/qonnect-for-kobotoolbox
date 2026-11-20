<?php
/**
 * WordPress HTTP API transport.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Kobo\Http;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Kobo\Exceptions\TransportException;
use Qonnect\Kobo\Plugin;

/**
 * Sends GET requests with wp_remote_get().
 *
 * By default it sets reject_unsafe_urls, so WordPress refuses, at request
 * time, URLs whose host resolves to a private or loopback address (the same
 * check as wp_safe_remote_get(); SEC-13). Sites with
 * QONNECT_ALLOW_PRIVATE_SERVERS turn that off for self-hosted Kobo on a LAN;
 * ServerUrlPolicy still vets every URL an administrator enters.
 */
final class WpHttpTransport implements HttpTransport {

	/**
	 * Largest response body accepted, in bytes.
	 */
	public const MAX_RESPONSE_BYTES = 50 * 1024 * 1024;

	/**
	 * Whether WordPress should refuse private and loopback hosts.
	 *
	 * @var bool
	 */
	private bool $rejectUnsafeUrls;

	/**
	 * Constructor.
	 *
	 * @param bool $rejectUnsafeUrls False only when private servers are allowed.
	 */
	public function __construct( bool $rejectUnsafeUrls = true ) {
		$this->rejectUnsafeUrls = $rejectUnsafeUrls;
	}

	/**
	 * Sends a GET request.
	 *
	 * @param string                $url     Absolute URL.
	 * @param array<string, string> $headers Request headers.
	 * @param int                   $timeout Seconds.
	 * @throws TransportException On network failure or timeout.
	 */
	public function get( string $url, array $headers, int $timeout ): HttpResponse {
		return self::response( wp_remote_get( $url, $this->args( $headers, $timeout ) ) );
	}

	/**
	 * Request arguments: no redirects, a size limit and the unsafe-URL
	 * check.
	 *
	 * @param array<string, string> $headers Request headers.
	 * @param int                   $timeout Seconds.
	 * @return array<string, mixed>
	 */
	public function args( array $headers, int $timeout ): array {
		return [
			'timeout'             => $timeout,
			'redirection'         => 0,
			'headers'             => $headers,
			'user-agent'          => 'QonnectForKoboToolbox/' . Plugin::VERSION,
			'limit_response_size' => self::MAX_RESPONSE_BYTES,
			'reject_unsafe_urls'  => $this->rejectUnsafeUrls,
		];
	}

	/**
	 * A WordPress HTTP API result as an HttpResponse.
	 *
	 * @param array<string, mixed>|\WP_Error $response Result.
	 * @throws TransportException On network failure or timeout.
	 */
	public static function response( $response ): HttpResponse {
		if ( is_wp_error( $response ) ) {
			$reason   = $response->get_error_message();
			$timedOut = false !== stripos( $reason, 'timed out' ) || false !== stripos( $reason, 'cURL error 28' );
			$message  = $timedOut ? 'The Kobo server did not answer in time.' : 'The Kobo server could not be reached.';
			throw new TransportException( esc_html( $message ), (bool) $timedOut );
		}

		$headers = [];
		foreach ( wp_remote_retrieve_headers( $response ) as $name => $value ) {
			$headers[ (string) $name ] = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
		}

		return new HttpResponse(
			(int) wp_remote_retrieve_response_code( $response ),
			$headers,
			wp_remote_retrieve_body( $response )
		);
	}
}
