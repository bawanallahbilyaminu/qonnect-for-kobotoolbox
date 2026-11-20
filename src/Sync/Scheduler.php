<?php
/**
 * Cron schedules and events for sync.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Sync;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Forms\Form;

/**
 * Owns the plugin's cron hooks and custom intervals (FR-30,
 * FR-37): one recurring `qonnect_sync_connection` event per connection that
 * has forms, with the connection id as its only argument, at the shortest
 * `sync_interval` among its forms (each form's own interval decides when it
 * is due inside the run; default hourly, 15 minutes to daily), and the
 * hourly watchdog. One event per connection lets a run share the
 * connection's request budget fairly across its forms.
 */
final class Scheduler {

	public const SYNC_HOOK     = 'qonnect_sync_connection';
	public const WATCHDOG_HOOK = 'qonnect_sync_watchdog';

	/**
	 * Every cron hook the plugin may schedule, cleared on deactivation.
	 */
	public const SYNC_NOW_HOOK = 'qonnect_sync_now';

	public const HOOKS = [ self::SYNC_HOOK, self::WATCHDOG_HOOK, self::SYNC_NOW_HOOK ];

	/**
	 * Custom intervals in seconds. Core already provides hourly, twicedaily, daily.
	 * Together they cover FR-30's "15 min to daily".
	 */
	public const INTERVALS = [
		'qonnect_15min' => 900,
		'qonnect_30min' => 1800,
		'qonnect_6h'    => 21600,
	];

	/**
	 * Recurrences a form may use, with their length in seconds.
	 */
	public const RECURRENCES = [
		'qonnect_15min' => 900,
		'qonnect_30min' => 1800,
		'hourly'        => 3600,
		'qonnect_6h'    => 21600,
		'twicedaily'    => 43200,
		'daily'         => 86400,
	];

	public const DEFAULT_RECURRENCE = 'hourly';

	/** Form setting (settings_json) holding the recurrence. */
	public const INTERVAL_SETTING = 'sync_interval';

	/**
	 * `cron_schedules` filter callback.
	 *
	 * Anything that schedules an event calls wp_get_schedules(), and so this
	 * filter, sometimes before the theme is set up (on plugins_loaded, by
	 * this or another plugin). Translating then makes WordPress 6.7+ load the
	 * text domain too early ("_load_textdomain_just_in_time was called
	 * incorrectly"), so until after_setup_theme the labels stay in English.
	 * They are shown only by cron tools.
	 *
	 * @param array<string, array{interval: int, display: string}>|mixed $schedules Existing schedules.
	 * @return array<string, array{interval: int, display: string}>|mixed
	 */
	public function registerSchedules( $schedules ) {
		if ( ! is_array( $schedules ) ) {
			return $schedules;
		}
		if ( did_action( 'after_setup_theme' ) || doing_action( 'after_setup_theme' ) ) {
			$labels = [
				'qonnect_15min' => __( 'Every 15 minutes (Qonnect)', 'qonnect-for-kobotoolbox' ),
				'qonnect_30min' => __( 'Every 30 minutes (Qonnect)', 'qonnect-for-kobotoolbox' ),
				'qonnect_6h'    => __( 'Every 6 hours (Qonnect)', 'qonnect-for-kobotoolbox' ),
			];
		} else {
			$labels = [
				'qonnect_15min' => 'Every 15 minutes (Qonnect)',
				'qonnect_30min' => 'Every 30 minutes (Qonnect)',
				'qonnect_6h'    => 'Every 6 hours (Qonnect)',
			];
		}
		foreach ( self::INTERVALS as $name => $seconds ) {
			$schedules[ $name ] = [
				'interval' => $seconds,
				'display'  => $labels[ $name ],
			];
		}
		return $schedules;
	}

