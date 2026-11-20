<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Privacy;

use Qonnect\Kobo\Privacy\Policy;
use Qonnect\Kobo\Tests\Unit\TestCase;

/**
 * FR-51 minimum group size (T-P3, T-P4; release-blocking).
 */
final class KThresholdTest extends TestCase {

	/**
	 * Groups from counts, keyed a, b, c, ...
	 *
	 * @param int[] $counts Counts.
	 * @return array<int, array{key: string, n: int, sum: float}>
	 */
	private static function groups( array $counts ): array {
		$out = [];
		foreach ( array_values( $counts ) as $i => $n ) {
			$out[] = [
				'key' => chr( 97 + $i ),
				'n'   => $n,
				'sum' => (float) ( $n * 10 ),
			];
		}
		return $out;
	}

	/**
	 * Counts of the named groups.
	 *
	 * @param array{groups: array<int, array{key: string, n: int, sum: float}>, other: array{n: int, sum: float}|null, reason: string|null} $result Result.
	 * @return array<string, int>
	 */
	private static function counts( array $result ): array {
		$out = [];
		foreach ( $result['groups'] as $group ) {
			$out[ $group['key'] ] = $group['n'];
		}
		return $out;
	}

	public function test_tp3_small_groups_merge_into_other(): void {
		$result = Policy::applyKThreshold( self::groups( [ 12, 7, 3, 2 ] ), 5 );

		self::assertSame(
			[
				'a' => 12,
				'b' => 7,
			],
			self::counts( $result )
		);
		self::assertSame( 5, $result['other']['n'] ?? null );
		self::assertSame( 50.0, $result['other']['sum'] ?? null, 'Sums of merged groups add up in Other.' );
		self::assertNull( $result['reason'] );
	}

	public function test_tp4_every_group_below_k_returns_nothing(): void {
		$result = Policy::applyKThreshold( self::groups( [ 3, 2 ] ), 5 );

		self::assertSame( [], $result['groups'] );
		self::assertNull( $result['other'] );
		self::assertSame( Policy::BELOW_THRESHOLD, $result['reason'] );
	}

	public function test_other_below_k_takes_the_smallest_shown_group_too(): void {
		// Other would hold only 3: with the total known from a Count block, 3
		// could be worked out, so the 7 joins it.
		$result = Policy::applyKThreshold( self::groups( [ 12, 7, 3 ] ), 5 );

		self::assertSame( [ 'a' => 12 ], self::counts( $result ) );
		self::assertSame( 10, $result['other']['n'] ?? null );
	}

	public function test_only_other_left_means_nothing_is_shown(): void {
		$result = Policy::applyKThreshold( self::groups( [ 6, 3 ] ), 5 );

		self::assertSame( Policy::BELOW_THRESHOLD, $result['reason'] );
		self::assertSame( [], $result['groups'] );
	}

	public function test_no_group_or_number_below_k_ever_leaves(): void {
		mt_srand( 51 );
		for ( $run = 0; $run < 300; ++$run ) {
			$counts = [];
			for ( $i = 0, $n = mt_rand( 1, 12 ); $i < $n; ++$i ) {
				$counts[] = mt_rand( 1, 30 );
			}
			$k      = mt_rand( 2, 12 );
			$result = Policy::applyKThreshold( self::groups( $counts ), $k );
			foreach ( $result['groups'] as $group ) {
				self::assertGreaterThanOrEqual( $k, $group['n'] );
			}
			if ( null !== $result['other'] ) {
				self::assertGreaterThanOrEqual( $k, $result['other']['n'] );
			}
			$shown = array_sum( array_column( $result['groups'], 'n' ) ) + ( $result['other']['n'] ?? 0 );
			self::assertContains( $shown, [ 0, array_sum( $counts ) ], 'Nothing is dropped silently: shown is all or nothing.' );
		}
	}

	public function test_groups_at_k_are_shown_and_order_is_kept(): void {
		$result = Policy::applyKThreshold( self::groups( [ 5, 9, 5 ] ), 5 );

		self::assertSame(
			[
				'a' => 5,
				'b' => 9,
				'c' => 5,
			],
			self::counts( $result )
		);
		self::assertNull( $result['other'] );
	}

	public function test_no_groups_is_no_data(): void {
		self::assertSame( Policy::NO_DATA, Policy::applyKThreshold( [], 5 )['reason'] );
	}
}
