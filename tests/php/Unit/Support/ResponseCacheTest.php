<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Support;

use Qonnect\Kobo\Support\CacheVersion;
use Qonnect\Kobo\Support\ResponseCache;
use Qonnect\Kobo\Tests\Support\FixtureForms as F;
use Qonnect\Kobo\Tests\Support\InMemoryOptions;
use Qonnect\Kobo\Tests\Support\InMemoryTransients;
use Qonnect\Kobo\Tests\Support\InMemoryWpdb;
use Qonnect\Kobo\Tests\Unit\TestCase;

/**
 * Public responses cached by (route, arguments, cache version, shared
 * fields) for cache_ttl seconds.
 */
final class ResponseCacheTest extends TestCase {

	use InMemoryOptions;
	use InMemoryTransients;

	private InMemoryWpdb $wpdb;
	private CacheVersion $versions;
	private ResponseCache $cache;

	protected function setUp(): void {
		parent::setUp();
		$this->wpdb     = new InMemoryWpdb();
		$this->versions = new CacheVersion( $this->wpdb );
		$this->cache    = new ResponseCache( $this->versions );
		$this->stubOptions( $this->wpdb );
		$this->stubTransients( $this->wpdb );
	}

	public function test_a_response_is_found_by_route_and_arguments_in_any_order(): void {
		$allowed = F::sharing( F::form( F::GROUPED ), [ 'household/size' ] );
		$this->cache->set(
			7,
			'data',
			[
				'page'     => 1,
				'per_page' => 25,
			],
			$allowed,
			[ 'total' => 3 ]
		);

		self::assertSame(
			[ 'total' => 3 ],
			$this->cache->get(
				7,
				'data',
				[
					'per_page' => 25,
					'page'     => 1,
				],
				$allowed
			)
		);
		self::assertNull(
			$this->cache->get(
				7,
				'count',
				[
					'page'     => 1,
					'per_page' => 25,
				],
				$allowed
			),
			'Another route'
		);
		self::assertNull(
			$this->cache->get(
				7,
				'data',
				[
					'page'     => 2,
					'per_page' => 25,
				],
				$allowed
			),
			'Other arguments'
		);
		self::assertNull(
			$this->cache->get(
				8,
				'data',
				[
					'page'     => 1,
					'per_page' => 25,
				],
				$allowed
			),
			'Another form'
		);
	}

	public function test_a_new_cache_version_or_other_shared_fields_miss(): void {
		$form    = F::form( F::GROUPED );
		$allowed = F::sharing( $form, [ 'household/size' ] );
		$this->cache->set( 7, 'count', [], $allowed, [ 'count' => 3 ] );

		self::assertNull( $this->cache->get( 7, 'count', [], F::sharing( $form, [ 'household/size', 'monthly_income' ] ) ), 'Shared fields changed' );
		$this->versions->bump( 7 );
		self::assertNull( $this->cache->get( 7, 'count', [], $allowed ), 'A sync changed the rows' );
	}

	public function test_keys_use_the_forms_prefix_so_invalidation_clears_them(): void {
		$allowed = F::sharing( F::form( F::GROUPED ), [ 'household/size' ] );
		$this->cache->set( 7, 'count', [], $allowed, [ 'count' => 3 ] );
		self::assertStringStartsWith( 'qonnect_c7_', $this->transientKeys( $this->wpdb )[0] );

		$this->versions->invalidate( [ 7 ] );
		self::assertSame( [], $this->transientKeys( $this->wpdb ) );
	}

	public function test_the_ttl_comes_from_the_settings_and_is_clamped(): void {
		self::assertSame( ResponseCache::DEFAULT_TTL, ResponseCache::ttl() );
		$this->options['qonnect_settings'] = [ 'cache_ttl' => 600 ];
		self::assertSame( 600, ResponseCache::ttl() );
		$this->options['qonnect_settings'] = [ 'cache_ttl' => 1 ];
		self::assertSame( 30, ResponseCache::ttl() );
		$this->options['qonnect_settings'] = [ 'cache_ttl' => 10 ** 9 ];
		self::assertSame( 86400, ResponseCache::ttl() );
		$this->options['qonnect_settings'] = [ 'cache_ttl' => 'soon' ];
		self::assertSame( ResponseCache::DEFAULT_TTL, ResponseCache::ttl() );
	}

	public function test_the_cache_ttl_filter_sets_it_within_range(): void {
		foreach ( [ [ 900, 900 ], [ 5, 30 ], [ 10 ** 9, 86400 ], [ 'never', ResponseCache::DEFAULT_TTL ] ] as [ $filtered, $expected ] ) {
			\Brain\Monkey\Functions\when( 'apply_filters' )->alias( static fn( string $hook, $value ) => 'qonnect_cache_ttl' === $hook ? $filtered : $value );
			self::assertSame( $expected, ResponseCache::ttl() );
		}
	}
}
