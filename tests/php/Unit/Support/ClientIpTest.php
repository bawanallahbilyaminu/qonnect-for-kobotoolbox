<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Support;

use Qonnect\Kobo\Support\ClientIp;
use Qonnect\Kobo\Tests\Unit\TestCase;

/**
 * SEC-07 behind proxies: X-Forwarded-For counts only when the request came
 * from a trusted proxy (QONNECT_TRUSTED_PROXIES), read from the right.
 */
final class ClientIpTest extends TestCase {

	private const PROXIES = [ '10.0.0.0/8', '192.0.2.10', '2001:db8::/32' ];

	public function test_ts6_without_trusted_proxies_a_spoofed_header_is_ignored(): void {
		self::assertSame( '198.51.100.7', ClientIp::resolve( '198.51.100.7', '203.0.113.99', [] ) );
		self::assertSame( '198.51.100.7', ClientIp::resolve( '198.51.100.7', '203.0.113.99, 10.0.0.1', [] ) );
	}

	public function test_a_header_from_an_untrusted_sender_is_ignored(): void {
		// The visitor talks to the site directly and writes the header itself.
		self::assertSame( '198.51.100.7', ClientIp::resolve( '198.51.100.7', '203.0.113.99', self::PROXIES ) );
	}

	public function test_through_a_trusted_proxy_the_client_is_the_right_most_untrusted_hop(): void {
		self::assertSame( '203.0.113.5', ClientIp::resolve( '10.1.2.3', '203.0.113.5', self::PROXIES ) );
		// A chain: client, CDN edge (trusted), load balancer (REMOTE_ADDR, trusted).
		self::assertSame( '203.0.113.5', ClientIp::resolve( '10.1.2.3', '203.0.113.5, 192.0.2.10', self::PROXIES ) );
	}

	public function test_ts6_a_client_cannot_pick_its_address_by_prefixing_the_header(): void {
		// The visitor sent "X-Forwarded-For: 1.2.3.4"; the trusted proxy appended the real address.
		self::assertSame( '203.0.113.5', ClientIp::resolve( '10.1.2.3', '1.2.3.4, 203.0.113.5', self::PROXIES ) );
		// Faking a trusted hop on the left does not help either.
		self::assertSame( '203.0.113.5', ClientIp::resolve( '10.1.2.3', '10.9.9.9, 203.0.113.5, 192.0.2.10', self::PROXIES ) );
	}

	public function test_every_hop_trusted_gives_the_left_most_and_garbage_stops_the_walk(): void {
		self::assertSame( '10.0.0.2', ClientIp::resolve( '10.1.2.3', '10.0.0.2, 192.0.2.10', self::PROXIES ) );
		self::assertSame( '192.0.2.10', ClientIp::resolve( '10.1.2.3', '203.0.113.5, not-an-ip, 192.0.2.10', self::PROXIES ) );
		self::assertSame( '10.1.2.3', ClientIp::resolve( '10.1.2.3', '', self::PROXIES ), 'No header: the proxy itself' );
	}

	public function test_ipv6_ports_and_brackets(): void {
		self::assertSame( '2001:db9::1', ClientIp::resolve( '2001:db8::5', '2001:db9::1', self::PROXIES ) );
		self::assertSame( '2001:db9::1', ClientIp::resolve( '2001:db8::5', '[2001:db9::1]:443', self::PROXIES ) );
		self::assertSame( '203.0.113.5', ClientIp::resolve( '10.1.2.3', '203.0.113.5:51234', self::PROXIES ) );
		self::assertSame( ClientIp::UNKNOWN, ClientIp::resolve( 'garbage', '203.0.113.5', self::PROXIES ) );
	}

	public function test_ranges_match_by_prefix(): void {
		self::assertTrue( ClientIp::inRange( '10.255.0.1', '10.0.0.0/8' ) );
		self::assertFalse( ClientIp::inRange( '11.0.0.1', '10.0.0.0/8' ) );
		self::assertTrue( ClientIp::inRange( '192.168.1.130', '192.168.1.128/25' ) );
		self::assertFalse( ClientIp::inRange( '192.168.1.127', '192.168.1.128/25' ) );
		self::assertTrue( ClientIp::inRange( '192.0.2.10', '192.0.2.10' ) );
		self::assertFalse( ClientIp::inRange( '192.0.2.11', '192.0.2.10' ) );
		self::assertTrue( ClientIp::inRange( '2001:db8:ffff::1', '2001:db8::/32' ) );
		self::assertFalse( ClientIp::inRange( '10.0.0.1', '2001:db8::/32' ), 'IPv4 never matches an IPv6 range' );
		self::assertTrue( ClientIp::inRange( '8.8.8.8', '0.0.0.0/0' ) );
	}

	public function test_the_constant_accepts_a_list_or_a_string_and_counts_invalid_entries(): void {
		self::assertSame(
			[
				'ranges'  => [ '10.0.0.0/8', '2001:db8::/32' ],
				'invalid' => 3,
			],
			ClientIp::parseRanges( '10.0.0.0/8, 2001:db8::/32, 10.0.0.0/33, example.com, 1.2.3.4/x' )
		);
		self::assertSame(
			[
				'ranges'  => [ '192.0.2.10' ],
				'invalid' => 1,
			],
			ClientIp::parseRanges( [ '192.0.2.10', '', 42 ] )
		);
		self::assertSame( 1, ClientIp::parseRanges( true )['invalid'] );
		self::assertSame(
			[
				'ranges'  => [],
				'invalid' => 0,
			],
			ClientIp::trustedProxies(),
			'Not defined: REMOTE_ADDR only'
		);
	}
}
