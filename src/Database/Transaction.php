<?php
/**
 * Database transaction helper.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Runs work in one InnoDB transaction: committed when it returns, rolled back
 * when it throws. The plugin's tables use InnoDB (dbDelta's default engine).
 */
final class Transaction {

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
	 * Runs $work inside a transaction.
	 *
	 * @template T
	 * @param callable(): T $work Work.
	 * @return T
	 * @throws \Throwable Whatever $work throws, after rolling back.
	 */
	public function run( callable $work ) {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control, no data.
		$wpdb->query( 'START TRANSACTION' );
		try {
			$result = $work();
		} catch ( \Throwable $e ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control, no data.
			$wpdb->query( 'ROLLBACK' );
			throw $e;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transaction control, no data.
		$wpdb->query( 'COMMIT' );
		return $result;
	}
}
