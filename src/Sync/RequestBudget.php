<?php
/**
 * Kobo requests left in one sync run.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * FR-37: a run makes at most this many Kobo requests, shared by the pull,
 * the recent-window re-fetch and the reconcile.
 */
final class RequestBudget {

	public const DEFAULT = 60;
	public const MIN     = 1;
	public const MAX     = 500;

	/**
	 * Requests left.
	 *
	 * @var int
	 */
	private int $left;

	/**
	 * Constructor.
	 *
	 * @param int $limit Requests allowed (clamped to MIN..MAX).
	 */
	public function __construct( int $limit = self::DEFAULT ) {
		$this->left = max( self::MIN, min( self::MAX, $limit ) );
	}

	/**
	 * From the site setting qonnect_settings.request_budget (else DEFAULT),
	 * then the `qonnect_request_budget` filter; clamped to MIN..MAX.
	 */
	public static function fromSettings(): self {
		$settings = get_option( 'qonnect_settings', [] );
		$limit    = is_array( $settings ) && isset( $settings['request_budget'] ) && is_numeric( $settings['request_budget'] ) ? (int) $settings['request_budget'] : self::DEFAULT;

		/**
		 * Kobo requests one sync run may make (1 to 500; default 60).
		 *
		 * @param int $limit Requests.
		 */
		$filtered = apply_filters( 'qonnect_request_budget', $limit );
		return new self( is_numeric( $filtered ) ? (int) $filtered : $limit );
	}

	/**
	 * Uses one request; false when none is left.
	 */
	public function take(): bool {
		if ( $this->left <= 0 ) {
			return false;
		}
		--$this->left;
		return true;
	}

	/**
	 * Requests left.
	 */
	public function left(): int {
		return $this->left;
	}
}
