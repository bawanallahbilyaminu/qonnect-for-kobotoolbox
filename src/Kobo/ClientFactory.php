<?php
/**
 * Builds Kobo clients.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Kobo;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Connections\Connection;
use Qonnect\Kobo\Connections\TokenSource;
use Qonnect\Kobo\Kobo\Http\HttpTransport;
use Qonnect\Kobo\Support\Logger;

/**
 * One Client per connection, sharing the site's transport and logger.
 */
final class ClientFactory {

	/**
	 * Transport.
	 *
	 * @var HttpTransport
	 */
	private HttpTransport $http;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $log;

	/**
	 * Constructor.
	 *
	 * @param HttpTransport $http Transport.
	 * @param Logger        $log  Logger.
	 */
	public function __construct( HttpTransport $http, Logger $log ) {
		$this->http = $http;
		$this->log  = $log;
	}

	/**
	 * A client for one connection.
	 *
	 * @param Connection  $connection Saved or about-to-be-saved connection.
	 * @param TokenSource $tokens     Where the token comes from.
	 * @throws \InvalidArgumentException When the server URL is invalid.
	 */
	public function make( Connection $connection, TokenSource $tokens ): Client {
		return new Client( $connection, $this->http, $tokens, $this->log );
	}
}
