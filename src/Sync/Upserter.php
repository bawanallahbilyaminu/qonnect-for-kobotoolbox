<?php
/**
 * Writes pulled submissions.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Sync;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Database\Transaction;
use Qonnect\Kobo\Forms\Form;
use Qonnect\Kobo\Forms\FormNotSaved;
use Qonnect\Kobo\Kobo\Dto\Submission;
use Qonnect\Kobo\Kobo\Exceptions\InvalidResponseException;
use Qonnect\Kobo\Privacy\Allowlist;
use Qonnect\Kobo\Privacy\Policy;
use Qonnect\Kobo\Store\SubmissionNotSaved;
use Qonnect\Kobo\Store\SubmissionRecord;
use Qonnect\Kobo\Store\SubmissionRepository;
use Qonnect\Kobo\Support\CacheVersion;

/**
 * Inserts new submissions and updates changed ones, one transaction per
 * batch, and keeps the form's high-water mark (NFR-05).
 *
 * Privacy: each record is filtered by Privacy\Policy before it
 * becomes a SubmissionRecord, so nothing that is not shared reaches a write.
 *
 * Matching is by Kobo `_id`: an edit in Kobo gives the submission a new
 * `_uuid` but keeps its `_id`, so
 * `_id` is the de-duplication key, including for records re-read at the
 * cursor's second, and an edit updates the stored row, uuid included.
 */
final class Upserter {

	/**
	 * Submission storage.
	 *
	 * @var SubmissionRepository
	 */
	private SubmissionRepository $submissions;

	/**
	 * Sync state storage.
	 *
	 * @var SyncStateRepository
	 */
	private SyncStateRepository $states;

	/**
	 * Record filter.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Transaction helper.
	 *
	 * @var Transaction
	 */
	private Transaction $transaction;

	/**
	 * Cache invalidation.
	 *
	 * @var CacheVersion
	 */
	private CacheVersion $cache;

	/**
	 * Constructor.
	 *
	 * @param SubmissionRepository $submissions Submission storage.
	 * @param SyncStateRepository  $states      Sync state storage.
	 * @param Policy               $policy      Record filter.
	 * @param Transaction          $transaction Transaction helper.
	 * @param CacheVersion         $cache       Cache invalidation.
	 */
	public function __construct( SubmissionRepository $submissions, SyncStateRepository $states, Policy $policy, Transaction $transaction, CacheVersion $cache ) {
		$this->submissions = $submissions;
		$this->states      = $states;
		$this->policy      = $policy;
		$this->transaction = $transaction;
		$this->cache       = $cache;
	}

	/**
	 * Brings stored rows in line with the current allowlist before any new
	 * write: removes answers of fields no longer shared and, when
	 * fields became shared, restarts the cursor so the next pulls backfill
	 * them.
	 *
	 * @param Form      $form    Form.
	 * @param Allowlist $allowed Shared fields now.
	 * @return array{purged: int, restarted: bool}
	 * @throws SubmissionNotSaved When a purge write fails.
	 * @throws FormNotSaved       When the sync state cannot be saved.
	 */
	public function applyAllowlist( Form $form, Allowlist $allowed ): array {
		$state    = $this->states->state( $form->id() );
		$previous = null === $state ? null : $state->syncedFields();
		$current  = $allowed->paths();
		if ( null !== $previous && $previous === $current ) {
			return [
				'purged'    => 0,
				'restarted' => false,
			];
		}
		$purged = $this->submissions->purge( $form->id(), $allowed );
		// A field shared now but not when the rows were written has no
		// stored answers yet: read every record again.
		$restart = null !== $previous && [] !== array_diff( $current, $previous );
		$this->states->saveSyncedFields( $form->id(), $current, $restart );
		if ( $purged > 0 ) {
			$this->cache->bump( $form->id() );
		}
		return [
			'purged'    => $purged,
			'restarted' => $restart,
		];
	}

