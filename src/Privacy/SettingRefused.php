<?php
/**
 * A display settings change the privacy rules refuse.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Privacy;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by PrivacyRules::checkSettings(). Carries the REST error code,
 * a plain message for the admin, the HTTP status and extra error data.
 */
final class SettingRefused extends \RuntimeException {

	/**
	 * REST error code.
	 *
	 * @var string
	 */
	private string $errorCode;

	/**
	 * HTTP status.
	 *
	 * @var int
	 */
	private int $status;

	/**
	 * Extra error data.
	 *
	 * @var array<string, mixed>
	 */
	private array $data;

	/**
	 * Constructor.
	 *
	 * @param string               $errorCode REST error code.
	 * @param string               $message   Plain message.
	 * @param int                  $status    HTTP status.
	 * @param array<string, mixed> $data      Extra error data.
	 */
	public function __construct( string $errorCode, string $message, int $status = 400, array $data = [] ) {
		parent::__construct( $message );
		$this->errorCode = $errorCode;
		$this->status    = $status;
		$this->data      = $data;
	}

	/**
	 * REST error code.
	 */
	public function errorCode(): string {
		return $this->errorCode;
	}

	/**
	 * HTTP status.
	 */
	public function status(): int {
		return $this->status;
	}

	/**
	 * Extra error data.
	 *
	 * @return array<string, mixed>
	 */
	public function data(): array {
		return $this->data;
	}
}
