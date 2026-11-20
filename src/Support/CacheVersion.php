<?php
/**
 * Per-form cache invalidation.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Cached responses for a form are keyed by the option
 * `qonnect_cache_version_{form_id}`, so bumping
 * it invalidates them all, including those in a persistent object cache.
 * Cache transients use the prefix `qonnect_c{form_id}_`; clear() deletes the
 * ones stored in the options table, so deleted data does not linger there.
 */
final class CacheVersion {

	public const OPTION_PREFIX    = 'qonnect_cache_version_';
	public const TRANSIENT_PREFIX = 'qonnect_c';

	/**
	 * WordPress database handle.
	 *
	 * @var \wpdb
	 */
	private \wpdb $wpdb;

	/**
	 * Constructor.
	 *
	 * @param \wpdb $wpdb WordPress database handle.
	 */
	public function __construct( \wpdb $wpdb ) {
		$this->wpdb = $wpdb;
	}

	/**
	 * Current version of a form's cache.
	 *
	 * @param int $formId Form id.
	 */
	public function current( int $formId ): int {
		return (int) get_option( self::OPTION_PREFIX . $formId, 0 );
	}

	/**
	 * Invalidates every cached response of a form.
	 *
	 * @param int $formId Form id.
	 * @return int The new version.
	 */
	public function bump( int $formId ): int {
		$next = $this->current( $formId ) + 1;
		update_option( self::OPTION_PREFIX . $formId, $next, false );
		return $next;
	}

	/**
	 * Transient key prefix for a form's cache.
	 *
	 * @param int $formId Form id.
	 */
	public static function transientPrefix( int $formId ): string {
		return self::TRANSIENT_PREFIX . $formId . '_';
	}

	/**
	 * Deletes a form's cache transients kept in the options table.
	 *
	 * @param int $formId Form id.
	 * @return int Transients deleted.
	 */
	public function clear( int $formId ): int {
		$wpdb   = $this->wpdb;
		$prefix = '_transient_' . self::transientPrefix( $formId );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- finds this plugin's own transients; values are deleted through the transients API.
		$names = $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( $prefix ) . '%' ) );
		$count = 0;
		foreach ( is_array( $names ) ? $names : [] as $name ) {
			if ( delete_transient( substr( (string) $name, strlen( '_transient_' ) ) ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Bumps the version and clears the transients of each form.
	 *
	 * @param int[] $formIds Form ids.
	 */
	public function invalidate( array $formIds ): void {
		foreach ( $formIds as $formId ) {
			$this->bump( (int) $formId );
			$this->clear( (int) $formId );
		}
	}
}
