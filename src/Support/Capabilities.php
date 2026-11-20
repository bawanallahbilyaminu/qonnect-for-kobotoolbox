<?php
/**
 * The qonnect_manage capability (FR-70).
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Grants `qonnect_manage` to every role that can `manage_options`.
 *
 * Site owners delegate by adding `qonnect_manage` to another role with any
 * role editor; the plugin checks this capability, never a role name.
 */
final class Capabilities {

	public const MANAGE = 'qonnect_manage';

	/**
	 * Adds the capability to roles that have manage_options.
	 */
	public function grant(): void {
		foreach ( wp_roles()->role_objects as $role ) {
			if ( $role->has_cap( 'manage_options' ) ) {
				$role->add_cap( self::MANAGE );
			}
		}
	}

	/**
	 * Removes the capability from every role.
	 */
	public function revoke(): void {
		foreach ( wp_roles()->role_objects as $role ) {
			$role->remove_cap( self::MANAGE );
		}
	}
}
