<?php
/**
 * Plugin Name:       Qonnect for KoboToolbox
 * Description:       Show your KoboToolbox results on your WordPress site, safely: embed forms and display counts, tables and maps from only the fields you choose. Not affiliated with or endorsed by Kobo, Inc.
 * Version:           0.1.1
 * Requires at least: 6.5
 * Requires PHP:      8.0
 * Author:            Halal NumeriQ
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       qonnect-for-kobotoolbox
 * Domain Path:       /languages
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

// Only one copy may run: copies of this plugin in different folders share
// their tables and settings, so the first one loaded runs and the others
// pause.
if ( defined( 'QONNECT_PLUGIN_FILE' ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			global $pagenow;
			if ( 'plugins.php' !== $pagenow || ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			echo '<div class="notice notice-warning"><p>'
				. esc_html__( 'Two copies of Qonnect for KoboToolbox are active, so one of them is paused. Deactivate the one you no longer need; your settings and data are kept.', 'qonnect-for-kobotoolbox' )
				. '</p></div>';
		}
	);
	return;
}
define( 'QONNECT_PLUGIN_FILE', __FILE__ );

$qonnect_autoloader = __DIR__ . '/src/autoload.php';

if ( ! is_readable( $qonnect_autoloader ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			global $pagenow;
			if ( 'plugins.php' !== $pagenow || ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			echo '<div class="notice notice-error"><p>'
				. esc_html__( 'Qonnect for KoboToolbox is missing files. Please reinstall the plugin.', 'qonnect-for-kobotoolbox' )
				. '</p></div>';
		}
	);
	return;
}

require_once $qonnect_autoloader;

$qonnect_plugin = new \Qonnect\Kobo\Plugin( __FILE__ );

register_activation_hook(
	__FILE__,
	static function ( $network_wide = false ) use ( $qonnect_plugin ): void {
		$qonnect_plugin->get( \Qonnect\Kobo\Activation::class )->activate( (bool) $network_wide );
	}
);

register_deactivation_hook(
	__FILE__,
	static function ( $network_wide = false ) use ( $qonnect_plugin ): void {
		$qonnect_plugin->get( \Qonnect\Kobo\Deactivation::class )->deactivate( (bool) $network_wide );
	}
);

add_action( 'plugins_loaded', [ $qonnect_plugin, 'boot' ] );
