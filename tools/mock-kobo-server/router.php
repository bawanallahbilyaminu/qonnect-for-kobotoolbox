<?php
/**
 * Router for PHP's built-in server:
 *
 *   php -S 0.0.0.0:8787 tools/mock-kobo-server/router.php   (npm run mock-kobo)
 *
 * Reachable from wp-env as http://host.docker.internal:8787. Dev tool only;
 * never shipped in the plugin zip. QONNECT_MOCK_FIXTURES picks another
 * fixture folder; QONNECT_MOCK_SERVER another server class (a subclass of
 * MockKoboServer).
 *
 * @package Qonnect\Kobo\Tools
 */

declare(strict_types=1);

use Qonnect\Kobo\Tools\MockKobo\MockKoboServer;
use Qonnect\Kobo\Tools\MockKobo\MockRequest;

require dirname( __DIR__, 2 ) . '/vendor/autoload.php';

$qonnect_headers  = function_exists( 'getallheaders' ) ? getallheaders() : [];
$qonnect_fixtures = getenv( 'QONNECT_MOCK_FIXTURES' );
if ( false === $qonnect_fixtures || '' === $qonnect_fixtures ) {
	$qonnect_fixtures = MockKoboServer::defaultFixtureDir();
}
$qonnect_url = ( empty( $_SERVER['HTTPS'] ) ? 'http' : 'https' ) . '://' . ( $_SERVER['HTTP_HOST'] ?? 'localhost:8787' ) . ( $_SERVER['REQUEST_URI'] ?? '/' );

$qonnect_class = getenv( 'QONNECT_MOCK_SERVER' );
if ( false === $qonnect_class || '' === $qonnect_class || ! is_a( $qonnect_class, MockKoboServer::class, true ) ) {
	$qonnect_class = MockKoboServer::class;
}

$qonnect_response = ( new $qonnect_class( $qonnect_fixtures ) )
	->handle( MockRequest::fromUrl( $qonnect_url, $qonnect_headers, $_SERVER['REQUEST_METHOD'] ?? 'GET', (string) file_get_contents( 'php://input' ) ) );

if ( $qonnect_response->delaySeconds > 0 ) {
	sleep( $qonnect_response->delaySeconds );
}

http_response_code( $qonnect_response->status );
foreach ( $qonnect_response->headers as $qonnect_name => $qonnect_value ) {
	header( $qonnect_name . ': ' . $qonnect_value );
}
echo $qonnect_response->body;
