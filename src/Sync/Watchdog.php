<?php
/**
 * Hourly check of the sync schedule.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Sync;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Forms\Form;
use Qonnect\Kobo\Forms\FormRepository;
use Qonnect\Kobo\Support\Clock;
use Qonnect\Kobo\Support\Logger;

/**
 * Runs on `qonnect_sync_watchdog` (hourly):
 *
 * - every connection with forms gets its sync event, at the shortest
 *   interval among its forms;
 * - an event overdue by more than two intervals (WP-Cron was not
 *   triggered) is moved to run soon;
 * - a form lock that expired without being released (the run died, for
 *   example at the PHP time limit) is cleared and counted as an
 *   `interrupted` failure, so a form that keeps dying backs off and stops
 *   (FR-36);
 * - events of connections that no longer have forms are removed;
 * - the findings and whether DISABLE_WP_CRON is set are recorded for the
 *   Status page (CronHealth).
 */
final class Watchdog {

	/**
	 * Form storage.
	 *
	 * @var FormRepository
	 */
	private FormRepository $forms;

	/**
	 * Sync state storage.
	 *
	 * @var SyncStateRepository
	 */
	private SyncStateRepository $states;

	/**
	 * Scheduler.
	 *
	 * @var Scheduler
	 */
	private Scheduler $scheduler;

	/**
	 * Runner (failure bookkeeping).
	 *
	 * @var SyncRunner
	 */
	private SyncRunner $runner;

	/**
	 * Cron health record.
	 *
	 * @var CronHealth
	 */
	private CronHealth $health;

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
	 * Constructor.
	 *
	 * @param FormRepository      $forms     Form storage.
	 * @param SyncStateRepository $states    Sync state storage.
	 * @param Scheduler           $scheduler Scheduler.
	 * @param SyncRunner          $runner    Runner.
	 * @param CronHealth          $health    Cron health record.
	 * @param Clock               $clock     Clock.
	 * @param Logger              $log       Log.
	 */
	public function __construct( FormRepository $forms, SyncStateRepository $states, Scheduler $scheduler, SyncRunner $runner, CronHealth $health, Clock $clock, Logger $log ) {
		$this->forms     = $forms;
		$this->states    = $states;
		$this->scheduler = $scheduler;
		$this->runner    = $runner;
		$this->health    = $health;
		$this->clock     = $clock;
		$this->log       = $log;
	}

	/**
	 * One check.
	 *
	 * @return array{forms: int, connections: int, scheduled: int, overdue: int, interrupted: int, removed: int}
	 */
	public function run(): array {
		$now    = $this->clock->now();
		$counts = [
			'forms'       => 0,
			'connections' => 0,
			'scheduled'   => 0,
			'overdue'     => 0,
			'interrupted' => 0,
			'removed'     => 0,
		];

		/**
		 * Forms by connection.
		 *
		 * @var array<int, Form[]> $byConnection
		 */
		$byConnection = [];
		foreach ( $this->forms->allIds() as $id ) {
			$form = $this->forms->find( $id );
			if ( null === $form ) {
				continue;
			}
			++$counts['forms'];
			$byConnection[ $form->connectionId() ][] = $form;

			$state = $this->states->state( $id );
			if ( null !== $state && null !== $state->lockUntil() && $state->lockUntil() < $now && $this->states->clearExpiredLock( $id, $now ) ) {
				$this->runner->recordFailure( $form, new SyncFailed( esc_html( SyncFailed::REASON_INTERRUPTED ), esc_html( 'The last sync run stopped before it finished.' ), new PullResult() ) );
				++$counts['interrupted'];
			}
		}

		foreach ( $byConnection as $connectionId => $forms ) {
			++$counts['connections'];
			$recurrence = Scheduler::recurrenceForForms( $forms );
			if ( $this->scheduler->ensureScheduled( $connectionId, $recurrence, $now ) ) {
				++$counts['scheduled'];
				continue;
			}
			$next = $this->scheduler->nextRun( $connectionId );
			if ( null !== $next && $next < $now - 2 * Scheduler::RECURRENCES[ $recurrence ] ) {
				$this->scheduler->reschedule( $connectionId, $recurrence, $now );
				++$counts['overdue'];
			}
		}

		foreach ( array_diff( $this->scheduler->scheduledConnectionIds(), array_keys( $byConnection ) ) as $orphan ) {
			$this->scheduler->unschedule( (int) $orphan );
			++$counts['removed'];
		}

		$this->health->record( $now, $counts );
		if ( $counts['overdue'] + $counts['interrupted'] + $counts['removed'] > 0 ) {
			$this->log->log( 'warning', 'sync', sprintf( 'Watchdog: %d overdue, %d interrupted, %d removed (%d forms, %d connections).', $counts['overdue'], $counts['interrupted'], $counts['removed'], $counts['forms'], $counts['connections'] ) );
		}
		return $counts;
	}
}
