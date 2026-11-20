<?php
/**
 * Unit and contract test bootstrap (no WordPress loaded).
 *
 * @package Qonnect\Kobo\Tests
 */

declare(strict_types=1);

require dirname( __DIR__, 2 ) . '/vendor/autoload.php';

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', sys_get_temp_dir() . '/qonnect-no-wordpress/' );
}
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}
// wpdb output types (WordPress defines each as its own name).
foreach ( [ 'OBJECT', 'ARRAY_A', 'ARRAY_N' ] as $qonnect_output_type ) {
	if ( ! defined( $qonnect_output_type ) ) {
		define( $qonnect_output_type, $qonnect_output_type );
	}
}

// Minimal stand-ins for WordPress classes used in type declarations.
require __DIR__ . '/Support/wp-class-doubles.php';
