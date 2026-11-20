<?php
/**
 * One submission ready to be written.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Store;

defined( 'ABSPATH' ) || exit;

/**
 * What the sync stores for one Kobo record (FR-32): the system values it
 * needs, the validation status code, the shared geopoint's coordinates and
 * the shared answers. Built only from a record already filtered by
 * Privacy\Policy.
 */
final class SubmissionRecord {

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
	 * _submission_time as DATETIME (UTC).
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
	 * Shared coordinates, or null.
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
	 * Indexed copies of shared answers by path.
	 *
	 * @var array<string, array{text: string|null, num: float|null}>
	 */
	private array $values;

	/**
	 * Constructor.
	 *
	 * @param int                                                      $koboId           Kobo _id.
	 * @param string                                                   $uuid             Kobo _uuid.
	 * @param string                                                   $submittedAt      DATETIME (UTC).
	 * @param string|null                                              $validationStatus Validation status code.
	 * @param array{0: float, 1: float}|null                           $coordinates      Shared coordinates.
	 * @param array<string, mixed>                                     $data             Shared answers.
	 * @param array<string, array{text: string|null, num: float|null}> $values           Indexed answers.
	 */
	public function __construct( int $koboId, string $uuid, string $submittedAt, ?string $validationStatus, ?array $coordinates, array $data, array $values ) {
		$this->koboId           = $koboId;
		$this->uuid             = $uuid;
		$this->submittedAt      = $submittedAt;
		$this->validationStatus = null === $validationStatus ? null : substr( $validationStatus, 0, 40 );
		$this->coordinates      = $coordinates;
		$this->data             = $data;
		$this->values           = $values;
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
	 * Submission time (DATETIME, UTC).
	 */
	public function submittedAt(): string {
		return $this->submittedAt;
	}

	/**
	 * Validation status code.
	 */
	public function validationStatus(): ?string {
		return $this->validationStatus;
	}

	/**
	 * Shared coordinates.
	 *
	 * @return array{0: float, 1: float}|null
	 */
	public function coordinates(): ?array {
		return $this->coordinates;
	}

	/**
	 * Shared answers.
	 *
	 * @return array<string, mixed>
	 */
	public function data(): array {
		return $this->data;
	}

	/**
	 * Indexed answers.
	 *
	 * @return array<string, array{text: string|null, num: float|null}>
	 */
	public function values(): array {
		return $this->values;
	}

	/**
	 * Hides answers from var_dump/print_r (SEC-06).
	 *
	 * @return array<string, mixed>
	 */
	public function __debugInfo(): array {
		return [
			'uuid'   => $this->uuid,
			'fields' => count( $this->data ),
		];
	}
}
