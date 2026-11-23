<?php
/**
 * Runs a connection's sync: its due forms, a fair share of the budget each.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Sync;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Connections\ConnectionRepository;
use Qonnect\Kobo\Forms\Form;
use Qonnect\Kobo\Forms\FormNotSaved;
use Qonnect\Kobo\Forms\FormRepository;
use Qonnect\Kobo\Support\Clock;
use Qonnect\Kobo\Support\Logger;

/**
 * One scheduled run of one connection (FR-30, FR-35, FR-36,
 * FR-37):
 *
 * - nothing runs when the connection is gone or needs_reauth (until the
 *   token is re-entered);
 * - its due forms are those not stopped by FR-36 whose next_sync_at has
 *   passed (their own interval after a success, a backoff after a failure);
 * - the connection's request budget is shared fairly: each due form gets an
 *   equal share; what a form leaves unused goes, in further rounds, to the
 *   forms that still have records to read, so one busy form cannot starve
 *   the others;
 * - each form runs under its own lock (expires after LOCK_TTL if the run
 *   dies): the incremental pull, then with budget left the 24-hour re-fetch,
 *   then, when due, the sweep (deletions and edits);
 * - a rejected token or a rate limit ends the connection's run: the other
 *   forms would hit the same wall.
 *
 * A failure increments the form's consecutive failures and sets a backoff
 * (Kobo's Retry-After when longer); the stored last error is the typed
 * reason, HTTP status and time, never a response body or an answer. A rate
 * limit only backs off: it does not count towards FR-36's stop.
 * manual() ("Sync now", FR-34) runs one form now with the whole budget,
 * ignoring the stop and the backoff, and ends them when it succeeds.
 */
final class SyncRunner {

	public const SYNCED             = 'synced';
	public const FAILED             = 'failed';
	public const SKIP_NO_FORM       = 'skipped_no_form';
	public const SKIP_NO_CONNECTION = 'skipped_no_connection';
	public const SKIP_NEEDS_REAUTH  = 'skipped_needs_reauth';
	public const SKIP_STOPPED       = 'skipped_stopped';
	public const SKIP_BACKOFF       = 'skipped_backoff';
	public const SKIP_LOCKED        = 'skipped_locked';
	public const SKIP_NOT_DUE       = 'skipped_not_due';

	/** Seconds after which a run's lock expires on its own. */
	public const LOCK_TTL = 900;

	/** FR-36: consecutive failures that stop scheduled runs. */
	public const MAX_FAILURES = 3;

	/** Backoff after the first failure, multiplied by 4 per further failure. */
	public const BACKOFF_BASE = 300;

	/** Longest backoff. */
	public const BACKOFF_MAX = 21600;

	/**
	 * Form storage.
	 *
	 * @var FormRepository
	 */
	private FormRepository $forms;

	/**
	 * Connection storage.
	 *
	 * @var ConnectionRepository
	 */
	private ConnectionRepository $connections;

	/**
	 * Sync state storage.
	 *
	 * @var SyncStateRepository
	 */
	private SyncStateRepository $states;

	/**
	 * Puller.
	 *
	 * @var Puller
	 */
	private Puller $puller;

	/**
	 * Sweep (deletions and edits).
	 *
	 * @var Reconciler
	 */
	private Reconciler $reconciler;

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
	 * Builds each run's request budget.
	 *
	 * @var callable(): RequestBudget
	 */
	private $budgets;

	/**
	 * Constructor.
	 *
	 * @param FormRepository                   $forms       Form storage.
	 * @param ConnectionRepository             $connections Connection storage.
	 * @param SyncStateRepository              $states      Sync state storage.
	 * @param Puller                           $puller      Puller.
	 * @param Reconciler                       $reconciler  Sweep.
	 * @param Clock                            $clock       Clock.
	 * @param Logger                           $log         Log.
	 * @param (callable(): RequestBudget)|null $budgets     Budget per connection run (default: the site setting).
	 */
	public function __construct( FormRepository $forms, ConnectionRepository $connections, SyncStateRepository $states, Puller $puller, Reconciler $reconciler, Clock $clock, Logger $log, ?callable $budgets = null ) {
		$this->forms       = $forms;
		$this->connections = $connections;
		$this->states      = $states;
		$this->puller      = $puller;
		$this->reconciler  = $reconciler;
		$this->clock       = $clock;
		$this->log         = $log;
		$this->budgets     = $budgets ?? [ RequestBudget::class, 'fromSettings' ];
	}

