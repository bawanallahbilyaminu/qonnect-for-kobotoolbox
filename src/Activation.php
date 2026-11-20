<?php
/**
 * Plugin activation and schema updates.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Database\Schema;
use Qonnect\Kobo\Support\Capabilities;
use Qonnect\Kobo\Sync\Scheduler;

/**
 * Creates tables, grants the capability and schedules cron, per site.
 */
final class Activation {

	/**
	 * Schema.
	 *
	 * @var Schema
	 */
	private Schema $schema;

	/**
	 * Capabilities.
	 *
	 * @var Capabilities
	 */
	private Capabilities $capabilities;

	/**
	 * Scheduler.
	 *
	 * @var Scheduler
	 */
	private Scheduler $scheduler;

	/**
	 * Main plugin file.
	 *
	 * @var string
	 */
	private string $pluginFile;

	/**
	 * Constructor.
	 *
	 * @param Schema       $schema       Schema.
	 * @param Capabilities $capabilities Capabilities.
	 * @param Scheduler    $scheduler    Scheduler.
	 * @param string       $pluginFile   Main plugin file.
	 */
	public function __construct( Schema $schema, Capabilities $capabilities, Scheduler $scheduler, string $pluginFile ) {
		$this->schema       = $schema;
		$this->capabilities = $capabilities;
		$this->scheduler    = $scheduler;
		$this->pluginFile   = $pluginFile;
	}

	/**
	 * Activation hook. Network activation sets up every existing site (NFR-01).
	 *
	 * @param bool    $networkWide Whether the plugin is being network-activated.
	 */
	public function activate( bool $networkWide ): void {
		if ( $networkWide && is_multisite() ) {
			foreach ( $this->siteIds() as $siteId ) {
				switch_to_blog( $siteId );
				$this->activateSite();
				restore_current_blog();
			}
			return;
		}
		$this->activateSite();
	}

	/**
	 * Sets up the current site.
	 */
	public function activateSite(): void {
		$this->schema->install();
		$this->capabilities->grant();
		$this->scheduler->scheduleWatchdog();
	}

	/**
	 * Runs dbDelta again when the stored schema version is behind the code.
	 */
	public function maybeUpgrade(): void {
		if ( ! $this->schema->isCurrent() ) {
			$this->schema->install();
		}
	}

	/**
	 * `wp_initialize_site`: set up new sites when the plugin is network-active.
	 *
	 * @param \WP_Site $site The new site.
	 */
	public function onNewSite( \WP_Site $site ): void {
		if ( ! $this->networkActive() ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		$this->activateSite();
		restore_current_blog();
	}

	/**
	 * Whether this plugin is network-active: the check
	 * is_plugin_active_for_network() makes, which is not loaded everywhere a
	 * site can be created.
	 */
	private function networkActive(): bool {
		if ( ! is_multisite() ) {
			return false;
		}
		$active = get_site_option( 'active_sitewide_plugins', [] );
		return is_array( $active ) && isset( $active[ plugin_basename( $this->pluginFile ) ] );
	}

	/**
	 * Ids of all sites in the network.
	 *
	 * @return int[]
	 */
	private function siteIds(): array {
		$ids = get_sites(
			[
				'fields' => 'ids',
				'number' => 0,
			]
		);
		return array_map( 'intval', is_array( $ids ) ? $ids : [] );
	}
}
