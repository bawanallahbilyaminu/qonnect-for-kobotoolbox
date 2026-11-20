<?php
/**
 * Uninstall: removes all plugin data unless "keep data" is set (FR-55).
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$qonnect_autoloader = __DIR__ . '/src/autoload.php';
if ( ! is_readable( $qonnect_autoloader ) ) {
	return;
}
require_once $qonnect_autoloader;

// Copies of this plugin in other folders share its data. While another one
// is still installed, deleting this one keeps everything. WordPress runs
// this file from uninstall_plugin(), so get_plugins() is already loaded.
if ( function_exists( 'get_plugins' ) && \Qonnect\Kobo\Uninstaller::otherCopyInstalled( array_keys( get_plugins() ), basename( __DIR__ ) . '/qonnect-for-kobotoolbox.php' ) ) {
	return;
}

( new \Qonnect\Kobo\Plugin( __DIR__ . '/qonnect-for-kobotoolbox.php' ) )
	->get( \Qonnect\Kobo\Uninstaller::class )
	->run();
