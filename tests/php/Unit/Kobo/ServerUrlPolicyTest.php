<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Kobo;

use Qonnect\Kobo\Kobo\Http\BlockedServerUrl;
use Qonnect\Kobo\Kobo\Http\ServerUrlPolicy;
use Qonnect\Kobo\Tests\Support\FakeResolver;
use Qonnect\Kobo\Tests\Unit\TestCase;

/**
 * SSRF guard for admin-entered server URLs (SEC-13).
 */
final class ServerUrlPolicyTest extends TestCase {

	private FakeResolver $resolver;

	protected function setUp(): void {
		parent::setUp();
		$this->resolver = new FakeResolver();
	}

	private function policy( bool $allowPrivate = false ): ServerUrlPolicy {
		return new ServerUrlPolicy( $this->resolver, $allowPrivate );
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function accepted(): array {
		return [
			'global'             => [ 'https://kf.kobotoolbox.org', 'https://kf.kobotoolbox.org' ],
			'eu, trailing slash' => [ 'https://eu.kobotoolbox.org/', 'https://eu.kobotoolbox.org' ],
			'upper case host'    => [ ' HTTPS://KF.KoboToolbox.org ', 'https://kf.kobotoolbox.org' ],
			'self-hosted public' => [ 'https://kobo.example.org', 'https://kobo.example.org' ],
			'explicit 443'       => [ 'https://kobo.example.org:443', 'https://kobo.example.org:443' ],
			'dual stack public'  => [ 'https://dual.example.org/kpi/', 'https://dual.example.org/kpi' ],
			'public IP literal'  => [ 'https://203.0.113.20', 'https://203.0.113.20' ],
		];
	}

	/**
	 * @dataProvider accepted
	 */
	public function test_public_https_servers_are_accepted( string $url, string $canonical ): void {
		self::assertSame( $canonical, $this->policy()->check( $url ) );
	}

	public function test_known_servers_and_ip_literals_skip_dns(): void {
		$policy = $this->policy();
		$policy->check( 'https://kf.kobotoolbox.org' );
		$policy->check( 'https://eu.kobotoolbox.org' );
		$policy->check( 'https://203.0.113.20' );

		self::assertSame( [], $this->resolver->lookups );
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function refused(): array {
		return [
			'plain http public'      => [ 'http://kf.kobotoolbox.org', BlockedServerUrl::REASON_INSECURE ],
			'ftp'                    => [ 'ftp://kobo.example.org', BlockedServerUrl::REASON_INVALID ],
			'no scheme'              => [ 'kf.kobotoolbox.org', BlockedServerUrl::REASON_INVALID ],
			'empty'                  => [ '   ', BlockedServerUrl::REASON_INVALID ],
			'too long'               => [ 'https://kobo.example.org/' . str_repeat( 'a', 250 ), BlockedServerUrl::REASON_INVALID ],
			'credentials'            => [ 'https://user:S3cretPw9@kf.kobotoolbox.org', BlockedServerUrl::REASON_INVALID ],
			'query'                  => [ 'https://kf.kobotoolbox.org/?next=/', BlockedServerUrl::REASON_INVALID ],
			'fragment'               => [ 'https://kf.kobotoolbox.org/#x', BlockedServerUrl::REASON_INVALID ],
			'custom port public'     => [ 'https://kobo.example.org:8443', BlockedServerUrl::REASON_PORT ],
			'localhost'              => [ 'https://localhost', BlockedServerUrl::REASON_PRIVATE ],
			'sub.localhost'          => [ 'https://kobo.localhost', BlockedServerUrl::REASON_PRIVATE ],
			'loopback v4'            => [ 'https://127.0.0.1', BlockedServerUrl::REASON_PRIVATE ],
			'loopback v6'            => [ 'https://[::1]', BlockedServerUrl::REASON_PRIVATE ],
			'unspecified'            => [ 'https://0.0.0.0', BlockedServerUrl::REASON_PRIVATE ],
			'private 10'             => [ 'https://10.1.2.3', BlockedServerUrl::REASON_PRIVATE ],
			'private 172.16'         => [ 'https://172.20.0.1', BlockedServerUrl::REASON_PRIVATE ],
			'private 192.168'        => [ 'https://192.168.0.1', BlockedServerUrl::REASON_PRIVATE ],
			'CGNAT'                  => [ 'https://100.64.0.1', BlockedServerUrl::REASON_PRIVATE ],
			'cloud metadata literal' => [ 'https://169.254.169.254', BlockedServerUrl::REASON_PRIVATE ],
			'IPv4-mapped loopback'   => [ 'https://[::ffff:127.0.0.1]', BlockedServerUrl::REASON_PRIVATE ],
			'unique local v6'        => [ 'https://[fd12::1]', BlockedServerUrl::REASON_PRIVATE ],
			'link-local v6'          => [ 'https://[fe80::1]', BlockedServerUrl::REASON_PRIVATE ],
			'resolves private'       => [ 'https://intranet.example.org', BlockedServerUrl::REASON_PRIVATE ],
			'one private address'    => [ 'https://sneaky.example.org', BlockedServerUrl::REASON_PRIVATE ],
			'resolves to metadata'   => [ 'https://meta.example.org', BlockedServerUrl::REASON_PRIVATE ],
			'resolves v6 private'    => [ 'https://v6local.example.org', BlockedServerUrl::REASON_PRIVATE ],
			'resolves mapped v6'     => [ 'https://mapped.example.org', BlockedServerUrl::REASON_PRIVATE ],
			'does not resolve'       => [ 'https://nowhere.example.org', BlockedServerUrl::REASON_UNRESOLVABLE ],
		];
	}

	/**
	 * @dataProvider refused
	 */
	public function test_sec13_unsafe_urls_are_refused( string $url, string $reason ): void {
		try {
			$this->policy()->check( $url );
			self::fail( 'Expected BlockedServerUrl for ' . $url );
		} catch ( BlockedServerUrl $e ) {
			self::assertSame( $reason, $e->reason() );
			self::assertStringNotContainsString( 'S3cretPw9', $e->getMessage(), 'URL credentials are never echoed' );
		}
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function lanServers(): array {
		return [
			'https private IP'   => [ 'https://10.1.2.3', 'https://10.1.2.3' ],
			'http private IP'    => [ 'http://192.168.0.20:8000/', 'http://192.168.0.20:8000' ],
			'resolves private'   => [ 'http://intranet.example.org', 'http://intranet.example.org' ],
			'loopback v6'        => [ 'http://[::1]:8787', 'http://[::1]:8787' ],
			'localhost any port' => [ 'http://localhost:8787', 'http://localhost:8787' ],
		];
	}

	/**
	 * @dataProvider lanServers
	 */
	public function test_constant_allows_private_servers_including_http( string $url, string $canonical ): void {
		self::assertSame( $canonical, $this->policy( true )->check( $url ) );
	}

	public function test_constant_still_requires_https_and_standard_port_for_public_hosts(): void {
		foreach ( [
			'http://kf.kobotoolbox.org'     => BlockedServerUrl::REASON_INSECURE,
			'https://kobo.example.org:8443' => BlockedServerUrl::REASON_PORT,
		] as $url => $reason ) {
			try {
				$this->policy( true )->check( $url );
				self::fail( 'Expected BlockedServerUrl for ' . $url );
			} catch ( BlockedServerUrl $e ) {
				self::assertSame( $reason, $e->reason() );
			}
		}
	}

	public function test_public_ip_classification(): void {
		foreach ( [ '8.8.8.8', '203.0.113.5', '2001:4860:4860::8888', '64:ff9b::808:808' ] as $ip ) {
			self::assertTrue( ServerUrlPolicy::isPublicIp( $ip ), $ip );
		}
		foreach ( [ '127.0.0.1', '10.0.0.1', '172.31.255.255', '192.168.1.1', '169.254.1.1', '100.127.0.1', '224.0.0.1', '255.255.255.255', '::1', 'fe80::1', 'fc00::1', 'ff02::1', '::ffff:10.0.0.1', '64:ff9b::7f00:1', 'not-an-ip' ] as $ip ) {
			self::assertFalse( ServerUrlPolicy::isPublicIp( $ip ), $ip );
		}
		self::assertTrue( ServerUrlPolicy::isPublicIp( '172.32.0.1' ), 'Just outside 172.16.0.0/12' );
		self::assertTrue( ServerUrlPolicy::isPublicIp( '100.128.0.1' ), 'Just outside 100.64.0.0/10' );
	}
}
