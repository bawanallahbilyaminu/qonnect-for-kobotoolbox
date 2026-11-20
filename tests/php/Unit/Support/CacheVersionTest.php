<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Support;

use Qonnect\Kobo\Support\CacheVersion;
use Qonnect\Kobo\Tests\Support\InMemoryOptions;
use Qonnect\Kobo\Tests\Support\InMemoryWpdb;
use Qonnect\Kobo\Tests\Unit\TestCase;

/**
 * Per-form cache invalidation: qonnect_cache_version_{form} and the form's
 * cache transients.
 */
final class CacheVersionTest extends TestCase {

	use InMemoryOptions;

	private InMemoryWpdb $wpdb;
	private CacheVersion $cache;

	protected function setUp(): void {
		parent::setUp();
		$this->wpdb  = new InMemoryWpdb();
		$this->cache = new CacheVersion( $this->wpdb );
		$this->stubOptions( $this->wpdb );
	}

	public function test_bump_increments_the_form_version(): void {
		self::assertSame( 0, $this->cache->current( 1 ) );
		self::assertSame( 1, $this->cache->bump( 1 ) );
		self::assertSame( 2, $this->cache->bump( 1 ) );
		self::assertSame( 0, $this->cache->current( 2 ), 'Other forms are untouched' );
	}

	public function test_clear_deletes_only_that_forms_transients(): void {
		foreach ( [ 'qonnect_c1_count_a', 'qonnect_c1_table_b', 'qonnect_c10_count_a', 'qonnect_c2_count_a', 'other_plugin_c1_x' ] as $key ) {
			$this->seedTransient( $this->wpdb, $key );
		}

		self::assertSame( 2, $this->cache->clear( 1 ) );
		self::assertSame( [ 'other_plugin_c1_x', 'qonnect_c10_count_a', 'qonnect_c2_count_a' ], $this->transientKeys( $this->wpdb ), 'Form 10 is not form 1' );
	}

	public function test_invalidate_bumps_and_clears_each_form(): void {
		$this->seedTransient( $this->wpdb, CacheVersion::transientPrefix( 3 ) . 'x' );
		$this->seedTransient( $this->wpdb, CacheVersion::transientPrefix( 4 ) . 'x' );

		$this->cache->invalidate( [ 3, 4 ] );

		self::assertSame( 1, $this->cache->current( 3 ) );
		self::assertSame( 1, $this->cache->current( 4 ) );
		self::assertSame( [], $this->transientKeys( $this->wpdb ) );
	}
}