	/**
	 * Stores one page of records in one transaction and moves the form's
	 * high-water mark to the newest `_submission_time` in it.
	 *
	 * Pass $moveCursor false for records that are not a page of the sync's
	 * ordered read: such a record may be newer than records the sync has not
	 * read yet, and the high-water mark only moves forward, so moving it
	 * would make the sync skip them.
	 *
	 * @param Form         $form       Form.
	 * @param Allowlist    $allowed    Shared fields now.
	 * @param Submission[] $batch      Records from Kobo.
	 * @param string       $syncedAt   Time (UTC, Y-m-d H:i:s).
	 * @param bool         $moveCursor Whether to move the high-water mark.
	 * @return array{inserted: int, updated: int, unchanged: int, cursor: string|null}
	 * @throws InvalidResponseException When a record's time cannot be read (nothing of the batch is stored).
	 * @throws SubmissionNotSaved       When a write fails (the batch is rolled back).
	 * @throws FormNotSaved             When the cursor cannot be saved (the batch is rolled back).
	 */
	public function upsert( Form $form, Allowlist $allowed, array $batch, string $syncedAt, bool $moveCursor = true ): array {
		$records = [];
		$cursor  = null;
		foreach ( $batch as $submission ) {
			$records[] = $this->toRecord( $submission, $allowed );
			if ( null === $cursor || strcmp( $submission->submissionTime(), $cursor ) > 0 ) {
				$cursor = $submission->submissionTime();
			}
		}

		$counts = $this->transaction->run(
			function () use ( $form, $records, $cursor, $syncedAt, $moveCursor ): array {
				$counts = [
					'inserted'  => 0,
					'updated'   => 0,
					'unchanged' => 0,
				];
				$byId   = [];
				foreach ( $this->submissions->existing( $form->id(), array_map( static fn( SubmissionRecord $r ): int => $r->koboId(), $records ) ) as $row ) {
					$byId[ $row['kobo_id'] ] = $row;
				}
				foreach ( $records as $record ) {
					$fingerprint = $this->submissions->fingerprint( $record );
					$match       = $byId[ $record->koboId() ] ?? null;
					if ( null === $match ) {
						$id = $this->submissions->insert( $form->id(), $record, $syncedAt );
						++$counts['inserted'];
					} elseif ( $match['fingerprint'] === $fingerprint ) {
						++$counts['unchanged'];
						continue;
					} else {
						$id = $match['id'];
						$this->submissions->update( $id, $form->id(), $record, $syncedAt );
						++$counts['updated'];
					}
					// Duplicates further down the same page match this row.
					$row                       = [
						'id'          => $id,
						'kobo_id'     => $record->koboId(),
						'uuid'        => $record->uuid(),
						'fingerprint' => $fingerprint,
					];
					$byId[ $record->koboId() ] = $row;
				}
				if ( null !== $cursor && $moveCursor ) {
					$this->states->advanceCursor( $form->id(), $cursor );
				}
				return $counts;
			}
		);

		if ( $counts['inserted'] + $counts['updated'] > 0 ) {
			$this->cache->bump( $form->id() );
		}
		return $counts + [ 'cursor' => $cursor ];
	}

	/**
	 * What is stored for one Kobo record: shared answers only (FR-32).
	 *
	 * @param Submission $submission Kobo record.
	 * @param Allowlist  $allowed    Shared fields now.
	 * @throws InvalidResponseException When `_submission_time` is not in Kobo's format.
	 */
	public function toRecord( Submission $submission, Allowlist $allowed ): SubmissionRecord {
		$submittedAt = SyncState::toDatabase( $submission->submissionTime() );
		if ( null === $submittedAt ) {
			throw new InvalidResponseException( esc_html( 'A submission has an unreadable _submission_time.' ) );
		}
		$shared = $this->policy->filterRecord( $submission->record(), $allowed );
		return new SubmissionRecord(
			$submission->id(),
			$submission->uuid(),
			$submittedAt,
			$submission->validationStatus(),
			$this->policy->coordinates( $shared, $allowed ),
			$shared,
			$this->policy->indexedValues( $shared, $allowed )
		);
	}
}
