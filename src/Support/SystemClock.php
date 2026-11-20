<?php
/**
 * The real clock.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Support;

defined( 'ABSPATH' ) || exit;

/**
 * time().
 */
final class SystemClock implements Clock {

	/**
	 * Current Unix time.
	 */
	public function now(): int {
		return time();
	}
}
