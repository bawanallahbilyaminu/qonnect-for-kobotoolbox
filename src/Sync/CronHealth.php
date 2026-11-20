<?php
/**
 * What the watchdog last saw of WP-Cron.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Stored in the option `qonnect_cron_health` for the Status page: whether
 * DISABLE_WP_CRON is set (then a real cron job must call wp-cron.php), when
 * the watchdog last ran, and what it found. A watchdog that has not run for
 * hours means nothing is triggering WP-Cron at all.
 */
final class CronHealth {

	public const OPTION = 'qonnect_cron_health';

	/**
	 * Whether WordPress's page-load cron is turned off.
	 */
	public static function wpCronDisabled(): bool {
		return defined( 'DISABLE_WP_CRON' ) && (bool) constant( 'DISABLE_WP_CRON' );
	}

	/**
	 * Saves one watchdog report.
	 *
	 * @param int                $now    Unix time.
	 * @param array<string, int> $counts Watchdog counts.
	 */
	public function record( int $now, array $counts ): void {
		update_option(
			self::OPTION,
			[
				'checked_at'        => $now,
				'wp_cron_disabled'  => self::wpCronDisabled(),
				'alternate_wp_cron' => defined( 'ALTERNATE_WP_CRON' ) && (bool) constant( 'ALTERNATE_WP_CRON' ),
			] + $counts,
			false
		);
	}

	/**
	 * The last report, or null before the watchdog ran.
	 *
	 * @return array<string, mixed>|null
	 */
	public function last(): ?array {
		$value = get_option( self::OPTION, null );
		return is_array( $value ) ? $value : null;
	}
}
