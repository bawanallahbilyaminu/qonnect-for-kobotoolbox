<?php
/**
 * Current time, replaceable in tests.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Unix time source, so lock expiry and backoff can be tested.
 */
interface Clock {

	/**
	 * Current Unix time.
	 */
	public function now(): int;
}
