<?php
/**
 * Kobo rate limit (HTTP 429).
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Kobo\Exceptions;

defined( 'ABSPATH' ) || exit;

/**
 * Kobo asked us to slow down. Sync backs off for retryAfter() seconds (FR-37).
 */
final class RateLimitException extends KoboException {

	/**
	 * Seconds to wait before retrying.
	 *
	 * @var int
	 */
	private int $retryAfter;

	/**
	 * Constructor.
	 *
	 * @param int $retryAfter Seconds to wait.
	 */
	public function __construct( int $retryAfter ) {
		parent::__construct( sprintf( 'Kobo rate limit reached; retry after %d seconds.', $retryAfter ), 429 );
		$this->retryAfter = $retryAfter;
	}

	/**
	 * Seconds to wait before retrying.
	 */
	public function retryAfter(): int {
		return $this->retryAfter;
	}

	/**
	 * UI catalogue code.
	 */
	public function errorCode(): string {
		return 'rate_limited';
	}
}
