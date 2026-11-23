<?php
/**
 * Kobo submission.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Kobo\Dto;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Kobo\Exceptions\InvalidResponseException;

/**
 * One record from /api/v2/assets/{uid}/data/.
 *
 * Holds the FULL record, including fields the admin may have Blocked. It must
 * pass through Privacy\Policy before anything is stored, and it
 * never prints its values (see __debugInfo).
 */
final class Submission {

	/**
	 * Kobo _id.
	 *
	 * @var int
	 */
	private int $id;

	/**
	 * Kobo _uuid.
	 *
	 * @var string
	 */
	private string $uuid;

	/**
	 * _submission_time as sent by Kobo (UTC, ISO 8601 without zone).
	 *
	 * @var string
	 */
	private string $submissionTime;

	/**
	 * Validation status uid, e.g. validation_status_approved.
	 *
	 * @var string|null
	 */
	private ?string $validationStatus;

	/**
	 * Raw decoded record.
	 *
	 * @var array<string, mixed>
	 */
	private array $record;

	/**
	 * Constructor; use fromArray().
	 *
	 * @param int                  $id               _id.
	 * @param string               $uuid             _uuid.
	 * @param string               $submissionTime   _submission_time.
	 * @param string|null          $validationStatus Validation status uid.
	 * @param array<string, mixed> $record           Full record.
	 */
	private function __construct( int $id, string $uuid, string $submissionTime, ?string $validationStatus, array $record ) {
		$this->id               = $id;
		$this->uuid             = $uuid;
		$this->submissionTime   = $submissionTime;
		$this->validationStatus = $validationStatus;
		$this->record           = $record;
	}

	/**
	 * Builds a submission from a decoded record.
	 *
	 * @param array<mixed> $data Decoded record.
	 * @throws InvalidResponseException When system fields are missing.
	 */
	public static function fromArray( array $data ): self {
		if ( ! isset( $data['_id'] ) || ! is_numeric( $data['_id'] ) ) {
			throw new InvalidResponseException( esc_html( 'Submission without _id in Kobo response.' ) );
		}
		if ( ! isset( $data['_uuid'] ) || ! is_string( $data['_uuid'] ) || '' === $data['_uuid'] ) {
			throw new InvalidResponseException( esc_html( 'Submission without _uuid in Kobo response.' ) );
		}
		if ( ! isset( $data['_submission_time'] ) || ! is_string( $data['_submission_time'] ) ) {
			throw new InvalidResponseException( esc_html( 'Submission without _submission_time in Kobo response.' ) );
		}

		$validation = null;
		if ( isset( $data['_validation_status'] ) && is_array( $data['_validation_status'] ) && isset( $data['_validation_status']['uid'] ) && is_string( $data['_validation_status']['uid'] ) ) {
			$validation = $data['_validation_status']['uid'];
		}

		$record = [];
		foreach ( $data as $key => $value ) {
			$record[ (string) $key ] = $value;
		}

		return new self( (int) $data['_id'], $data['_uuid'], $data['_submission_time'], $validation, $record );
	}

	/**
	 * Kobo _id.
	 */
	public function id(): int {
		return $this->id;
	}

	/**
	 * Kobo _uuid.
	 */
	public function uuid(): string {
		return $this->uuid;
	}

	/**
	 * _submission_time (UTC).
	 */
	public function submissionTime(): string {
		return $this->submissionTime;
	}

	/**
	 * Validation status uid, or null when not validated.
	 */
	public function validationStatus(): ?string {
		return $this->validationStatus;
	}

	/**
	 * Kobo's _geolocation as [lat, lng], or null when absent.
	 *
	 * Note: Kobo fills _geolocation from the first geopoint question. Storing
	 * it is only allowed when that question is Allowed (FR-32).
	 *
	 * @return array{0: float, 1: float}|null
	 */
	public function geolocation(): ?array {
		$geo = $this->record['_geolocation'] ?? null;
		if ( is_array( $geo ) && isset( $geo[0], $geo[1] ) && is_numeric( $geo[0] ) && is_numeric( $geo[1] ) ) {
			return [ (float) $geo[0], (float) $geo[1] ];
		}
		return null;
	}

	/**
	 * The full record, for Privacy\Policy only.
	 *
	 * @return array<string, mixed>
	 */
	public function record(): array {
		return $this->record;
	}

	/**
	 * Hides field values from var_dump/print_r (SEC-06).
	 *
	 * @return array<string, mixed>
	 */
	public function __debugInfo(): array {
		return [
			'id'     => $this->id,
			'uuid'   => $this->uuid,
			'fields' => count( $this->record ),
		];
	}
}
