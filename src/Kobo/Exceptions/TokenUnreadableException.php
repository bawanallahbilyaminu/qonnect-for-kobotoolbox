<?php
/**
 * The stored token could not be decrypted, so the admin must re-enter it.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Kobo\Exceptions;

defined( 'ABSPATH' ) || exit;

/**
 * The stored token could not be decrypted, so the admin must re-enter it.
 */
final class TokenUnreadableException extends KoboException {

	/**
	 * UI catalogue code.
	 */
	public function errorCode(): string {
		return 'token_unreadable';
	}
}