	/**
	 * Schedules the hourly watchdog if it is not already scheduled.
	 */
	public function scheduleWatchdog(): void {
		if ( false === wp_next_scheduled( self::WATCHDOG_HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', self::WATCHDOG_HOOK );
		}
	}

	/**
	 * The form's recurrence: its sync_interval setting when valid, else hourly.
	 *
	 * @param Form $form Form.
	 */
	public static function recurrenceFor( Form $form ): string {
		$value = $form->settings()[ self::INTERVAL_SETTING ] ?? null;
		return is_string( $value ) && isset( self::RECURRENCES[ $value ] ) ? $value : self::DEFAULT_RECURRENCE;
	}

	/**
	 * Seconds between scheduled runs of a form.
	 *
	 * @param Form $form Form.
	 */
	public static function intervalFor( Form $form ): int {
		return self::RECURRENCES[ self::recurrenceFor( $form ) ];
	}

	/**
	 * The shortest recurrence among a connection's forms (hourly with none).
	 *
	 * @param Form[] $forms The connection's forms.
	 */
	public static function recurrenceForForms( array $forms ): string {
		$best = self::DEFAULT_RECURRENCE;
		$min  = PHP_INT_MAX;
		foreach ( $forms as $form ) {
			$recurrence = self::recurrenceFor( $form );
			if ( self::RECURRENCES[ $recurrence ] < $min ) {
				$min  = self::RECURRENCES[ $recurrence ];
				$best = $recurrence;
			}
		}
		return $best;
	}

	/**
	 * Makes sure the connection has its recurring sync event at $recurrence.
	 *
	 * @param int    $connectionId Connection id.
	 * @param string $recurrence   Recurrence name (RECURRENCES).
	 * @param int    $now          Current Unix time.
	 * @return bool Whether an event was added or replaced.
	 */
	public function ensureScheduled( int $connectionId, string $recurrence, int $now ): bool {
		$recurrence = isset( self::RECURRENCES[ $recurrence ] ) ? $recurrence : self::DEFAULT_RECURRENCE;
		$event      = wp_get_scheduled_event( self::SYNC_HOOK, [ $connectionId ] );
		if ( false !== $event && $recurrence === $event->schedule ) {
			return false;
		}
		$this->unschedule( $connectionId );
		wp_schedule_event( $now + MINUTE_IN_SECONDS, $recurrence, self::SYNC_HOOK, [ $connectionId ] );
		return true;
	}

	/**
	 * Moves a connection's next run to soon (its event was overdue, or an
	 * administrator asked for a sync).
	 *
	 * @param int    $connectionId Connection id.
	 * @param string $recurrence   Recurrence name.
	 * @param int    $now          Current Unix time.
	 */
	public function reschedule( int $connectionId, string $recurrence, int $now ): void {
		$this->unschedule( $connectionId );
		wp_schedule_event( $now + MINUTE_IN_SECONDS, isset( self::RECURRENCES[ $recurrence ] ) ? $recurrence : self::DEFAULT_RECURRENCE, self::SYNC_HOOK, [ $connectionId ] );
	}

	/**
	 * Next scheduled run of a connection, or null when it has no event.
	 *
	 * @param int $connectionId Connection id.
	 */
	public function nextRun( int $connectionId ): ?int {
		$next = wp_next_scheduled( self::SYNC_HOOK, [ $connectionId ] );
		return false === $next ? null : (int) $next;
	}

	/**
	 * Interval of a connection's event in seconds, or null when it has none.
	 *
	 * @param int $connectionId Connection id.
	 */
	public function scheduledInterval( int $connectionId ): ?int {
		$event = wp_get_scheduled_event( self::SYNC_HOOK, [ $connectionId ] );
		return false === $event || ! isset( self::RECURRENCES[ (string) $event->schedule ] ) ? null : self::RECURRENCES[ (string) $event->schedule ];
	}

	/**
	 * Removes a connection's sync event.
	 *
	 * @param int $connectionId Connection id.
	 */
	public function unschedule( int $connectionId ): void {
		wp_clear_scheduled_hook( self::SYNC_HOOK, [ $connectionId ] );
	}

	/**
	 * Ids of the connections that have a sync event.
	 *
	 * @return int[]
	 */
	public function scheduledConnectionIds(): array {
		$ids  = [];
		$cron = _get_cron_array();
		foreach ( is_array( $cron ) ? $cron : [] as $hooks ) {
			foreach ( is_array( $hooks[ self::SYNC_HOOK ] ?? null ) ? $hooks[ self::SYNC_HOOK ] : [] as $event ) {
				if ( is_array( $event ) && isset( $event['args'][0] ) && is_numeric( $event['args'][0] ) ) {
					$ids[] = (int) $event['args'][0];
				}
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Removes every scheduled event for the plugin's hooks on the current site.
	 */
	public function clearAll(): void {
		foreach ( self::HOOKS as $hook ) {
			wp_unschedule_hook( $hook );
		}
	}
}
