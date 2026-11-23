<?php
/**
 * Reads and writes the sync columns of qonnect_forms.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Sync;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Database\Schema;
use Qonnect\Kobo\Forms\FormNotSaved;

/**
 * Owns last_cursor, synced_fields, last_synced_at, sync_status,
 * failure_count, last_error, sync_lock, sync_lock_until, next_sync_at,
 * reconciled_at and sweep_after_id (the form's own data stays in
 * FormRepository).
 *
 * The run lock is taken with one conditional UPDATE, so two runs of the
 * same form can never both hold it (unlike a transient, which is not
 * atomic), and it expires on its own if a run dies.
 */
final class SyncStateRepository {

	/**
	 * WordPress database handle.
	 *
	 * @var \wpdb
	 */
	private \wpdb $wpdb;

	/**
	 * Forms table.
	 *
	 * @var string
	 */
	private string $table;

	/**
	 * Constructor.
	 *
	 * @param \wpdb $wpdb WordPress database handle.
	 */
	public function __construct( \wpdb $wpdb ) {
		$this->wpdb  = $wpdb;
		$this->table = ( new Schema( $wpdb ) )->table( 'forms' );
	}

	/**
	 * A form's sync state, or null when the form does not exist.
	 *
	 * @param int $formId Form id.
	 */
	public function state( int $formId ): ?SyncState {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table owned by this plugin; the lock must be read fresh.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, last_cursor, synced_fields, last_synced_at, sync_status, failure_count, last_error, sync_lock, sync_lock_until, next_sync_at, reconciled_at, sweep_after_id FROM %i WHERE id = %d', $this->table, $formId ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}
		$fields = null;
		if ( isset( $row['synced_fields'] ) && '' !== $row['synced_fields'] ) {
			$decoded = json_decode( (string) $row['synced_fields'], true );
			$fields  = is_array( $decoded ) ? array_values( array_map( 'strval', array_filter( $decoded, 'is_string' ) ) ) : [];
		}
		$cursor = isset( $row['last_cursor'] ) && '' !== $row['last_cursor'] ? SyncState::toKobo( (string) $row['last_cursor'] ) : null;
		$run    = [];
		foreach ( [ 'sync_status', 'failure_count', 'last_error', 'sync_lock', 'sync_lock_until', 'next_sync_at', 'reconciled_at', 'sweep_after_id' ] as $column ) {
			$run[ $column ] = $row[ $column ] ?? null;
		}
		return new SyncState( $cursor, $fields, isset( $row['last_synced_at'] ) && '' !== $row['last_synced_at'] ? (string) $row['last_synced_at'] : null, $run );
	}

	/**
	 * Moves the high-water mark forward (never back).
	 *
	 * @param int    $formId Form id.
	 * @param string $cursor Highest _submission_time stored, Kobo format.
	 * @throws FormNotSaved When the row cannot be written.
	 */
	public function advanceCursor( int $formId, string $cursor ): void {
		$value = SyncState::toDatabase( $cursor );
		if ( null === $value ) {
			throw new FormNotSaved( esc_html( 'The sync position is not a valid time.' ) );
		}
		$state = $this->state( $formId );
		if ( null !== $state && null !== $state->cursor() && strcmp( $state->cursor(), $cursor ) >= 0 ) {
			return;
		}
		$this->update( $formId, [ 'last_cursor' => $value ] );
	}

	/**
	 * Records the shared fields the stored rows now hold. With $resetCursor
	 * the next sync starts from the first record (to backfill newly shared
	 * fields).
	 *
	 * @param int      $formId      Form id.
	 * @param string[] $paths       Shared paths.
	 * @param bool     $resetCursor Whether to start again from the first record.
	 * @throws FormNotSaved When the row cannot be written.
	 */
	public function saveSyncedFields( int $formId, array $paths, bool $resetCursor ): void {
		$json = wp_json_encode( array_values( $paths ) );
		if ( ! is_string( $json ) ) {
			throw new FormNotSaved( esc_html( 'The synced fields could not be encoded.' ) );
		}
		$columns = [ 'synced_fields' => $json ];
		if ( $resetCursor ) {
			$columns['last_cursor'] = null;
		}
		$this->update( $formId, $columns );
	}

	/**
	 * Records a completed pull.
	 *
	 * @param int    $formId Form id.
	 * @param string $at     Time (UTC, Y-m-d H:i:s).
	 * @throws FormNotSaved When the row cannot be written.
	 */
	public function markSynced( int $formId, string $at ): void {
		$this->update( $formId, [ 'last_synced_at' => $at ] );
	}

	/**
	 * Takes the run lock unless another run holds an unexpired one.
	 *
	 * @param int    $formId Form id.
	 * @param string $token  This run's random token.
	 * @param int    $now    Current Unix time.
	 * @param int    $ttl    Seconds until the lock expires on its own.
	 * @return bool Whether this run now holds the lock.
	 */
	public function acquireLock( int $formId, string $token, int $now, int $ttl ): bool {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic compare-and-set on this plugin's table.
		$affected = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET sync_lock = %s, sync_lock_until = %s WHERE id = %d AND (sync_lock_until IS NULL OR sync_lock_until < %s)', $this->table, $token, SyncState::datetime( $now + $ttl ), $formId, SyncState::datetime( $now ) ) );
		return 1 === (int) $affected;
	}

