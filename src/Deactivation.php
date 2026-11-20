<?php
/**
 * Plugin deactivation.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Sync\Scheduler;

/**
 * Unschedules cron events. Data stays until uninstall.
 */
final class Deactivation {

	/**
	 * Scheduler.
	 *
	 * @var Scheduler
	 */
	private Scheduler $scheduler;

	/**
	 * Constructor.
	 *
	 * @param Scheduler $scheduler Scheduler.
	 */
	public function __construct( Scheduler $scheduler ) {
		$this->scheduler = $scheduler;
	}

	/**
	 * Deactivation hook.
	 *
	 * @param bool    $networkWide Whether the plugin is being network-deactivated.
	 */
	public function deactivate( bool $networkWide ): void {
		if ( $networkWide && is_multisite() ) {
			$ids = get_sites(
				[
					'fields' => 'ids',
					'number' => 0,
				]
			);
			foreach ( is_array( $ids ) ? $ids : [] as $siteId ) {
				switch_to_blog( (int) $siteId );
				$this->scheduler->clearAll();
				restore_current_blog();
			}
			return;
		}
		$this->scheduler->clearAll();
	}
}