	/**
	 * Cron entry (Scheduler::SYNC_HOOK): runs the connection's due forms.
	 *
	 * @param int|string $connectionId Connection id from the event args.
	 * @return array<int, string> Outcome by form id (empty when nothing ran).
	 */
	public function scheduled( $connectionId ): array {
		$connection = $this->connections->find( (int) $connectionId );
		if ( null === $connection || $connection->needsReauth() ) {
			return [];
		}
		$now      = $this->clock->now();
		$outcomes = [];
		$pending  = [];
		foreach ( $this->forms->forConnection( (int) $connectionId ) as $form ) {
			$state = $this->states->state( $form->id() );
			if ( null !== $state && SyncState::STATUS_ERROR === $state->status() ) {
				$outcomes[ $form->id() ] = self::SKIP_STOPPED;
			} elseif ( null !== $state && null !== $state->nextSyncAt() && $state->nextSyncAt() > $now ) {
				$outcomes[ $form->id() ] = null !== $state->lastError() ? self::SKIP_BACKOFF : self::SKIP_NOT_DUE;
			} else {
				$pending[] = $form;
			}
		}

		$left = ( $this->budgets )()->left();
		while ( [] !== $pending && $left > 0 ) {
			$share   = max( 1, intdiv( $left, count( $pending ) ) );
			$more    = [];
			$usedNow = 0;
			foreach ( $pending as $form ) {
				if ( $left <= 0 ) {
					break;
				}
				$budget   = new RequestBudget( min( $share, $left ) );
				$given    = $budget->left();
				$run      = $this->runForm( $form );
				$used     = $run( $budget );
				$spent    = $given - $budget->left();
				$left    -= $spent;
				$usedNow += $spent;

				$outcomes[ $form->id() ] = $used['outcome'];
				if ( self::FAILED === $used['outcome'] && in_array( $used['reason'], [ SyncFailed::REASON_AUTH, SyncFailed::REASON_TOKEN_UNREADABLE, SyncFailed::REASON_RATE_LIMITED ], true ) ) {
					// The other forms would hit the same wall.
					return $outcomes;
				}
				if ( self::SYNCED === $used['outcome'] && ! $used['complete'] ) {
					$more[] = $form;
				}
			}
			if ( 0 === $usedNow ) {
				break;
			}
			$pending = $more;
		}
		return $outcomes;
	}

	/**
	 * "Sync now" (FR-34) for one form: the whole budget, ignoring the FR-36
	 * stop and the backoff, and ending them when it succeeds. The lock and
	 * needs_reauth still apply.
	 *
	 * @param int $formId Form id.
	 * @return string One of the outcome constants.
	 */
	public function manual( int $formId ): string {
		$form = $this->forms->find( $formId );
		if ( null === $form ) {
			return self::SKIP_NO_FORM;
		}
		$connection = $this->connections->find( $form->connectionId() );
		if ( null === $connection ) {
			return self::SKIP_NO_CONNECTION;
		}
		if ( $connection->needsReauth() ) {
			return self::SKIP_NEEDS_REAUTH;
		}
		return $this->runForm( $form )( ( $this->budgets )() )['outcome'];
	}

