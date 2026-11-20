<?php
/**
 * Kobo rejected the token (HTTP 401 or 403).
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Kobo\Exceptions;

defined( 'ABSPATH' ) || exit;

/**
 * Kobo rejected the token (HTTP 401 or 403).
 */
final class AuthException extends KoboException {

	/**
	 * UI catalogue code.
	 */
	public function errorCode(): string {
		return 'auth_failed';
	}
}
