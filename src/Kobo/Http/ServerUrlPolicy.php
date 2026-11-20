<?php
/**
 * Which Kobo server URLs the site may fetch (SSRF guard).
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Kobo\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Checks an admin-entered server URL before the site requests it (SEC-13).
 *
 * - Scheme https, no credentials, query or fragment; standard port only.
 * - kf.kobotoolbox.org and eu.kobotoolbox.org are accepted without a lookup.
 * - Any other host is resolved, and refused when any of its addresses is
 *   loopback, private, link-local, CGNAT, multicast or otherwise reserved,
 *   so the form cannot be used to reach the site's own network.
 * - QONNECT_ALLOW_PRIVATE_SERVERS (wp-config.php) admits such addresses for
 *   self-hosted Kobo on a LAN; then plain http and any port are accepted for
 *   private hosts only. Public hosts always need https on the standard port.
 *
 * WpHttpTransport also sets reject_unsafe_urls while private servers are not
 * allowed, so WordPress re-checks the address when each request is made
 * (guards against DNS answers changing after this check).
 */
final class ServerUrlPolicy {

	/**
	 * Opt-in constant for self-hosted Kobo on private addresses.
	 */
	public const ALLOW_PRIVATE_CONSTANT = 'QONNECT_ALLOW_PRIVATE_SERVERS';

	/**
	 * Kobo's public servers (FR-01).
	 */
	public const KNOWN_SERVERS = [ 'kf.kobotoolbox.org', 'eu.kobotoolbox.org' ];

	/**
	 * Longest URL accepted (the server_url column).
	 */
	public const MAX_LENGTH = 255;

	/**
	 * Non-public IPv4 ranges.
	 */
	private const BLOCKED_V4 = [
		'0.0.0.0/8',
		'10.0.0.0/8',
		'100.64.0.0/10',
		'127.0.0.0/8',
		'169.254.0.0/16',
		'172.16.0.0/12',
		'192.0.0.0/24',
		'192.168.0.0/16',
		'198.18.0.0/15',
		'224.0.0.0/4',
		'240.0.0.0/4',
	];

	/**
	 * Non-public IPv6 ranges (IPv4-mapped and NAT64 addresses are checked as IPv4).
	 */
	private const BLOCKED_V6 = [
		'::/128',
		'::1/128',
		'100::/64',
		'fc00::/7',
		'fe80::/10',
		'ff00::/8',
	];

	/**
	 * DNS resolver.
	 *
	 * @var HostResolver
	 */
	private HostResolver $resolver;

	/**
	 * Whether private addresses are allowed.
	 *
	 * @var bool
	 */
	private bool $allowPrivate;

	/**
	 * Constructor.
	 *
	 * @param HostResolver $resolver     DNS resolver.
	 * @param bool         $allowPrivate Whether QONNECT_ALLOW_PRIVATE_SERVERS is on.
	 */
	public function __construct( HostResolver $resolver, bool $allowPrivate ) {
		$this->resolver     = $resolver;
		$this->allowPrivate = $allowPrivate;
	}

	/**
	 * Policy for this site: system DNS and the wp-config.php constant.
	 */
	public static function fromWordPress(): self {
		return new self( new DnsHostResolver(), self::privateServersAllowed() );
	}

	/**
	 * Whether QONNECT_ALLOW_PRIVATE_SERVERS is defined and true.
	 */
	public static function privateServersAllowed(): bool {
		return defined( self::ALLOW_PRIVATE_CONSTANT ) && true === (bool) constant( self::ALLOW_PRIVATE_CONSTANT );
	}

	/**
	 * Whether this policy admits private addresses.
	 */
	public function allowsPrivate(): bool {
		return $this->allowPrivate;
	}

