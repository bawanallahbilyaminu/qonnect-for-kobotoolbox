<?php
/**
 * REST routes for the debug log.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Rest;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Support\DebugLog;

/**
 * qonnect_manage plus a wp_rest nonce (SEC-08):
 *
 *   GET    /log   {enabled, count, max, entries: newest 200}
 *   PUT    /log   {enabled: bool}
 *   DELETE /log   clears every entry
 *
 * Entries hold fixed messages with ids, counts and reason codes only
 * (DebugLog); nothing here can add to them.
 */
final class LogController extends RestController {

	public const E_LOG_INVALID = 'qonnect_log_invalid';

	/**
	 * Debug log.
	 *
	 * @var DebugLog
	 */
	private DebugLog $log;

	/**
	 * Constructor.
	 *
	 * @param DebugLog $log Debug log.
	 */
	public function __construct( DebugLog $log ) {
		$this->log = $log;
	}

	/**
	 * Permission check for this controller's admin routes: only users with
	 * the qonnect_manage capability, with a valid wp_rest nonce (SEC-08).
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return true|\WP_Error
	 */
	public function canManage( \WP_REST_Request $request ) {
		if ( ! current_user_can( 'qonnect_manage' ) ) {
			return self::forbidden();
		}
		return self::nonceError( $request ) ?? true;
	}

	/**
	 * Registers the routes. Runs on rest_api_init.
	 */
	public function registerRoutes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/log',
			[
				[
					'methods'             => 'GET',
					'callback'            => [ $this, 'show' ],
					'permission_callback' => [ $this, 'canManage' ],
				],
				[
					'methods'             => 'PUT, PATCH',
					'callback'            => [ $this, 'update' ],
					'permission_callback' => [ $this, 'canManage' ],
					'args'                => [
						'enabled' => [ 'description' => __( 'Whether the debug log records sync events and errors.', 'qonnect-for-kobotoolbox' ) ],
					],
				],
				[
					'methods'             => 'DELETE',
					'callback'            => [ $this, 'clear' ],
					'permission_callback' => [ $this, 'canManage' ],
				],
			]
		);
	}

	/**
	 * GET /log.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 */
	public function show( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response( $this->body(), 200 );
	}

	/**
	 * PUT /log.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update( \WP_REST_Request $request ) {
		$value = $request->get_param( 'enabled' );
		$flag  = is_bool( $value ) ? $value : ( in_array( $value, [ 1, '1', 'true' ], true ) ? true : ( in_array( $value, [ 0, '0', 'false' ], true ) ? false : null ) );
		if ( null === $flag ) {
			return self::error( self::E_LOG_INVALID, __( 'Send "enabled" as true or false.', 'qonnect-for-kobotoolbox' ), 400 );
		}
		$this->log->setEnabled( $flag );
		return new \WP_REST_Response( $this->body(), 200 );
	}

	/**
	 * DELETE /log.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 */
	public function clear( \WP_REST_Request $request ): \WP_REST_Response {
		$deleted = $this->log->clear();
		return new \WP_REST_Response( [ 'cleared' => $deleted ] + $this->body(), 200 );
	}

	/**
	 * The log's state and newest entries.
	 *
	 * @return array<string, mixed>
	 */
	private function body(): array {
		return [
			'enabled' => $this->log->enabled(),
			'count'   => $this->log->count(),
			'max'     => DebugLog::MAX_ROWS,
			'entries' => array_map(
				static fn( array $entry ): array => [ 'created_at' => self::iso( $entry['created_at'] ) ] + $entry,
				$this->log->entries()
			),
		];
	}
}
