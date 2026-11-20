<?php
/**
 * Applies the field allowlist to submission records.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Privacy;

defined( 'ABSPATH' ) || exit;

/**
 * Privacy at the sync boundary (FR-13, FR-32): a record keeps
 * only the answers of shared fields. Runs before anything is written, and
 * again on every read, so a value that is not shared can reach neither the
 * database nor a caller.
 *
 * Kobo records use full paths as keys (`household/size`); a repeat is one key
 * holding a list of items whose keys are full paths too
 * (`household/members` => [ { `household/members/member_age`: ... } ]).
 * A scalar is kept only when its exact path is shared; a list is kept only
 * when a shared field lies below it, and its items are filtered the same way.
 * Every other key (Kobo metadata such as `_geolocation`, `_attachments`,
 * `_submitted_by`, `meta/rootUuid`, `__version__`) is dropped.
 */
final class Policy {

	/**
	 * Aggregate reasons (FR-51).
	 */
	public const BELOW_THRESHOLD = 'below_threshold';
	public const NO_DATA         = 'no_data';

	/**
	 * Shared answers of a record.
	 *
	 * @param array<mixed> $record  Kobo record (or a stored one).
	 * @param Allowlist    $allowed Shared fields.
	 * @return array<string, mixed>
	 */
	public function filterRecord( array $record, Allowlist $allowed ): array {
		$out = [];
		foreach ( $record as $key => $value ) {
			$key = (string) $key;
			if ( is_array( $value ) ) {
				if ( $allowed->allowsBelow( $key ) && self::isList( $value ) ) {
					$out[ $key ] = $this->filterItems( $value, $allowed );
				}
				continue;
			}
			if ( $allowed->allows( $key ) ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	/**
	 * Coordinates from the shared geopoint's own answer ("lat lng alt
	 * accuracy"), or null when no geopoint is shared or the answer is not a
	 * valid point.
	 *
	 * @param array<string, mixed> $shared  Filtered record.
	 * @param Allowlist            $allowed Shared fields.
	 * @return array{0: float, 1: float}|null
	 */
	public function coordinates( array $shared, Allowlist $allowed ): ?array {
		$path = $allowed->geopointPath();
		if ( null === $path || ! isset( $shared[ $path ] ) || ! is_string( $shared[ $path ] ) ) {
			return null;
		}
		$parts = preg_split( '/\s+/', trim( $shared[ $path ] ) );
		if ( ! is_array( $parts ) || count( $parts ) < 2 || ! is_numeric( $parts[0] ) || ! is_numeric( $parts[1] ) ) {
			return null;
		}
		$lat = (float) $parts[0];
		$lng = (float) $parts[1];
		if ( $lat < -90.0 || $lat > 90.0 || $lng < -180.0 || $lng > 180.0 ) {
			return null;
		}
		return [ $lat, $lng ];
	}

	/**
	 * Indexed copies of shared answers for qonnect_submission_values.
	 *
	 * @param array<string, mixed> $shared  Filtered record.
	 * @param Allowlist            $allowed Shared fields.
	 * @return array<string, array{text: string|null, num: float|null}> By path.
	 */
	public function indexedValues( array $shared, Allowlist $allowed ): array {
		$out = [];
		foreach ( $allowed->indexedPaths() as $path ) {
			if ( ! isset( $shared[ $path ] ) || ! is_scalar( $shared[ $path ] ) ) {
				continue;
			}
			$text         = (string) $shared[ $path ];
			$out[ $path ] = [
				'text' => '' === $text ? null : mb_substr( $text, 0, 190 ),
				'num'  => is_numeric( $text ) ? (float) $text : null,
			];
		}
		return $out;
	}

	/**
	 * FR-51 minimum group size (k-anonymity for aggregates): no group of fewer
	 * than $k records leaves the site, and none can be worked out from the
	 * others.
	 *
	 * 1. Groups with fewer than $k records are merged into "Other".
	 * 2. While "Other" holds fewer than $k records (but some), the smallest
	 *    named group joins it too, so a hidden group cannot be found by
	 *    subtracting the shown ones from a total shown elsewhere (the Count
	 *    block).
	 * 3. If no named group is left, nothing is shown: reason below_threshold.
	 *    No groups at all: reason no_data.
	 *
	 * Groups keep their order; "Other" is returned on its own. For sums and
	 * averages, n is the number of records with a numeric answer, so the
	 * threshold applies to the records behind every number.
	 *
	 * @param array<int, array{key: string, n: int, sum: float}> $groups Raw groups.
	 * @param int                                                $k      Minimum group size (at least 1).
	 * @return array{groups: array<int, array{key: string, n: int, sum: float}>, other: array{n: int, sum: float}|null, reason: string|null}
	 */
	public static function applyKThreshold( array $groups, int $k ): array {
		$k = max( 1, $k );
		if ( [] === $groups ) {
			return [
				'groups' => [],
				'other'  => null,
				'reason' => self::NO_DATA,
			];
		}
		$visible = [];
		$other   = [
			'n'   => 0,
			'sum' => 0.0,
		];
		foreach ( $groups as $group ) {
			if ( $group['n'] >= $k ) {
				$visible[] = $group;
			} else {
				$other['n']   += $group['n'];
				$other['sum'] += $group['sum'];
			}
		}
		while ( $other['n'] > 0 && $other['n'] < $k && [] !== $visible ) {
			$smallest = 0;
			foreach ( $visible as $i => $group ) {
				if ( $group['n'] <= $visible[ $smallest ]['n'] ) {
					$smallest = $i; // Ties: the group listed last joins first.
				}
			}
			$other['n']   += $visible[ $smallest ]['n'];
			$other['sum'] += $visible[ $smallest ]['sum'];
			array_splice( $visible, $smallest, 1 );
		}
		if ( [] === $visible ) {
			return [
				'groups' => [],
				'other'  => null,
				'reason' => self::BELOW_THRESHOLD,
			];
		}
		return [
			'groups' => $visible,
			'other'  => $other['n'] > 0 ? $other : null,
			'reason' => null,
		];
	}

	/**
	 * Filters the items of a repeat.
	 *
	 * @param array<int, mixed> $items   Repeat items.
	 * @param Allowlist         $allowed Shared fields.
	 * @return array<int, array<string, mixed>>
	 */
	private function filterItems( array $items, Allowlist $allowed ): array {
		$out = [];
		foreach ( $items as $item ) {
			// Items keep their position, so a repeat's count survives even
			// when an item has no shared answer.
			$out[] = is_array( $item ) ? $this->filterRecord( $item, $allowed ) : [];
		}
		return $out;
	}

	/**
	 * array_is_list() for PHP 8.0.
	 *
	 * @param array<mixed> $value Array.
	 */
	private static function isList( array $value ): bool {
		return [] === $value || array_keys( $value ) === range( 0, count( $value ) - 1 );
	}
}
