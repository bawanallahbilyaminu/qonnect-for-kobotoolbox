<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Sync;

use Qonnect\Kobo\Sync\CronHealth;
use Qonnect\Kobo\Sync\Scheduler;
use Qonnect\Kobo\Sync\SyncFailed;
use Qonnect\Kobo\Sync\SyncRunner;
use Qonnect\Kobo\Sync\Watchdog;
use Qonnect\Kobo\Tests\Support\FixtureForms as F;
use Qonnect\Kobo\Tests\Support\InMemoryCron;

/**
 * Scheduling per connection (FR-30, FR-37) and the hourly watchdog
 * missing, changed, overdue and orphaned events, runs that died
 * holding their lock, and the cron health record for the Status page.
 */
final class WatchdogTest extends SyncTestCase {

	use InMemoryCron;

	protected function setUp(): void {
		parent::setUp();
		$this->stubCron();
		\Brain\Monkey\Functions\when( 'wp_unschedule_hook' )->alias(
			function ( string $hook ): int {
				$removed = 0;
				foreach ( $this->cron as $timestamp => $hooks ) {
					if ( isset( $hooks[ $hook ] ) ) {
						$removed += count( $hooks[ $hook ] );
						unset( $this->cron[ $timestamp ][ $hook ] );
					}
				}
				return $removed;
			}
		);
	}

	private function watchdog(): Watchdog {
		return new Watchdog( $this->forms, $this->states, new Scheduler(), $this->runner(), new CronHealth(), $this->clock, $this->log );
	}

	/**
	 * Connection events as connection id => [timestamp, recurrence].
	 *
	 * @return array<int, array{0: int, 1: string|false}>
	 */
	private function connectionEvents(): array {
		$out = [];
		foreach ( $this->cron as $timestamp => $hooks ) {
			foreach ( $hooks[ Scheduler::SYNC_HOOK ] ?? [] as $event ) {
				$out[ (int) $event['args'][0] ] = [ $timestamp, $event['schedule'] ];
			}
		}
		ksort( $out );
		return $out;
	}

	public function test_fr30_recurrence_comes_from_the_form_setting_with_hourly_by_default(): void {
		$form = $this->register( F::GROUPED, [] );
		self::assertSame( 'hourly', Scheduler::recurrenceFor( $form ) );

		foreach ( [ 'qonnect_15min', 'qonnect_30min', 'hourly', 'qonnect_6h', 'twicedaily', 'daily' ] as $recurrence ) {
			$this->forms->saveSettings( $form->id(), [ Scheduler::INTERVAL_SETTING => $recurrence ] );
			self::assertSame( $recurrence, Scheduler::recurrenceFor( $this->forms->find( $form->id() ) ) );
		}
		$this->forms->saveSettings( $form->id(), [ Scheduler::INTERVAL_SETTING => 'every_second' ] );
		self::assertSame( 'hourly', Scheduler::recurrenceFor( $this->forms->find( $form->id() ) ), 'Outside 15 minutes to daily: hourly' );
	}

	public function test_a_connection_runs_at_the_shortest_interval_of_its_forms(): void {
		$daily = $this->register( F::GROUPED, [] );
		$quick = $this->register( F::GEO, [] );
		$this->forms->saveSettings( $daily->id(), [ Scheduler::INTERVAL_SETTING => 'daily' ] );
		$this->forms->saveSettings( $quick->id(), [ Scheduler::INTERVAL_SETTING => 'qonnect_30min' ] );

		self::assertSame( 'qonnect_30min', Scheduler::recurrenceForForms( $this->forms->forConnection( $this->connectionId ) ) );
		self::assertSame( 'hourly', Scheduler::recurrenceForForms( [] ) );
	}

	public function test_ensure_scheduled_adds_once_and_follows_a_changed_interval(): void {
		$scheduler = new Scheduler();

		self::assertTrue( $scheduler->ensureScheduled( 5, 'hourly', $this->clock->now ) );
		self::assertFalse( $scheduler->ensureScheduled( 5, 'hourly', $this->clock->now ), 'Already scheduled' );
		self::assertSame( [ 5 => [ $this->clock->now + 60, 'hourly' ] ], $this->connectionEvents() );

		self::assertTrue( $scheduler->ensureScheduled( 5, 'daily', $this->clock->now ) );
		self::assertSame( [ 5 => [ $this->clock->now + 60, 'daily' ] ], $this->connectionEvents(), 'Replaced, not added' );
	}

	public function test_the_watchdog_gives_each_connection_with_forms_one_event(): void {
		$this->register( F::GROUPED, [] );
		$this->register( F::GEO, [] );

		$counts = $this->watchdog()->run();

		self::assertSame( 1, $counts['scheduled'] );
		self::assertSame( 2, $counts['forms'] );
		self::assertSame( [ $this->connectionId ], array_keys( $this->connectionEvents() ) );
		self::assertSame( 0, $this->watchdog()->run()['scheduled'], 'Nothing to add the second time' );
	}

	public function test_an_overdue_event_is_moved_to_run_soon(): void {
		$this->register( F::GROUPED, [] );
		$this->watchdog()->run();

		$this->clock->advance( 3 * 3600 );
		$counts = $this->watchdog()->run();

		self::assertSame( 1, $counts['overdue'] );
		self::assertSame( $this->clock->now + 60, $this->connectionEvents()[ $this->connectionId ][0] );
		self::assertSame( 0, $this->watchdog()->run()['overdue'] );
	}

	public function test_a_run_that_died_holding_its_lock_is_cleared_and_counted(): void {
		$form = $this->register( F::GROUPED, [] );
		$this->states->acquireLock( $form->id(), 'a-dead-run', $this->clock->now, SyncRunner::LOCK_TTL );

		self::assertSame( 0, $this->watchdog()->run()['interrupted'], 'Still within its time: not stuck yet' );

		$this->clock->advance( SyncRunner::LOCK_TTL + 1 );
		self::assertSame( 1, $this->watchdog()->run()['interrupted'] );

		$state = $this->states->state( $form->id() );
		self::assertNull( $state->lockUntil() );
		self::assertSame( 1, $state->failureCount() );
		self::assertSame( SyncFailed::REASON_INTERRUPTED, $state->lastError()['reason'] );
		self::assertSame( $this->clock->now + 300, $state->nextSyncAt(), 'It backs off like any failure' );
	}

	public function test_events_of_connections_without_forms_are_removed(): void {
		$this->register( F::GROUPED, [] );
		wp_schedule_event( $this->clock->now, 'hourly', Scheduler::SYNC_HOOK, [ 404 ] );

		$counts = $this->watchdog()->run();

		self::assertSame( 1, $counts['removed'] );
		self::assertSame( [ $this->connectionId ], array_keys( $this->connectionEvents() ) );
	}

	public function test_findings_are_recorded_for_the_status_page(): void {
		$this->register( F::GROUPED, [] );

		$this->watchdog()->run();

		$health = $this->options[ CronHealth::OPTION ];
		self::assertSame( $this->clock->now, $health['checked_at'] );
		self::assertFalse( $health['wp_cron_disabled'] );
		self::assertSame( 1, $health['forms'] );
		self::assertSame( 1, $health['connections'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_disable_wp_cron_is_recorded(): void {
		define( 'DISABLE_WP_CRON', true );

		$this->watchdog()->run();

		self::assertTrue( CronHealth::wpCronDisabled() );
		self::assertTrue( $this->options[ CronHealth::OPTION ]['wp_cron_disabled'] );
	}
}
