<?php
/**
 * Refused Kobo server URL.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Kobo\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Raised by ServerUrlPolicy before any request is made. reason() is one of the
 * REASON_* constants, which the REST layer maps to stable error codes.
 */
final class BlockedServerUrl extends \RuntimeException {

	public const REASON_INVALID      = 'invalid';
	public const REASON_INSECURE     = 'insecure';
	public const REASON_PRIVATE      = 'private';
	public const REASON_PORT         = 'port';
	public const REASON_UNRESOLVABLE = 'unresolvable';

	/**
	 * One of the REASON_* constants.
	 *
	 * @var string
	 */
	private string $reason;

	/**
	 * Constructor.
	 *
	 * @param string $reason  One of the REASON_* constants.
	 * @param string $message Explanation (never includes credentials).
	 */
	public function __construct( string $reason, string $message ) {
		parent::__construct( $message );
		$this->reason = $reason;
	}

	/**
	 * Why the URL was refused.
	 */
	public function reason(): string {
		return $this->reason;
	}
}
