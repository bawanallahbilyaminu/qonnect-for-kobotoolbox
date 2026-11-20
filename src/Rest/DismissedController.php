<?php
/**
 * REST routes for the admin boxes the current user has dismissed.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Rest;

defined( 'ABSPATH' ) || exit;

/**
 * Per user, in the user meta `qonnect_dismissed` (a list of box ids):
 *
 *   GET  /dismissed        {dismissed: [id]}
 *   POST /dismissed        {id}: dismisses one box for the current user
 *
 * Only the boxes in IDS can be dismissed. qonnect_manage plus a wp_rest
 * nonce, like every admin route.
 */
final class DismissedController extends RestController {

	public const META = 'qonnect_dismissed';

	/**
	 * Boxes that can be dismissed: the information box at the end of the
	 * Status page.
	 */
	public const IDS = [ 'info-box' ];

	public const E_INVALID = 'qonnect_dismiss_invalid';

	/**
	 * Permission check for this controller's routes: only users with the
	 * qonnect_manage capability, with a valid wp_rest nonce (SEC-08).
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
			'/dismissed',
			[
				[
					'methods'             => 'GET',
					'callback'            => [ $this, 'list' ],
					'permission_callback' => [ $this, 'canManage' ],
				],
				[
					'methods'             => 'POST',
					'callback'            => [ $this, 'dismiss' ],
					'permission_callback' => [ $this, 'canManage' ],
					'args'                => [
						'id' => [ 'description' => __( 'The box to dismiss.', 'qonnect-for-kobotoolbox' ) ],
					],
				],
			]
		);
	}

	/**
	 * GET /dismissed.
	 */
	public function list(): \WP_REST_Response {
		return new \WP_REST_Response( [ 'dismissed' => self::dismissed( get_current_user_id() ) ], 200 );
	}

	/**
	 * POST /dismissed.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function dismiss( \WP_REST_Request $request ) {
		$id = $request->get_param( 'id' );
		if ( ! is_string( $id ) || ! in_array( $id, self::IDS, true ) ) {
			return self::error( self::E_INVALID, __( 'That box cannot be dismissed.', 'qonnect-for-kobotoolbox' ), 400, [ 'allowed' => self::IDS ] );
		}
		$user      = get_current_user_id();
		$dismissed = self::dismissed( $user );
		if ( ! in_array( $id, $dismissed, true ) ) {
			$dismissed[] = $id;
			update_user_meta( $user, self::META, $dismissed );
		}
		return new \WP_REST_Response( [ 'dismissed' => $dismissed ], 200 );
	}

	/**
	 * The boxes a user has dismissed (known ids only).
	 *
	 * @param int $user User id.
	 * @return string[]
	 */
	private static function dismissed( int $user ): array {
		$stored = get_user_meta( $user, self::META, true );
		return array_values( array_intersect( self::IDS, is_array( $stored ) ? $stored : [] ) );
	}
}
