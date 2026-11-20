<?php
/**
 * Daily sweep of Kobo's submission ids: deletions and edits.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Sync;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Forms\Form;
use Qonnect\Kobo\Forms\FormNotSaved;
use Qonnect\Kobo\Kobo\Exceptions\KoboException;
use Qonnect\Kobo\Store\SubmissionNotSaved;
use Qonnect\Kobo\Store\SubmissionRepository;
use Qonnect\Kobo\Support\CacheVersion;
use Qonnect\Kobo\Support\Clock;
use Qonnect\Kobo\Support\Logger;

/**
 * Lists the `_id` and `_uuid` of every submission in Kobo, oldest id first,
 * and compares each page with the stored rows in the same id range:
 *
 * - FR-35, deletions: a stored submission whose id is in the page's range
 *   but not in the page was deleted in Kobo and is removed here;
 * - edits: an edit in Kobo keeps `_id` and `_submission_time` but changes
 *   `_uuid`, so the 24-hour window misses an edit of an older
 *   submission; a stored row whose `_uuid` differs from Kobo's is read
 *   again by `_id` and updated.
 *
 * The listing pages by key, `{"_id": {"$gt": last}}` sorted by `_id`,
 * so each page is the complete list of Kobo ids
 * in its range `(after, last]` at the time it was read: nothing is deleted
 * from a range no successful page covered. The position is saved after
 * every page, so a sweep larger than one run's budget continues in the
 * next run (sweep_after_id). On the last page, stored ids above it are
 * removed only if they were submitted before the sweep started (a newer
 * one may simply have arrived after the listing was read). A failure
 * stops the sweep where it is; it resumes from there next time.
 *
 * A complete sweep sets reconciled_at; the next is due a day after, so an
 * edit of an older submission shows up within about a day plus the sync
 * interval.
 */
final class Reconciler {

	public const PAGE_SIZE = 1000;
	public const INTERVAL  = 86400;

	/** Seconds before the sweep started that a "newer" stored row must predate to be removed. */
	public const ARRIVAL_MARGIN = 600;

	/**
	 * Client access.
	 *
	 * @var FormClient
	 */
	private FormClient $kobo;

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
	 * Re-reads edited submissions.
	 *
	 * @var Puller
	 */
	private Puller $puller;

	/**
	 * Cache invalidation.
	 *
	 * @var CacheVersion
	 */
	private CacheVersion $cache;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private Clock $clock;

	/**
	 * Log.
	 *
	 * @var Logger
	 */
	private Logger $log;

	/**
	 * Ids per Kobo page.
	 *
	 * @var int
	 */
	private int $pageSize;

	/**
	 * Constructor.
	 *
	 * @param FormClient           $kobo        Client access.
	 * @param SubmissionRepository $submissions Submission storage.
	 * @param SyncStateRepository  $states      Sync state storage.
	 * @param Puller               $puller      Re-reads edited submissions.
	 * @param CacheVersion         $cache       Cache invalidation.
	 * @param Clock                $clock       Clock.
	 * @param Logger               $log         Log.
	 * @param int                  $pageSize    Ids per page (PAGE_SIZE; smaller in tests).
	 */
	public function __construct( FormClient $kobo, SubmissionRepository $submissions, SyncStateRepository $states, Puller $puller, CacheVersion $cache, Clock $clock, Logger $log, int $pageSize = self::PAGE_SIZE ) {
		$this->kobo        = $kobo;
		$this->submissions = $submissions;
		$this->states      = $states;
		$this->puller      = $puller;
		$this->cache       = $cache;
		$this->clock       = $clock;
		$this->log         = $log;
		$this->pageSize    = max( 1, $pageSize );
	}

	/**
	 * Whether the form should sweep now: one is in progress, or none
	 * finished in the last day.
	 *
	 * @param SyncState|null $state Sync state.
	 */
	public function isDue( ?SyncState $state ): bool {
		if ( null !== $state && null !== $state->sweepAfterId() ) {
			return true;
		}
		$last = null === $state ? null : $state->reconciledAt();
		return null === $last || $this->clock->now() - $last >= self::INTERVAL;
	}

