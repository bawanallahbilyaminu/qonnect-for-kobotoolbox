<?php
/**
 * The plugin's class autoloader: Qonnect\Kobo\<Path>\<Class> is
 * src/<Path>/<Class>.php (PSR-4). The plugin has no runtime Composer
 * packages, so this is all it needs; Composer's autoloader is for the
 * development tools and tests only.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'Qonnect\\Kobo\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$relative = substr( $class_name, strlen( $prefix ) );
		if ( 1 !== preg_match( '/^[A-Za-z0-9_\\\\]+$/', $relative ) ) {
			return;
		}
		$file = __DIR__ . '/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);
