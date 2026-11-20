<?php
/**
 * Network failure or Kobo server error.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Kobo\Exceptions;

defined( 'ABSPATH' ) || exit;

/**
 * The server could not be reached, timed out, or answered 5xx. Retryable.
 */
final class TransportException extends KoboException {

	/**
	 * Whether the request timed out.
	 *
	 * @var bool
	 */
	private bool $timedOut;

	/**
	 * Constructor.
	 *
	 * @param string $message  Message without secrets.
	 * @param bool   $timedOut Whether the request timed out.
	 * @param int    $status   HTTP status for 5xx, 0 for network errors.
	 */
	public function __construct( string $message, bool $timedOut = false, int $status = 0 ) {
		parent::__construct( $message, $status );
		$this->timedOut = $timedOut;
	}

	/**
	 * Whether the request timed out.
	 */
	public function timedOut(): bool {
		return $this->timedOut;
	}

	/**
	 * UI catalogue code.
	 */
	public function errorCode(): string {
		return 'server_unreachable';
	}
}
