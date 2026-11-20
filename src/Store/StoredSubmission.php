<?php
/**
 * A stored submission, as callers see it.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Store;

defined( 'ABSPATH' ) || exit;

/**
 * One row of qonnect_submissions with its answers filtered by the current
 * allowlist (a second guard after the sync's own filter).
 */
final class StoredSubmission {

	/**
	 * Row id.
	 *
	 * @var int
	 */
	private int $id;

	/**
	 * Kobo _id.
	 *
	 * @var int
	 */
	private int $koboId;

	/**
	 * Kobo _uuid.
	 *
	 * @var string
	 */
	private string $uuid;

	/**
	 * _submission_time (UTC, Y-m-d H:i:s).
	 *
	 * @var string
	 */
	private string $submittedAt;

	/**
	 * Validation status code, or null.
	 *
	 * @var string|null
	 */
	private ?string $validationStatus;

	/**
	 * Coordinates of the shared geopoint, or null.
	 *
	 * @var array{0: float, 1: float}|null
	 */
	private ?array $coordinates;

	/**
	 * Shared answers by path.
	 *
	 * @var array<string, mixed>
	 */
	private array $data;

	/**
	 * Constructor.
	 *
	 * @param int                            $id               Row id.
	 * @param int                            $koboId           Kobo _id.
	 * @param string                         $uuid             Kobo _uuid.
	 * @param string                         $submittedAt      Submission time.
	 * @param string|null                    $validationStatus Validation status code.
	 * @param array{0: float, 1: float}|null $coordinates      Shared coordinates.
	 * @param array<string, mixed>           $data             Shared answers.
	 */
	public function __construct( int $id, int $koboId, string $uuid, string $submittedAt, ?string $validationStatus, ?array $coordinates, array $data ) {
		$this->id               = $id;
		$this->koboId           = $koboId;
		$this->uuid             = $uuid;
		$this->submittedAt      = $submittedAt;
		$this->validationStatus = $validationStatus;
		$this->coordinates      = $coordinates;
		$this->data             = $data;
	}

	/**
	 * Row id.
	 */
	public function id(): int {
		return $this->id;
	}

	/**
	 * Kobo _id.
	 */
	public function koboId(): int {
		return $this->koboId;
	}

	/**
	 * Kobo _uuid.
	 */
	public function uuid(): string {
		return $this->uuid;
	}

	/**
	 * Submission time (UTC, Y-m-d H:i:s).
	 */
	public function submittedAt(): string {
		return $this->submittedAt;
	}

	/**
	 * Validation status code, or null.
	 */
	public function validationStatus(): ?string {
		return $this->validationStatus;
	}

	/**
	 * Coordinates of the shared geopoint, or null.
	 *
	 * @return array{0: float, 1: float}|null
	 */
	public function coordinates(): ?array {
		return $this->coordinates;
	}

	/**
	 * Shared answers by path.
	 *
	 * @return array<string, mixed>
	 */
	public function data(): array {
		return $this->data;
	}

	/**
	 * Hides answers from var_dump/print_r (SEC-06).
	 *
	 * @return array<string, mixed>
	 */
	public function __debugInfo(): array {
		return [
			'id'     => $this->id,
			'uuid'   => $this->uuid,
			'fields' => count( $this->data ),
		];
	}
}
