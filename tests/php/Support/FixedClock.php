<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Support;

use Qonnect\Kobo\Support\Clock;

/**
 * A clock tests move by hand.
 */
final class FixedClock implements Clock {

	public int $now;

	public function __construct( int $now = 1793448000 ) {
		$this->now = $now;
	}

	public function now(): int {
		return $this->now;
	}

	public function advance( int $seconds ): void {
		$this->now += $seconds;
	}
}
