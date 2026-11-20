<?php
/**
 * Pulls a form's submissions from Kobo.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Sync;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Connections\Connection;
use Qonnect\Kobo\Forms\FieldPolicies;
use Qonnect\Kobo\Forms\Form;
use Qonnect\Kobo\Forms\FormNotSaved;
use Qonnect\Kobo\Kobo\Client;
use Qonnect\Kobo\Kobo\Exceptions\KoboException;
use Qonnect\Kobo\Privacy\Allowlist;
use Qonnect\Kobo\Store\SubmissionNotSaved;
use Qonnect\Kobo\Support\Logger;

/**
 * Pulls for one form (FR-30, FR-31, FR-37):
 *
 * run() is the incremental pull:
 * 1. Apply the current allowlist to stored rows (purge, or restart the
 *    cursor to backfill newly shared fields).
 * 2. Query `{"_submission_time": {"$gte": cursor}}` sorted ascending.
 *    `_submission_time` has whole seconds only, so `$gte` re-reads the
 *    cursor's second and the upsert drops what is already stored: records
 *    that share a second across a page or run boundary are never skipped
 *    (NFR-05).
 * 3. Page with `start` + `limit=500` while Kobo reports a next page and the
 *    request budget lasts; the next run continues from the cursor. Kobo's
 *    `next` link decides completeness, not a short page, because Kobo may
 *    cap `limit` without saying so (its maximum could not be measured).
 *
 * refetchRecent() reads the last 24 hours again the same way, to pick up
 * edits and validation changes, which the cursor does not see.
 *
 * Each page is one Upserter batch (one transaction) that moves the cursor,
 * so a failure keeps every batch stored before it. Failures are thrown as
 * SyncFailed; a rejected token marks the connection needs_reauth. The saved
 * server URL is checked again before any request (SEC-13). Logs carry
 * counts and reasons, never answers or tokens.
 */
final class Puller {

	public const PAGE_SIZE      = 500;
	public const DEFAULT_BUDGET = RequestBudget::DEFAULT;
	public const RECENT_WINDOW  = 86400;

	/** Kobo ids per `$in` request when re-reading edited submissions. */
	public const IDS_PER_REQUEST = 100;

	/**
	 * Sync state storage.
	 *
	 * @var SyncStateRepository
	 */
	private SyncStateRepository $states;

	/**
	 * Field sharing rules.
	 *
	 * @var FieldPolicies
	 */
	private FieldPolicies $policies;

	/**
	 * Client access.
	 *
	 * @var FormClient
	 */
	private FormClient $kobo;

	/**
	 * Writer.
	 *
	 * @var Upserter
	 */
	private Upserter $upserter;

	/**
	 * Log.
	 *
	 * @var Logger
	 */
	private Logger $log;

	/**
	 * Records per Kobo page.
	 *
	 * @var int
	 */
	private int $pageSize;

	/**
	 * Constructor.
	 *
	 * @param SyncStateRepository $states   Sync state storage.
	 * @param FieldPolicies       $policies Field sharing rules.
	 * @param FormClient          $kobo     Client access.
	 * @param Upserter            $upserter Writer.
	 * @param Logger              $log      Log.
	 * @param int                 $pageSize Records per Kobo page (PAGE_SIZE; smaller in tests).
	 */
	public function __construct( SyncStateRepository $states, FieldPolicies $policies, FormClient $kobo, Upserter $upserter, Logger $log, int $pageSize = self::PAGE_SIZE ) {
		$this->states   = $states;
		$this->policies = $policies;
		$this->kobo     = $kobo;
		$this->upserter = $upserter;
		$this->log      = $log;
		$this->pageSize = max( 1, $pageSize );
	}

	/**
	 * Incremental pull of a form.
	 *
	 * @param Form              $form   Registered form.
	 * @param int|RequestBudget $budget Requests this run may make (shared when a RequestBudget).
	 * @throws SyncFailed When the run stops early; batches stored before it stay stored.
	 */
	public function run( Form $form, $budget = self::DEFAULT_BUDGET ): PullResult {
		$budget = $budget instanceof RequestBudget ? $budget : new RequestBudget( (int) $budget );
		$result = new PullResult();
		try {
			[ $connection, $client ] = $this->kobo->open( $form, $result );
			$allowed                 = Allowlist::fromEffective( $form, $this->policies->effective( $form ) );
			try {
				$result->purged = $this->upserter->applyAllowlist( $form, $allowed )['purged'];
				$state          = $this->states->state( $form->id() );
			} catch ( SubmissionNotSaved | FormNotSaved $e ) {
				throw self::storage( $result, $e );
			}
			$cursor = null === $state ? null : $state->cursor();
			$this->pull( $form, $allowed, $connection, $client, null === $cursor ? [] : [ '_submission_time' => [ '$gte' => $cursor ] ], $budget, $result );
			if ( $result->complete ) {
				$this->states->markSynced( $form->id(), gmdate( 'Y-m-d H:i:s' ) );
			}
			$after          = $this->states->state( $form->id() );
			$result->cursor = null === $after ? $result->cursor : $after->cursor();
		} catch ( FormNotSaved $e ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- rethrows a typed SyncFailed for the sync runner, never output.
			throw $this->failed( $form, self::storage( $result, $e ) );
		} catch ( SyncFailed $e ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- rethrows a typed SyncFailed for the sync runner, never output.
			throw $this->failed( $form, $e );
		}
		$this->log->log( 'info', 'sync', sprintf( 'Form %d synced: %s.', $form->id(), $result->summary() ), $form->id() );
		return $result;
	}

