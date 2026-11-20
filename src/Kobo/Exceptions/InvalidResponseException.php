<?php
/**
 * The server answered, but not like a KoboToolbox API (non-JSON, redirect, missing fields).
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Kobo\Exceptions;

defined( 'ABSPATH' ) || exit;

/**
 * The server answered, but not like a KoboToolbox API (non-JSON, redirect, missing fields).
 */
final class InvalidResponseException extends KoboException {

	/**
	 * UI catalogue code.
	 */
	public function errorCode(): string {
		return 'not_kobo';
	}
}
