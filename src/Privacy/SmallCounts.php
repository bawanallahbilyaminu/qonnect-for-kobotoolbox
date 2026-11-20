<?php
/**
 * Counts of an aggregate-only form, so no small group can be worked out.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Privacy;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Forms\Form;
use Qonnect\Kobo\Store\DataQuery;
use Qonnect\Kobo\Store\SubmissionReader;

/**
 * FR-50 with FR-51: on an aggregate-only form, the form's answers leave the
 * site only as summary counts, and no count may reveal a group smaller
 * than the minimum group size k, alone or by subtraction.
 *
 * - The total (no filter) is shown exactly: it identifies nobody.
 * - One equality filter: the field's whole distribution goes through
 *   Policy::applyKThreshold(), the same rule as any grouping of that field. The
 *   count is exact only when its value is a named group there. Otherwise it
 *   is "fewer than k" when it is under k (zero included, so "none" and
 *   "a few" look the same), or nothing when it is k or more but was merged
 *   to protect a smaller group beside it. So the total minus the shown
 *   counts is always "Other", at least k, and two groupings of the
 *   same field cannot be combined to find a small group.
 * - Two or more filters, or a date range, are refused: their combinations
 *   (a count with a filter and the same count with one more) can isolate a
 *   handful of people, and no single threshold prevents that.
 *
 * Applied in GET /count and in the Count block and shortcode before
 * anything is cached, under every set of privacy rules.
 */
final class SmallCounts {

	public const BELOW_THRESHOLD = 'below_threshold';
	public const SUPPRESSED      = 'suppressed';

	/**
	 * Refusal codes for requests that cannot be answered on such a form.
	 */
	public const TOO_MANY_FILTERS = 'too_many_filters';
	public const DATE_RANGE       = 'date_range';

	/**
	 * Why a query cannot run on an aggregate-only form, or null.
	 *
	 * @param DataQuery $query Validated query.
	 */
	public static function refusal( DataQuery $query ): ?string {
		if ( null !== $query->from || null !== $query->to ) {
			return self::DATE_RANGE;
		}
		return count( $query->filters ) > 1 ? self::TOO_MANY_FILTERS : null;
	}

	/**
	 * The count body: exact count, or "fewer than" k, or nothing.
	 *
	 * @param SubmissionReader $reader Store.
	 * @param Form             $form   Form (aggregate only).
	 * @param DataQuery        $query  Validated query with at most one filter and no dates.
	 * @param int              $k      Minimum group size.
	 * @return array{form_id: int, count: int|null, fewer_than: int|null, reason: string|null, k: int}
	 */
	public static function body( SubmissionReader $reader, Form $form, DataQuery $query, int $k ): array {
		$body = [
			'form_id'    => $form->id(),
			'count'      => null,
			'fewer_than' => null,
			'reason'     => null,
			'k'          => $k,
		];
		if ( [] === $query->filters ) {
			$body['count'] = $reader->countMatching( $form->id(), $query );
			return $body;
		}
		$path  = (string) array_key_first( $query->filters );
		$value = (string) $query->filters[ $path ];

		$counts = $reader->valueCounts( $form->id(), $path );
		if ( $k <= 1 ) {
			$body['count'] = (int) ( $counts[ $value ] ?? 0 ); // Minimum group size off: exact.
			return $body;
		}
		$groups = [];
		foreach ( $counts as $key => $n ) {
			$groups[] = [
				'key' => (string) $key,
				'n'   => (int) $n,
				'sum' => 0.0,
			];
		}
		foreach ( Policy::applyKThreshold( $groups, $k )['groups'] as $group ) {
			if ( $group['key'] === $value ) {
				$body['count'] = $group['n'];
				return $body;
			}
		}
		if ( (int) ( $counts[ $value ] ?? 0 ) < $k ) {
			$body['fewer_than'] = $k;
			$body['reason']     = self::BELOW_THRESHOLD;
		} else {
			$body['reason'] = self::SUPPRESSED;
		}
		return $body;
	}
}