	/**
	 * Releases the lock if this run still holds it.
	 *
	 * @param int    $formId Form id.
	 * @param string $token  This run's token.
	 */
	public function releaseLock( int $formId, string $token ): void {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- releases only this run's own lock.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET sync_lock = NULL, sync_lock_until = NULL WHERE id = %d AND sync_lock = %s', $this->table, $formId, $token ) );
	}

	/**
	 * Clears a lock that expired without being released (the run died).
	 *
	 * @param int $formId Form id.
	 * @param int $now    Current Unix time.
	 * @return bool Whether an expired lock was cleared.
	 */
	public function clearExpiredLock( int $formId, int $now ): bool {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- conditional update on this plugin's table.
		$affected = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET sync_lock = NULL, sync_lock_until = NULL WHERE id = %d AND sync_lock_until < %s', $this->table, $formId, SyncState::datetime( $now ) ) );
		return 1 === (int) $affected;
	}

	/**
	 * Records a successful run: failures reset, status idle (FR-36: a
	 * successful run also ends the stopped state), next run due at $nextAt.
	 *
	 * @param int      $formId Form id.
	 * @param int|null $nextAt Unix time the form is next due (null: now).
	 * @throws FormNotSaved When the row cannot be written.
	 */
	public function recordSuccess( int $formId, ?int $nextAt = null ): void {
		$this->update(
			$formId,
			[
				'sync_status'   => SyncState::STATUS_IDLE,
				'failure_count' => 0,
				'last_error'    => null,
				'next_sync_at'  => null === $nextAt ? null : SyncState::datetime( $nextAt ),
			]
		);
	}

	/**
	 * Saves where the sweep stands: the last Kobo _id whose range is done,
	 * or null when no sweep is in progress.
	 *
	 * @param int      $formId Form id.
	 * @param int|null $after  Last _id covered.
	 * @throws FormNotSaved When the row cannot be written.
	 */
	public function saveSweepPosition( int $formId, ?int $after ): void {
		$this->update( $formId, [ 'sweep_after_id' => $after ] );
	}

	/**
	 * Clears everything a form's sync built up (its stored data was deleted):
	 * the next sync starts from the first record.
	 *
	 * @param int $formId Form id.
	 * @throws FormNotSaved When the row cannot be written.
	 */
	public function reset( int $formId ): void {
		$this->update(
			$formId,
			[
				'last_cursor'    => null,
				'synced_fields'  => null,
				'last_synced_at' => null,
				'reconciled_at'  => null,
				'sweep_after_id' => null,
			]
		);
	}

	/**
	 * Records a failed run.
	 *
	 * @param int         $formId       Form id.
	 * @param int         $failures     Consecutive failures now.
	 * @param string      $reason       SyncFailed reason code.
	 * @param int|null    $httpStatus   HTTP status, if any.
	 * @param int|null    $retryAfter   Seconds Kobo asked to wait, if any.
	 * @param int         $now          Current Unix time.
	 * @param int|null    $nextSyncAt   Earliest next scheduled run, or null.
	 * @param string      $status       SyncState::STATUS_*.
	 * @throws FormNotSaved When the row cannot be written.
	 */
	public function recordFailure( int $formId, int $failures, string $reason, ?int $httpStatus, ?int $retryAfter, int $now, ?int $nextSyncAt, string $status ): void {
		$error = wp_json_encode(
			[
				'reason'      => $reason,
				'http_status' => $httpStatus,
				'retry_after' => $retryAfter,
				'at'          => SyncState::datetime( $now ),
			]
		);
		$this->update(
			$formId,
			[
				'sync_status'   => $status,
				'failure_count' => min( 255, $failures ),
				'last_error'    => is_string( $error ) ? $error : null,
				'next_sync_at'  => null === $nextSyncAt ? null : SyncState::datetime( $nextSyncAt ),
			]
		);
	}

	/**
	 * Records a complete reconcile (FR-35).
	 *
	 * @param int $formId Form id.
	 * @param int $at     Unix time.
	 * @throws FormNotSaved When the row cannot be written.
	 */
	public function markReconciled( int $formId, int $at ): void {
		$this->update( $formId, [ 'reconciled_at' => SyncState::datetime( $at ) ] );
	}

	/**
	 * Updates sync columns of one form.
	 *
	 * @param int                  $formId  Form id.
	 * @param array<string, mixed> $columns Columns.
	 * @throws FormNotSaved When the row cannot be written.
	 */
	private function update( int $formId, array $columns ): void {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table owned by this plugin.
		$ok = $wpdb->update( $this->table, $columns, [ 'id' => $formId ], null, [ '%d' ] );
		if ( false === $ok ) {
			throw new FormNotSaved( esc_html( 'The sync state could not be saved.' ) );
		}
	}
}
