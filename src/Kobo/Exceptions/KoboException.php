<?php
/**
 * Base class for errors raised by Kobo\Client.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Kobo\Exceptions;

defined( 'ABSPATH' ) || exit;

/**
 * Every exception from Kobo\Client extends this. The UI maps errorCode() to
 * a plain-language message. Messages never contain
 * tokens, headers or response bodies.
 */
abstract class KoboException extends \RuntimeException {

	/**
	 * Stable machine-readable code for the UI message catalogue.
	 */
	abstract public function errorCode(): string;
}
