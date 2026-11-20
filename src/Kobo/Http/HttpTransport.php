<?php
/**
 * HTTP transport contract.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Kobo\Http;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Kobo\Exceptions\TransportException;

/**
 * Performs one GET. Implementations must not follow redirects (the token
 * would travel to another host) and must not log headers.
 */
interface HttpTransport {

	/**
	 * Sends a GET request.
	 *
	 * @param string                $url     Absolute URL.
	 * @param array<string, string> $headers Request headers.
	 * @param int                   $timeout Seconds.
	 * @return HttpResponse Any HTTP status, including errors.
	 * @throws TransportException On network failure or timeout.
	 */
	public function get( string $url, array $headers, int $timeout ): HttpResponse;
}