	/**
	 * Validates a server URL and returns it in canonical form
	 * ("https://host[:port][/path]", lower-case host, no trailing slash).
	 *
	 * @param string $url URL as entered.
	 * @throws BlockedServerUrl When the URL may not be fetched.
	 */
	public function check( string $url ): string {
		$url = trim( $url );
		if ( '' === $url || strlen( $url ) > self::MAX_LENGTH ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a reason code for the REST layer, which shows its own escaped message.
			throw new BlockedServerUrl( BlockedServerUrl::REASON_INVALID, 'The server address is empty or too long.' );
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a reason code for the REST layer, which shows its own escaped message.
			throw new BlockedServerUrl( BlockedServerUrl::REASON_INVALID, 'The server address is not a valid URL.' );
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a reason code for the REST layer, which shows its own escaped message.
			throw new BlockedServerUrl( BlockedServerUrl::REASON_INVALID, 'The server address must not contain a user name, password, query or fragment.' );
		}
		$scheme = strtolower( (string) $parts['scheme'] );
		if ( 'https' !== $scheme && 'http' !== $scheme ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a reason code for the REST layer, which shows its own escaped message.
			throw new BlockedServerUrl( BlockedServerUrl::REASON_INVALID, 'The server address must start with https://.' );
		}

		$host    = rtrim( strtolower( (string) $parts['host'] ), '.' );
		$literal = trim( $host, '[]' );
		$port    = isset( $parts['port'] ) ? (int) $parts['port'] : null;
		$path    = rtrim( (string) ( $parts['path'] ?? '' ), '/' );

		$private = $this->isPrivateHost( $host, $literal );
		if ( $private && ! $this->allowPrivate ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a reason code for the REST layer, which shows its own escaped message.
			throw new BlockedServerUrl( BlockedServerUrl::REASON_PRIVATE, 'This server address points to a local or private network, which is not allowed. Self-hosted servers on a private network need QONNECT_ALLOW_PRIVATE_SERVERS in wp-config.php.' );
		}
		if ( 'https' !== $scheme && ! $private ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a reason code for the REST layer, which shows its own escaped message.
			throw new BlockedServerUrl( BlockedServerUrl::REASON_INSECURE, 'The server address must use https://.' );
		}
		if ( ! $private && null !== $port && 443 !== $port ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a reason code for the REST layer, which shows its own escaped message.
			throw new BlockedServerUrl( BlockedServerUrl::REASON_PORT, 'Public servers must use the standard https port.' );
		}

		$canonicalHost = false !== filter_var( $literal, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? '[' . $literal . ']' : $host;
		return $scheme . '://' . $canonicalHost . ( null !== $port ? ':' . $port : '' ) . $path;
	}

	/**
	 * Whether the host is, or resolves to, a non-public address.
	 *
	 * @param string $host    Lower-case host.
	 * @param string $literal Host without IPv6 brackets.
	 * @throws BlockedServerUrl When a host name does not resolve.
	 */
	private function isPrivateHost( string $host, string $literal ): bool {
		if ( false !== filter_var( $literal, FILTER_VALIDATE_IP ) ) {
			return ! self::isPublicIp( $literal );
		}
		if ( in_array( $host, self::KNOWN_SERVERS, true ) ) {
			return false;
		}
		if ( 'localhost' === $host || str_ends_with( $host, '.localhost' ) ) {
			return true;
		}
		$ips = $this->resolver->resolve( $host );
		if ( [] === $ips ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a reason code for the REST layer, which shows its own escaped message.
			throw new BlockedServerUrl( BlockedServerUrl::REASON_UNRESOLVABLE, 'The server name could not be found. Check the address.' );
		}
		foreach ( $ips as $ip ) {
			if ( ! self::isPublicIp( $ip ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether an IP address is publicly routable.
	 *
	 * @param string $ip IPv4 or IPv6 address.
	 */
	public static function isPublicIp( string $ip ): bool {
		$packed = inet_pton( $ip );
		if ( false === $packed ) {
			return false;
		}
		if ( 16 === strlen( $packed ) ) {
			// IPv4-mapped (::ffff:a.b.c.d) and NAT64 (64:ff9b::a.b.c.d) carry an IPv4 address.
			$prefix = substr( $packed, 0, 12 );
			if ( str_repeat( "\0", 10 ) . "\xff\xff" === $prefix || "\x00\x64\xff\x9b" . str_repeat( "\0", 8 ) === $prefix ) {
				return self::isPublicIp( (string) inet_ntop( substr( $packed, 12 ) ) );
			}
		}
		foreach ( 4 === strlen( $packed ) ? self::BLOCKED_V4 : self::BLOCKED_V6 as $cidr ) {
			if ( self::inRange( $packed, $cidr ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a packed address falls inside a CIDR range of the same family.
	 *
	 * @param string $packed Packed address.
	 * @param string $cidr   Range, e.g. 10.0.0.0/8.
	 */
	private static function inRange( string $packed, string $cidr ): bool {
		[ $base, $bits ] = explode( '/', $cidr );
		$range           = inet_pton( $base );
		if ( false === $range || strlen( $range ) !== strlen( $packed ) ) {
			return false;
		}
		$bits  = (int) $bits;
		$bytes = intdiv( $bits, 8 );
		if ( substr( $packed, 0, $bytes ) !== substr( $range, 0, $bytes ) ) {
			return false;
		}
		$rest = $bits % 8;
		if ( 0 === $rest ) {
			return true;
		}
		$mask = ( 0xFF << ( 8 - $rest ) ) & 0xFF;
		return ( ord( $packed[ $bytes ] ) & $mask ) === ( ord( $range[ $bytes ] ) & $mask );
	}
}
