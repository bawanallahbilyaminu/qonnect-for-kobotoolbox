<?php
/**
 * What one sync run did.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Counts of one Puller run (no answers, so it is safe to log).
 */
final class PullResult {

	/**
	 * Kobo pages fetched.
	 *
	 * @var int
	 */
	public int $pages = 0;

	/**
	 * Records received.
	 *
	 * @var int
	 */
	public int $fetched = 0;

	/**
	 * New submissions stored.
	 *
	 * @var int
	 */
	public int $inserted = 0;

	/**
	 * Stored submissions that changed.
	 *
	 * @var int
	 */
	public int $updated = 0;

	/**
	 * Records already stored as they are (including the same-second overlap).
	 *
	 * @var int
	 */
	public int $unchanged = 0;

	/**
	 * Stored rows rewritten because fields stopped being shared.
	 *
	 * @var int
	 */
	public int $purged = 0;

	/**
	 * Whether every record up to now was read (false when the budget ran out).
	 *
	 * @var bool
	 */
	public bool $complete = false;

	/**
	 * High-water mark after the run, Kobo format.
	 *
	 * @var string|null
	 */
	public ?string $cursor = null;

	/**
	 * Adds a batch's counts.
	 *
	 * @param array{inserted: int, updated: int, unchanged: int} $batch Batch counts.
	 */
	public function add( array $batch ): void {
		$this->inserted  += $batch['inserted'];
		$this->updated   += $batch['updated'];
		$this->unchanged += $batch['unchanged'];
	}

	/**
	 * Counts as text for the log.
	 */
	public function summary(): string {
		return sprintf(
			'%d pages, %d records: %d new, %d updated, %d unchanged, %d purged%s',
			$this->pages,
			$this->fetched,
			$this->inserted,
			$this->updated,
			$this->unchanged,
			$this->purged,
			$this->complete ? '' : ' (budget reached; continues next run)'
		);
	}
}
