<?php
/**
 * Removes all plugin data on uninstall (FR-55, SEC-12).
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
 * Drops tables, options, transients and caches on every site, unless
 * qonnect_settings.keep_data_on_uninstall or the
 * `qonnect_keep_data_on_uninstall` filter says to keep them.
 */
final class Uninstaller {

	public const SETTINGS_OPTION = 'qonnect_settings';
	public const CACHE_GROUP     = 'qonnect';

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
	 * Constructor.
	 *
	 * @param Schema       $schema       Schema.
	 * @param Capabilities $capabilities Capabilities.
	 * @param Scheduler    $scheduler    Scheduler.
	 */
	public function __construct( Schema $schema, Capabilities $capabilities, Scheduler $scheduler ) {
		$this->schema       = $schema;
		$this->capabilities = $capabilities;
		$this->scheduler    = $scheduler;
	}

	/**
	 * Whether another copy of the plugin (in another folder) is
	 * installed. They share their data, so uninstall.php keeps it then.
	 *
	 * @param array<int|string, mixed> $installed Installed plugin basenames (keys of get_plugins()).
	 * @param string                   $thisCopy  This copy's basename.
	 */
	public static function otherCopyInstalled( array $installed, string $thisCopy ): bool {
		foreach ( $installed as $basename ) {
			$basename = (string) $basename;
			if ( $thisCopy !== $basename && 'qonnect-for-kobotoolbox.php' === basename( $basename ) && false !== strpos( $basename, '/' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Uninstalls on every site of a network, or the single site.
	 */
	public function run(): void {
		// Users' dismissed boxes (Rest\DismissedController): a screen preference, not data.
		delete_metadata( 'user', 0, 'qonnect_dismissed', '', true );
		if ( is_multisite() ) {
			$ids = get_sites(
				[
					'fields' => 'ids',
					'number' => 0,
				]
			);
			foreach ( is_array( $ids ) ? $ids : [] as $siteId ) {
				switch_to_blog( (int) $siteId );
				$this->uninstallSite();
				restore_current_blog();
			}
			return;
		}
		$this->uninstallSite();
	}

	/**
	 * Uninstalls the current site.
	 */
	public function uninstallSite(): void {
		$this->scheduler->clearAll();
		$this->capabilities->revoke();

		if ( $this->keepData() ) {
			return;
		}

		$this->schema->dropAll();
		$this->deleteOptionsAndTransients();

		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( self::CACHE_GROUP );
		}
	}

	/**
	 * Whether to keep the plugin's data on uninstall.
	 */
	private function keepData(): bool {
		$settings = get_option( self::SETTINGS_OPTION, [] );
		$keep     = is_array( $settings ) && ! empty( $settings['keep_data_on_uninstall'] );

		/**
		 * Whether uninstalling the plugin keeps its tables and settings
		 * (default false: everything is deleted).
		 *
		 * @param bool $keep Keep the data.
		 */
		return (bool) apply_filters( 'qonnect_keep_data_on_uninstall', $keep );
	}

	/**
	 * Deletes every qonnect_* option and transient for the current site.
	 *
	 * Names are looked up with SQL, but each is removed through delete_option()
	 * / delete_transient() so WordPress also clears its per-key and alloptions
	 * caches (a raw DELETE leaves stale values in the object cache).
	 */
	private function deleteOptionsAndTransients(): void {
		global $wpdb;

		$transient        = '_transient_';
		$transientTimeout = '_transient_timeout_';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall: find our own rows by prefix.
		$names = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT option_name FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s',
				$wpdb->options,
				$wpdb->esc_like( 'qonnect_' ) . '%',
				$wpdb->esc_like( $transient . 'qonnect_' ) . '%',
				$wpdb->esc_like( $transientTimeout . 'qonnect_' ) . '%'
			)
		);

		foreach ( is_array( $names ) ? $names : [] as $name ) {
			$name = (string) $name;
			if ( 0 === strpos( $name, $transientTimeout ) ) {
				// Removed with its transient below; delete directly if orphaned.
				delete_option( $name );
			} elseif ( 0 === strpos( $name, $transient ) ) {
				delete_transient( substr( $name, strlen( $transient ) ) );
			} else {
				delete_option( $name );
			}
		}
	}
}
