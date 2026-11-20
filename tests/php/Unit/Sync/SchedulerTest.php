<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Sync;

use Brain\Monkey\Functions;
use Mockery;
use Qonnect\Kobo\Sync\Scheduler;
use Qonnect\Kobo\Tests\Unit\TestCase;

final class SchedulerTest extends TestCase {

	public function test_labels_are_not_translated_before_the_theme_is_set_up(): void {
		Functions\when( 'did_action' )->justReturn( 0 );
		Functions\when( 'doing_action' )->justReturn( false );
		Functions\expect( '__' )->never();

		$schedules = ( new Scheduler() )->registerSchedules( [] );

		self::assertIsArray( $schedules );
		self::assertSame( 'Every 15 minutes (Qonnect)', $schedules['qonnect_15min']['display'] );
	}

	public function test_labels_are_translated_once_the_theme_is_set_up(): void {
		Functions\when( 'did_action' )->alias( static fn( string $hook ): int => 'after_setup_theme' === $hook ? 1 : 0 );
		Functions\when( 'doing_action' )->justReturn( false );
		Functions\when( '__' )->alias( static fn( string $text ): string => 'T: ' . $text );

		$schedules = ( new Scheduler() )->registerSchedules( [] );

		self::assertIsArray( $schedules );
		self::assertSame( 'T: Every 6 hours (Qonnect)', $schedules['qonnect_6h']['display'] );
	}

	public function test_fr30_adds_intervals_between_15_minutes_and_6_hours(): void {
		$schedules = ( new Scheduler() )->registerSchedules(
			[
				'hourly' => [
					'interval' => 3600,
					'display'  => 'Hourly',
				],
			]
		);

		self::assertIsArray( $schedules );
		self::assertSame( 900, $schedules['qonnect_15min']['interval'] );
		self::assertSame( 1800, $schedules['qonnect_30min']['interval'] );
		self::assertSame( 21600, $schedules['qonnect_6h']['interval'] );
		self::assertArrayHasKey( 'hourly', $schedules );
	}

	public function test_register_schedules_passes_through_non_arrays(): void {
		self::assertNull( ( new Scheduler() )->registerSchedules( null ) );
	}

	public function test_schedules_watchdog_once(): void {
		Functions\expect( 'wp_next_scheduled' )->twice()->with( Scheduler::WATCHDOG_HOOK )->andReturn( false, 1234 );
		Functions\expect( 'wp_schedule_event' )->once()->with( Mockery::type( 'int' ), 'hourly', Scheduler::WATCHDOG_HOOK );

		$scheduler = new Scheduler();
		$scheduler->scheduleWatchdog();
		$scheduler->scheduleWatchdog();
	}

	public function test_clear_all_unschedules_every_hook(): void {
		Functions\expect( 'wp_unschedule_hook' )->once()->with( Scheduler::SYNC_HOOK );
		Functions\expect( 'wp_unschedule_hook' )->once()->with( Scheduler::WATCHDOG_HOOK );

		( new Scheduler() )->clearAll();
	}
}