	/**
	 * Records a failure for a form (also used by the watchdog for a run that
	 * died holding its lock).
	 *
	 * @param Form       $form    Form.
	 * @param SyncFailed $failure Failure.
	 */
	public function recordFailure( Form $form, SyncFailed $failure ): void {
		$now         = $this->clock->now();
		$state       = $this->states->state( $form->id() );
		$previous    = null === $state ? 0 : $state->failureCount();
		$rateLimited = SyncFailed::REASON_RATE_LIMITED === $failure->reason();
		$failures    = $rateLimited ? $previous : $previous + 1;
		$stopped     = ! $rateLimited && $failures >= self::MAX_FAILURES;
		$wait        = max( self::backoff( max( 1, $failures ) ), (int) $failure->retryAfter() );
		try {
			$this->states->recordFailure(
				$form->id(),
				$failures,
				$failure->reason(),
				$failure->httpStatus(),
				$failure->retryAfter(),
				$now,
				$stopped ? null : $now + $wait,
				$stopped ? SyncState::STATUS_ERROR : SyncState::STATUS_IDLE
			);
		} catch ( FormNotSaved $e ) {
			$this->log->log( 'error', 'sync', sprintf( 'Form %d: the failure could not be recorded.', $form->id() ), $form->id() );
		}
		if ( $stopped && ( null === $state || SyncState::STATUS_ERROR !== $state->status() ) ) {
			$this->log->log( 'error', 'sync', sprintf( 'Form %d: sync stopped after %d failures in a row (%s). Run it by hand to resume.', $form->id(), $failures, $failure->reason() ), $form->id() );
			do_action( 'qonnect_sync_failed', $form, $failure );
		}
	}

	/**
	 * Seconds to wait after the given number of consecutive failures.
	 *
	 * @param int $failures Consecutive failures (1 or more).
	 */
	public static function backoff( int $failures ): int {
		return (int) min( self::BACKOFF_MAX, self::BACKOFF_BASE * ( 4 ** max( 0, $failures - 1 ) ) );
	}

	/**
	 * A run of one form with a given budget, under the form's lock.
	 *
	 * @param Form $form Form.
	 * @return callable(RequestBudget): array{outcome: string, complete: bool, reason: string|null}
	 */
	private function runForm( Form $form ): callable {
		return function ( RequestBudget $budget ) use ( $form ): array {
			$now   = $this->clock->now();
			$token = bin2hex( random_bytes( 16 ) );
			if ( ! $this->states->acquireLock( $form->id(), $token, $now, self::LOCK_TTL ) ) {
				return [
					'outcome'  => self::SKIP_LOCKED,
					'complete' => true,
					'reason'   => null,
				];
			}
			try {
				return $this->work( $form, $budget );
			} finally {
				$this->states->releaseLock( $form->id(), $token );
			}
		};
	}

	/**
	 * The pull, re-fetch and sweep, with failure bookkeeping.
	 *
	 * @param Form          $form   Form.
	 * @param RequestBudget $budget This form's share.
	 * @return array{outcome: string, complete: bool, reason: string|null}
	 */
	private function work( Form $form, RequestBudget $budget ): array {
		$state = $this->states->state( $form->id() );
		try {
			$result = $this->puller->run( $form, $budget );
			if ( $result->complete && $budget->left() > 0 ) {
				$this->puller->refetchRecent( $form, $budget, $this->clock->now() - Puller::RECENT_WINDOW );
			}
			if ( $result->complete && $budget->left() > 0 && $this->reconciler->isDue( $state ) ) {
				$this->reconciler->run( $form, $budget );
			}
			// Done for this interval, or due again at once to continue.
			$this->states->recordSuccess( $form->id(), $result->complete ? $this->clock->now() + Scheduler::intervalFor( $form ) : $this->clock->now() );
			return [
				'outcome'  => self::SYNCED,
				'complete' => $result->complete,
				'reason'   => null,
			];
		} catch ( SyncFailed $e ) {
			$this->recordFailure( $form, $e );
			return [
				'outcome'  => self::FAILED,
				'complete' => true,
				'reason'   => $e->reason(),
			];
		} catch ( FormNotSaved $e ) {
			$failure = new SyncFailed( esc_html( SyncFailed::REASON_STORAGE ), esc_html( 'The sync state could not be saved.' ), new PullResult(), null, null, $e );
		} catch ( \Throwable $e ) {
			// A bug must not stop other cron events; the class name is enough
			// to investigate, and never carries an answer.
			$this->log->log( 'error', 'sync', sprintf( 'Form %d: unexpected %s during sync.', $form->id(), get_class( $e ) ), $form->id() );
			$failure = new SyncFailed( esc_html( SyncFailed::REASON_INTERNAL ), esc_html( 'Unexpected error during sync.' ), new PullResult() );
		}
		$this->recordFailure( $form, $failure );
		return [
			'outcome'  => self::FAILED,
			'complete' => true,
			'reason'   => $failure->reason(),
		];
	}
}
