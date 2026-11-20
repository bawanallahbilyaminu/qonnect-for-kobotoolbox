<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Support;

use Qonnect\Kobo\Kobo\Http\HostResolver;

/**
 * DNS stand-in with a fixed table. Documentation ranges (203.0.113.0/24,
 * 2001:db8::/32) play the public addresses. Records every lookup.
 */
final class FakeResolver implements HostResolver {

	public const TABLE = [
		'mock-kobo.test'       => [ '203.0.113.50' ],
		'kobo.example.org'     => [ '203.0.113.10' ],
		'dual.example.org'     => [ '203.0.113.11', '2001:db8::11' ],
		'intranet.example.org' => [ '192.168.1.10' ],
		'sneaky.example.org'   => [ '203.0.113.12', '10.0.0.7' ],
		'meta.example.org'     => [ '169.254.169.254' ],
		'v6local.example.org'  => [ 'fd00::5' ],
		'mapped.example.org'   => [ '::ffff:127.0.0.1' ],
	];

	/** @var string[] */
	public array $lookups = [];

	/** @var array<string, string[]> */
	public array $table = self::TABLE;

	public function resolve( string $host ): array {
		$this->lookups[] = $host;
		return $this->table[ $host ] ?? [];
	}
}