	/**
	 * Reads every record submitted since $since again (edits, validation
	 * changes) and updates the stored rows that changed.
	 *
	 * @param Form          $form   Registered form.
	 * @param RequestBudget $budget Requests left in this run.
	 * @param int           $since  Unix time; records with a newer _submission_time are read.
	 * @throws SyncFailed When the re-fetch stops early.
	 */
	public function refetchRecent( Form $form, RequestBudget $budget, int $since ): PullResult {
		$result = new PullResult();
		try {
			[ $connection, $client ] = $this->kobo->open( $form, $result );
			$allowed                 = Allowlist::fromEffective( $form, $this->policies->effective( $form ) );
			$this->pull( $form, $allowed, $connection, $client, [ '_submission_time' => [ '$gte' => gmdate( 'Y-m-d\TH:i:s', $since ) ] ], $budget, $result );
		} catch ( SyncFailed $e ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- rethrows a typed SyncFailed for the sync runner, never output.
			throw $this->failed( $form, $e );
		}
		$this->log->log( 'info', 'sync', sprintf( 'Form %d recent window re-read: %s.', $form->id(), $result->summary() ), $form->id() );
		return $result;
	}

	/**
	 * Reads these submissions again by Kobo `_id` (the sweep found them
	 * edited: their `_uuid` changed) and updates their rows.
	 *
	 * @param Form          $form    Registered form.
	 * @param RequestBudget $budget  Requests left in this run.
	 * @param int[]         $koboIds Kobo _id values.
	 * @return int Records read; less than asked when the budget ran out.
	 * @throws SyncFailed When a request fails.
	 */
	public function refetchByIds( Form $form, RequestBudget $budget, array $koboIds ): int {
		$result = new PullResult();
		try {
			[ $connection, $client ] = $this->kobo->open( $form, $result );
			$allowed                 = Allowlist::fromEffective( $form, $this->policies->effective( $form ) );
			foreach ( array_chunk( array_values( array_unique( array_map( 'intval', $koboIds ) ) ), self::IDS_PER_REQUEST ) as $chunk ) {
				$this->pull( $form, $allowed, $connection, $client, [ '_id' => [ '$in' => $chunk ] ], $budget, $result );
				if ( ! $result->complete ) {
					break;
				}
			}
		} catch ( SyncFailed $e ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- rethrows a typed SyncFailed for the sync runner, never output.
			throw $this->failed( $form, $e );
		}
		return $result->fetched;
	}

	/**
	 * Pages through a query and stores each page.
	 *
	 * @param Form                 $form       Form.
	 * @param Allowlist            $allowed    Shared fields now.
	 * @param Connection           $connection Connection.
	 * @param Client               $client     Client.
	 * @param array<string, mixed> $query      Kobo query.
	 * @param RequestBudget        $budget     Requests left.
	 * @param PullResult           $result     Counts, updated in place.
	 * @throws SyncFailed On a Kobo or storage failure.
	 */
	private function pull( Form $form, Allowlist $allowed, Connection $connection, Client $client, array $query, RequestBudget $budget, PullResult $result ): void {
		$start = 0;
		while ( $budget->take() ) {
			try {
				$page = $client->getData( $form->assetUid(), $query, $start, $this->pageSize, $allowed->requestFields(), [ '_submission_time' => 1 ] );
			} catch ( KoboException $e ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- rethrows a typed SyncFailed for the sync runner, never output.
				throw $this->kobo->failure( $e, $connection, $result );
			}
			++$result->pages;
			$records          = $page->results();
			$result->fetched += count( $records );

			if ( [] !== $records ) {
				try {
					$batch = $this->upserter->upsert( $form, $allowed, $records, gmdate( 'Y-m-d H:i:s' ) );
				} catch ( KoboException $e ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- rethrows a typed SyncFailed for the sync runner, never output.
					throw SyncFailed::fromKobo( $e, $result );
				} catch ( SubmissionNotSaved | FormNotSaved $e ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- rethrows a typed SyncFailed for the sync runner, never output.
					throw self::storage( $result, $e );
				}
				$result->add( $batch );
				$result->cursor = $batch['cursor'] ?? $result->cursor;
			}

			if ( [] === $records || ! $page->hasNext() ) {
				$result->complete = true;
				return;
			}
			$start += count( $records );
		}
	}

	/**
	 * Logs a failure (reason and counts only) and returns it to throw.
	 *
	 * @param Form       $form    Form.
	 * @param SyncFailed $failure Failure.
	 */
	private function failed( Form $form, SyncFailed $failure ): SyncFailed {
		$this->log->log(
			'warning',
			'sync',
			sprintf( 'Form %d sync stopped (%s): %s After %s.', $form->id(), $failure->reason(), $failure->getMessage(), $failure->partial()->summary() ),
			$form->id()
		);
		return $failure;
	}

	/**
	 * A storage failure.
	 *
	 * @param PullResult $result Progress.
	 * @param \Throwable $e      Cause.
	 */
	private static function storage( PullResult $result, \Throwable $e ): SyncFailed {
		return new SyncFailed( SyncFailed::REASON_STORAGE, 'Synced submissions could not be saved.', $result, null, null, $e );
	}
}
