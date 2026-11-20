<?php
/**
 * Unexpected 4xx from Kobo.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Kobo\Exceptions;

defined( 'ABSPATH' ) || exit;

/**
 * Kobo refused the request for another reason (e.g. 400 on a bad query).
 * getCode() is the HTTP status.
 */
final class ApiException extends KoboException {

	/**
	 * UI catalogue code.
	 */
	public function errorCode(): string {
		return 'api_error';
	}
}
