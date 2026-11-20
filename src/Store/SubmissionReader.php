<?php
/**
 * Reads stored submissions for display.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Store;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Privacy\Allowlist;

/**
 * The read side the public REST routes use (FR-40–FR-42, FR-47): local
 * tables only, every row filtered by the current allowlist.
 */
interface SubmissionReader {

	/**
	 * One page of matching submissions and the total that match.
	 *
	 * @param int       $formId  Form id.
	 * @param Allowlist $allowed Shared fields now.
	 * @param DataQuery $query   Validated query.
	 * @return array{total: int, rows: StoredSubmission[]}
	 */
	public function search( int $formId, Allowlist $allowed, DataQuery $query ): array;

	/**
	 * Number of matching submissions (paging and search are ignored).
	 *
	 * @param int       $formId Form id.
	 * @param DataQuery $query  Validated query.
	 */
	public function countMatching( int $formId, DataQuery $query ): int;

	/**
	 * Records per stored value of one indexed field (choice, number or date
	 * outside repeats), from qonnect_submission_values. The caller has
	 * checked the path is shared. Used by the FR-50 small-count rule.
	 *
	 * @param int    $formId Form id.
	 * @param string $path   Indexed shared path.
	 * @return array<string, int> Value => records.
	 */
	public function valueCounts( int $formId, string $path ): array;

	/**
	 * Submissions with coordinates (from the shared geopoint), optionally in
	 * a box, at most $limit, in id order.
	 *
	 * @param int                                $formId  Form id.
	 * @param Allowlist                          $allowed Shared fields now.
	 * @param array{0: float, 1: float, 2: float, 3: float}|null $bbox South, west, north, east.
	 * @param int                                $limit   Most points.
	 * @return array{total: int, rows: StoredSubmission[]}
	 */
	public function points( int $formId, Allowlist $allowed, ?array $bbox, int $limit ): array;
}
