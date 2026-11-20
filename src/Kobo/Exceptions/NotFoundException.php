<?php
/**
 * The requested Kobo resource does not exist (HTTP 404).
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Kobo\Exceptions;

defined( 'ABSPATH' ) || exit;

/**
 * The requested Kobo resource does not exist (HTTP 404).
 */
final class NotFoundException extends KoboException {

	/**
	 * UI catalogue code.
	 */
	public function errorCode(): string {
		return 'not_found';
	}
}