	/**
	 * Sweeps as far as the budget allows.
	 *
	 * @param Form          $form   Form.
	 * @param RequestBudget $budget Requests left in this run.
	 * @return array{listed: int, deleted: int, edited: int, refetched: int, complete: bool}
	 * @throws SyncFailed When Kobo or a write fails; ranges finished before it stay done.
	 */
	public function run( Form $form, RequestBudget $budget ): array {
		$result                  = new PullResult();
		[ $connection, $client ] = $this->kobo->open( $form, $result );
		$state                   = $this->states->state( $form->id() );
		$after                   = null === $state ? 0 : (int) $state->sweepAfterId();
		$startedAt               = $this->clock->now();
		$counts                  = [
			'listed'    => 0,
			'deleted'   => 0,
			'edited'    => 0,
			'refetched' => 0,
			'complete'  => false,
		];
		$edited                  = [];
		$final                   = false;

		try {
			while ( $budget->take() ) {
				try {
					$page = $client->getData( $form->assetUid(), [ '_id' => [ '$gt' => $after ] ], 0, $this->pageSize, [ '_id', '_submission_time' ], [ '_id' => 1 ] );
				} catch ( KoboException $e ) {
					throw $this->kobo->failure( $e, $connection, $result );
				}
				$remote = [];
				foreach ( $page->results() as $submission ) {
					$remote[ $submission->id() ] = $submission->uuid();
				}
				if ( [] === $remote ) {
					if ( $page->count() > 0 ) {
						// Kobo counted ids above $after but returned none: not trustworthy.
						break;
					}
					$final = true;
					break;
				}
				$last               = max( array_keys( $remote ) );
				$counts['listed']  += count( $remote );
				$stored             = $this->submissions->identitiesInRange( $form->id(), $after, $last );
				$counts['deleted'] += $this->delete( $form, array_keys( array_diff_key( $stored, $remote ) ) );
				foreach ( array_intersect_key( $stored, $remote ) as $id => $uuid ) {
					if ( $uuid !== $remote[ $id ] ) {
						$edited[] = (int) $id;
					}
				}
				$after = $last;
				$this->states->saveSweepPosition( $form->id(), $after );
				if ( ! $page->hasNext() ) {
					$final = true;
					break;
				}
			}

			if ( $final ) {
				$beyond             = $this->submissions->idsAbove( $form->id(), $after, SyncState::datetime( $startedAt - self::ARRIVAL_MARGIN ) );
				$counts['deleted'] += $this->delete( $form, $beyond );
				$this->states->saveSweepPosition( $form->id(), null );
				$this->states->markReconciled( $form->id(), $this->clock->now() );
				$counts['complete'] = true;
			}
		} catch ( SubmissionNotSaved | FormNotSaved $e ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a reason code and the run result for the sync runner, never output.
			throw new SyncFailed( SyncFailed::REASON_STORAGE, 'Submissions deleted in Kobo could not be removed.', $result, null, null, $e );
		} catch ( SyncFailed $e ) {
			$this->log->log( 'warning', 'sync', sprintf( 'Form %d sweep stopped (%s) after id %d; it resumes there.', $form->id(), $e->reason(), $after ), $form->id() );
			throw $e;
		}

		$counts['edited'] = count( $edited );
		if ( [] !== $edited && $budget->left() > 0 ) {
			$counts['refetched'] = $this->puller->refetchByIds( $form, $budget, $edited );
		}
		if ( $counts['deleted'] > 0 ) {
			$this->cache->bump( $form->id() );
		}
		$this->log->log(
			'info',
			'sync',
			sprintf( 'Form %d sweep: %d ids listed, %d removed, %d edited (%d re-read)%s.', $form->id(), $counts['listed'], $counts['deleted'], $counts['edited'], $counts['refetched'], $counts['complete'] ? '' : '; continues next run' ),
			$form->id()
		);
		return $counts;
	}

	/**
	 * Deletes stored submissions by Kobo id.
	 *
	 * @param Form  $form    Form.
	 * @param int[] $koboIds Kobo ids.
	 * @return int Rows deleted.
	 * @throws SubmissionNotSaved When a delete fails.
	 */
	private function delete( Form $form, array $koboIds ): int {
		return [] === $koboIds ? 0 : $this->submissions->deleteByKoboIds( $form->id(), $koboIds );
	}
}
