<?php
/**
 * DNS lookup contract.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Kobo\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves a host name to its IP addresses (A and AAAA records).
 */
interface HostResolver {

	/**
	 * IP addresses for a host.
	 *
	 * @param string $host Host name (not an IP literal).
	 * @return string[] IPv4 and IPv6 addresses; empty when the name does not resolve.
	 */
	public function resolve( string $host ): array;
}
