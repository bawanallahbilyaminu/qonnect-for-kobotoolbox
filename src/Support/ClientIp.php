<?php
/**
 * The client address used for the public rate limit.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Which address a public request counts against (SEC-07).
 *
 * By default it is REMOTE_ADDR, because X-Forwarded-For is written by the
 * client and anyone can fake it. A site behind a reverse proxy or CDN can
 * define QONNECT_TRUSTED_PROXIES in wp-config.php: a list of IP addresses or
 * CIDR ranges (an array, or a comma-separated string), for example
 * `define( 'QONNECT_TRUSTED_PROXIES', '10.0.0.0/8, 2001:db8::/32' );`.
 *
 * Only when REMOTE_ADDR is inside one of those ranges is X-Forwarded-For
 * read, from right to left, skipping addresses that are themselves trusted;
 * the first untrusted address is the client. Addresses a client put on the
 * left of the header are never reached while an untrusted hop sits to their
 * right. When every hop is trusted the left-most one is used; a malformed
 * hop ends the walk at the last trusted address.
 */
final class ClientIp {

	public const CONSTANT = 'QONNECT_TRUSTED_PROXIES';
	public const UNKNOWN  = 'unknown';

	/**
	 * The client of the current request.
	 */
	public static function current(): string {
		$remote    = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';
		$forwarded = isset( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) : '';
		return self::resolve( $remote, $forwarded, self::trustedProxies()['ranges'] );
	}

	/**
	 * The client for these request values and trusted ranges.
	 *
	 * @param string   $remote    REMOTE_ADDR.
	 * @param string   $forwarded X-Forwarded-For.
	 * @param string[] $ranges    Valid trusted ranges.
	 */
	public static function resolve( string $remote, string $forwarded, array $ranges ): string {
		$remote = self::address( $remote );
		if ( null === $remote ) {
			return self::UNKNOWN;
		}
		if ( [] === $ranges || ! self::trusted( $remote, $ranges ) || '' === trim( $forwarded ) ) {
			return $remote;
		}
		$client = $remote;
		foreach ( array_reverse( explode( ',', $forwarded ) ) as $hop ) {
			$address = self::address( $hop );
			if ( null === $address ) {
				return $client;
			}
			$client = $address;
			if ( ! self::trusted( $address, $ranges ) ) {
				return $address;
			}
		}
		return $client;
	}

	/**
	 * QONNECT_TRUSTED_PROXIES, parsed: the valid ranges and how many entries
	 * were not valid (for the Status page).
	 *
	 * @return array{ranges: string[], invalid: int}
	 */
	public static function trustedProxies(): array {
		if ( ! defined( self::CONSTANT ) ) {
			return [
				'ranges'  => [],
				'invalid' => 0,
			];
		}
		return self::parseRanges( constant( self::CONSTANT ) );
	}

	/**
	 * Parses a list of addresses and CIDR ranges.
	 *
	 * @param mixed $value Array or comma-separated string.
	 * @return array{ranges: string[], invalid: int}
	 */
	public static function parseRanges( $value ): array {
		$items   = is_array( $value ) ? $value : ( is_string( $value ) ? explode( ',', $value ) : [] );
		$ranges  = [];
		$invalid = 0;
		foreach ( $items as $item ) {
			if ( ! is_string( $item ) ) {
				++$invalid;
				continue;
			}
			$item = trim( $item );
			if ( '' === $item ) {
				continue;
			}
			if ( self::validRange( $item ) ) {
				$ranges[] = $item;
			} else {
				++$invalid;
			}
		}
		return [
			'ranges'  => array_values( array_unique( $ranges ) ),
			'invalid' => $invalid + ( is_array( $value ) || is_string( $value ) ? 0 : 1 ),
		];
	}

	/**
	 * Whether an address is inside any of the ranges.
	 *
	 * @param string   $address Valid IP address.
	 * @param string[] $ranges  Valid ranges.
	 */
	public static function trusted( string $address, array $ranges ): bool {
		foreach ( $ranges as $range ) {
			if ( self::inRange( $address, $range ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether an address is inside one range (an address or CIDR).
	 *
	 * @param string $address IP address.
	 * @param string $range   Address or CIDR range.
	 */
	public static function inRange( string $address, string $range ): bool {
		[ $network, $bits ] = array_pad( explode( '/', $range, 2 ), 2, null );
		$packed             = @inet_pton( $address ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- invalid input returns false.
		$base               = @inet_pton( (string) $network ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- invalid input returns false.
		if ( false === $packed || false === $base || strlen( $packed ) !== strlen( $base ) ) {
			return false;
		}
		$max  = strlen( $packed ) * 8;
		$bits = null === $bits ? $max : (int) $bits;
		if ( $bits < 0 || $bits > $max ) {
			return false;
		}
		$whole = intdiv( $bits, 8 );
		if ( substr( $packed, 0, $whole ) !== substr( $base, 0, $whole ) ) {
			return false;
		}
		$rest = $bits % 8;
		if ( 0 === $rest ) {
			return true;
		}
		$bits = 0xFF << ( 8 - $rest ) & 0xFF;
		return ( ord( $packed[ $whole ] ) & $bits ) === ( ord( $base[ $whole ] ) & $bits );
	}

	/**
	 * A valid address or CIDR range.
	 *
	 * @param string $range Candidate.
	 */
	private static function validRange( string $range ): bool {
		[ $network, $bits ] = array_pad( explode( '/', $range, 2 ), 2, null );
		if ( false === filter_var( $network, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		if ( null === $bits ) {
			return true;
		}
		$max = false !== filter_var( $network, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ? 32 : 128;
		return 1 === preg_match( '/^\d{1,3}$/', $bits ) && (int) $bits <= $max;
	}

	/**
	 * One header or REMOTE_ADDR value as a plain IP address, or null. Accepts
	 * "[v6]", "[v6]:port" and "v4:port", which some proxies write.
	 *
	 * @param string $value Raw value.
	 */
	private static function address( string $value ): ?string {
		$value = trim( $value );
		if ( 1 === preg_match( '/^\[([0-9a-fA-F:.]+)\](?::\d+)?$/', $value, $m ) ) {
			$value = $m[1];
		} elseif ( 1 === preg_match( '/^(\d{1,3}(?:\.\d{1,3}){3}):\d+$/', $value, $m ) ) {
			$value = $m[1];
		}
		return false !== filter_var( $value, FILTER_VALIDATE_IP ) ? $value : null;
	}
}
