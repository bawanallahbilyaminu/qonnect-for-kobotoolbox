<?php
/**
 * System DNS lookups.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Kobo\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves through the system resolver: gethostbynamel() for IPv4 and
 * dns_get_record() for IPv6 where available.
 */
final class DnsHostResolver implements HostResolver {

	/**
	 * IP addresses for a host.
	 *
	 * @param string $host Host name.
	 * @return string[]
	 */
	public function resolve( string $host ): array {
		$ips  = [];
		$ipv4 = gethostbynamel( $host );
		if ( is_array( $ipv4 ) ) {
			$ips = $ipv4;
		}
		if ( function_exists( 'dns_get_record' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a name without AAAA records is an expected outcome, not an error to report.
			$records = @dns_get_record( $host, DNS_AAAA );
			foreach ( is_array( $records ) ? $records : [] as $record ) {
				if ( isset( $record['ipv6'] ) && is_string( $record['ipv6'] ) ) {
					$ips[] = $record['ipv6'];
				}
			}
		}
		return array_values( array_unique( $ips ) );
	}
}
