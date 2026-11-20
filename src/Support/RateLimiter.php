<?php
/**
 * Requests per client per minute on the public routes.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Support;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Privacy\PrivacyRules;

/**
 * SEC-07: at most LIMIT requests per WINDOW seconds per client IP on the
 * public data routes (60 a minute by default), counted in a transient
 * keyed by a hash of the IP so no address is stored in clear. The IP is
 * REMOTE_ADDR unless the site lists its proxies in QONNECT_TRUSTED_PROXIES
 * (ClientIp): forwarded-for headers are set by the client and cannot be
 * trusted otherwise.
 */
final class RateLimiter {

	public const LIMIT  = 60;
	public const WINDOW = 60;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private Clock $clock;

	/**
	 * Constructor.
	 *
	 * @param Clock $clock Clock.
	 */
	public function __construct( Clock $clock, ?PrivacyRules $rules = null ) {
		$this->clock = $clock;
		$this->rules = $rules;
	}

	/**
	 * Privacy choices (their rate limit); null means the default limit.
	 *
	 * @var PrivacyRules|null
	 */
	private ?PrivacyRules $rules;

	/**
	 * Requests allowed per window: LIMIT, or the privacy rules' (0 = no limit).
	 */
	public function limit(): int {
		return null === $this->rules ? self::LIMIT : max( 0, $this->rules->rateLimit() );
	}

	/**
	 * Counts one request; returns 0 when it may go ahead, else the seconds
	 * until the client may try again.
	 *
	 * @param string $client Client key (the IP).
	 */
	public function hit( string $client ): int {
		$limit = $this->limit();
		if ( 0 === $limit ) {
			return 0; // Turned off by the privacy rules.
		}
		$key    = 'qonnect_rl_' . substr( hash( 'sha256', $client . '|' . wp_salt( 'nonce' ) ), 0, 32 );
		$now    = $this->clock->now();
		$window = get_transient( $key );
		if ( ! is_array( $window ) || ! isset( $window['start'], $window['count'] ) || $now - (int) $window['start'] >= self::WINDOW ) {
			$window = [
				'start' => $now,
				'count' => 0,
			];
		}
		if ( (int) $window['count'] >= $limit ) {
			return max( 1, self::WINDOW - ( $now - (int) $window['start'] ) );
		}
		$window['count'] = (int) $window['count'] + 1;
		set_transient( $key, $window, self::WINDOW );
		return 0;
	}

	/**
	 * The requesting client: REMOTE_ADDR, or the forwarded client when the
	 * request came through a trusted proxy (ClientIp).
	 */
	public static function clientIp(): string {
		return ClientIp::current();
	}
}
