<?php
/**
 * Where a form's sync stands.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * The sync columns of one qonnect_forms row: high-water mark, the shared
 * fields the stored rows were written with, run lock, failures, backoff and
 * the last reconcile. Read by the sync and the Status page.
 */
final class SyncState {

	public const STATUS_IDLE  = 'idle';
	public const STATUS_ERROR = 'error';

	/**
	 * Highest _submission_time stored, Kobo format (YYYY-MM-DDTHH:MM:SS, UTC).
	 *
	 * @var string|null
	 */
	private ?string $cursor;

	/**
	 * Shared paths when the rows were last written; null before any sync.
	 *
	 * @var string[]|null
	 */
	private ?array $syncedFields;

	/**
	 * Last completed sync (UTC, Y-m-d H:i:s).
	 *
	 * @var string|null
	 */
	private ?string $lastSyncedAt;

	/**
	 * Other columns: status, failure_count, last_error, sync_lock,
	 * sync_lock_until, next_sync_at, reconciled_at, sweep_after_id.
	 *
	 * @var array<string, mixed>
	 */
	private array $run;

	/**
	 * Constructor.
	 *
	 * @param string|null          $cursor       High-water mark, Kobo format.
	 * @param string[]|null        $syncedFields Shared paths of the stored rows.
	 * @param string|null          $lastSyncedAt Last completed sync.
	 * @param array<string, mixed> $run          Run columns (see $run).
	 */
	public function __construct( ?string $cursor, ?array $syncedFields, ?string $lastSyncedAt, array $run = [] ) {
		$this->cursor       = $cursor;
		$this->syncedFields = $syncedFields;
		$this->lastSyncedAt = $lastSyncedAt;
		$this->run          = $run;
	}

	/**
	 * High-water mark in Kobo format, or null before the first record.
	 */
	public function cursor(): ?string {
		return $this->cursor;
	}

	/**
	 * Shared paths of the stored rows, or null before any sync.
	 *
	 * @return string[]|null
	 */
	public function syncedFields(): ?array {
		return $this->syncedFields;
	}

	/**
	 * Last completed sync (UTC, Y-m-d H:i:s).
	 */
	public function lastSyncedAt(): ?string {
		return $this->lastSyncedAt;
	}

	/**
	 * STATUS_IDLE, or STATUS_ERROR after FR-36's consecutive failures.
	 */
	public function status(): string {
		return self::STATUS_ERROR === ( $this->run['sync_status'] ?? null ) ? self::STATUS_ERROR : self::STATUS_IDLE;
	}

	/**
	 * Consecutive failed runs.
	 */
	public function failureCount(): int {
		return (int) ( $this->run['failure_count'] ?? 0 );
	}

	/**
	 * Last failure: reason code, HTTP status, retry-after and time; never a
	 * response body or an answer.
	 *
	 * @return array{reason: string, http_status: int|null, retry_after: int|null, at: string}|null
	 */
	public function lastError(): ?array {
		$data = isset( $this->run['last_error'] ) && is_string( $this->run['last_error'] ) ? json_decode( $this->run['last_error'], true ) : null;
		if ( ! is_array( $data ) || ! isset( $data['reason'], $data['at'] ) ) {
			return null;
		}
		return [
			'reason'      => (string) $data['reason'],
			'http_status' => isset( $data['http_status'] ) ? (int) $data['http_status'] : null,
			'retry_after' => isset( $data['retry_after'] ) ? (int) $data['retry_after'] : null,
			'at'          => (string) $data['at'],
		];
	}

	/**
	 * Earliest Unix time the next scheduled run may start (backoff), or null.
	 */
	public function nextSyncAt(): ?int {
		return self::time( $this->run['next_sync_at'] ?? null );
	}

	/**
	 * Unix time the current run lock expires, or null when not locked.
	 */
	public function lockUntil(): ?int {
		return isset( $this->run['sync_lock'] ) && '' !== $this->run['sync_lock'] ? self::time( $this->run['sync_lock_until'] ?? null ) : null;
	}

	/**
	 * Last Kobo _id covered by an unfinished sweep, or null when none is in
	 * progress.
	 */
	public function sweepAfterId(): ?int {
		$value = $this->run['sweep_after_id'] ?? null;
		return is_numeric( $value ) ? (int) $value : null;
	}

	/**
	 * Unix time of the last complete reconcile (FR-35), or null.
	 */
	public function reconciledAt(): ?int {
		return self::time( $this->run['reconciled_at'] ?? null );
	}

	/**
	 * Kobo `_submission_time` (YYYY-MM-DDTHH:MM:SS) to a DATETIME value, or
	 * null when it is not in that shape.
	 *
	 * @param string $kobo Kobo time.
	 */
	public static function toDatabase( string $kobo ): ?string {
		return 1 === preg_match( '/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2}:\d{2})$/', $kobo, $m ) ? $m[1] . ' ' . $m[2] : null;
	}

	/**
	 * DATETIME value to Kobo format.
	 *
	 * @param string $database DATETIME value.
	 */
	public static function toKobo( string $database ): ?string {
		return 1 === preg_match( '/^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2}:\d{2})$/', $database, $m ) ? $m[1] . 'T' . $m[2] : null;
	}

	/**
	 * Unix time to DATETIME (UTC).
	 *
	 * @param int $time Unix time.
	 */
	public static function datetime( int $time ): string {
		return gmdate( 'Y-m-d H:i:s', $time );
	}

	/**
	 * DATETIME (UTC) to Unix time, or null.
	 *
	 * @param mixed $value Column value.
	 */
	private static function time( $value ): ?int {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value ) ) {
			return null;
		}
		$time = strtotime( $value . ' UTC' );
		return false === $time ? null : $time;
	}
}
