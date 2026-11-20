<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Support;

use Brain\Monkey\Functions;

/**
 * WP-Cron for unit tests: the scheduling functions the Scheduler uses,
 * backed by an array shaped like _get_cron_array().
 */
trait InMemoryCron {

	/**
	 * timestamp => hook => key => {schedule, args, interval}.
	 *
	 * @var array<int, array<string, array<string, array{schedule: string|false, args: array<int, mixed>, interval?: int}>>>
	 */
	protected array $cron = [];

	protected function stubCron(): void {
		Functions\when( '_get_cron_array' )->alias( fn() => $this->cron );
		Functions\when( 'wp_schedule_event' )->alias(
			function ( int $timestamp, string $recurrence, string $hook, array $args = [] ): bool {
				$this->cron[ $timestamp ][ $hook ][ md5( serialize( $args ) ) ] = [
					'schedule' => $recurrence,
					'args'     => $args,
				];
				ksort( $this->cron );
				return true;
			}
		);
		Functions\when( 'wp_next_scheduled' )->alias(
			function ( string $hook, array $args = [] ) {
				$key = md5( serialize( $args ) );
				foreach ( $this->cron as $timestamp => $hooks ) {
					if ( isset( $hooks[ $hook ][ $key ] ) ) {
						return $timestamp;
					}
				}
				return false;
			}
		);
		Functions\when( 'wp_get_scheduled_event' )->alias(
			function ( string $hook, array $args = [] ) {
				$key = md5( serialize( $args ) );
				foreach ( $this->cron as $timestamp => $hooks ) {
					if ( isset( $hooks[ $hook ][ $key ] ) ) {
						return (object) [
							'hook'      => $hook,
							'timestamp' => $timestamp,
							'schedule'  => $hooks[ $hook ][ $key ]['schedule'],
							'args'      => $args,
						];
					}
				}
				return false;
			}
		);
		Functions\when( 'wp_clear_scheduled_hook' )->alias(
			function ( string $hook, array $args = [] ): int {
				$key     = md5( serialize( $args ) );
				$cleared = 0;
				foreach ( $this->cron as $timestamp => $hooks ) {
					if ( isset( $hooks[ $hook ][ $key ] ) ) {
						unset( $this->cron[ $timestamp ][ $hook ][ $key ] );
						++$cleared;
						if ( [] === $this->cron[ $timestamp ][ $hook ] ) {
							unset( $this->cron[ $timestamp ][ $hook ] );
						}
						if ( [] === $this->cron[ $timestamp ] ) {
							unset( $this->cron[ $timestamp ] );
						}
					}
				}
				return $cleared;
			}
		);
	}

	/**
	 * Sync events as form id => [timestamp, recurrence].
	 *
	 * @return array<int, array{0: int, 1: string|false}>
	 */
	protected function syncEvents(): array {
		$out = [];
		foreach ( $this->cron as $timestamp => $hooks ) {
			foreach ( $hooks['qonnect_sync_form'] ?? [] as $event ) {
				$out[ (int) $event['args'][0] ] = [ $timestamp, $event['schedule'] ];
			}
		}
		ksort( $out );
		return $out;
	}
}
