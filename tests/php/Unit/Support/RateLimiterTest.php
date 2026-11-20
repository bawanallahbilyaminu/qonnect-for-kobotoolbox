<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Support;

use Brain\Monkey\Functions;
use Qonnect\Kobo\Support\RateLimiter;
use Qonnect\Kobo\Tests\Support\FixedClock;
use Qonnect\Kobo\Tests\Support\InMemoryOptions;
use Qonnect\Kobo\Tests\Support\InMemoryTransients;
use Qonnect\Kobo\Tests\Support\InMemoryWpdb;
use Qonnect\Kobo\Tests\Unit\TestCase;

/**
 * SEC-07: 60 requests a minute per client IP on the public routes.
 */
final class RateLimiterTest extends TestCase {

	use InMemoryOptions;
	use InMemoryTransients;

	private InMemoryWpdb $wpdb;
	private FixedClock $clock;

	protected function setUp(): void {
		parent::setUp();
		$this->wpdb  = new InMemoryWpdb();
		$this->clock = new FixedClock();
		$this->stubOptions( $this->wpdb );
		$this->stubTransients( $this->wpdb );
		Functions\when( 'wp_salt' )->justReturn( 'synthetic-nonce-salt' );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ): string => trim( (string) $v ) );
	}

	protected function tearDown(): void {
		unset( $_SERVER['REMOTE_ADDR'] );
		parent::tearDown();
	}

	public function test_sec07_the_61st_request_in_a_minute_waits_for_the_window(): void {
		$limiter = new RateLimiter( $this->clock );
		for ( $i = 0; $i < RateLimiter::LIMIT; $i++ ) {
			self::assertSame( 0, $limiter->hit( '198.51.100.1' ) );
		}
		self::assertSame( RateLimiter::WINDOW, $limiter->hit( '198.51.100.1' ) );
		$this->clock->advance( 45 );
		self::assertSame( 15, $limiter->hit( '198.51.100.1' ), 'Seconds left in the window' );
		self::assertSame( 0, $limiter->hit( '198.51.100.2' ), 'Each client has its own count' );

		$this->clock->advance( 15 );
		self::assertSame( 0, $limiter->hit( '198.51.100.1' ), 'A new window' );
	}

	public function test_the_ip_is_kept_only_as_a_salted_hash(): void {
		( new RateLimiter( $this->clock ) )->hit( '198.51.100.1' );
		$keys = array_keys( $this->transients );
		self::assertCount( 1, $keys );
		self::assertMatchesRegularExpression( '/^qonnect_rl_[0-9a-f]{32}$/', $keys[0] );
		self::assertStringNotContainsString( '198.51.100.1', (string) json_encode( [ $this->transients, $this->wpdb->rows ] ) );
	}

	public function test_the_client_is_remote_addr_and_forwarded_headers_are_ignored(): void {
		$_SERVER['REMOTE_ADDR']          = '198.51.100.9';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '192.0.2.1';
		self::assertSame( '198.51.100.9', RateLimiter::clientIp() );
		unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );

		$_SERVER['REMOTE_ADDR'] = 'not an ip';
		self::assertSame( 'unknown', RateLimiter::clientIp() );
	}

	public function test_without_remote_addr_the_client_is_unknown(): void {
		unset( $_SERVER['REMOTE_ADDR'] );
		self::assertSame( 'unknown', RateLimiter::clientIp() );
	}
}
