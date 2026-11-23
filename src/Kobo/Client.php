<?php
/**
 * KoboToolbox API client.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Kobo;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Connections\CipherException;
use Qonnect\Kobo\Connections\Connection;
use Qonnect\Kobo\Connections\TokenSource;
use Qonnect\Kobo\Kobo\Dto\Account;
use Qonnect\Kobo\Kobo\Dto\Asset;
use Qonnect\Kobo\Kobo\Dto\AssetPage;
use Qonnect\Kobo\Kobo\Dto\Page;
use Qonnect\Kobo\Kobo\Dto\Submission;
use Qonnect\Kobo\Kobo\Exceptions\ApiException;
use Qonnect\Kobo\Kobo\Exceptions\AuthException;
use Qonnect\Kobo\Kobo\Exceptions\InvalidResponseException;
use Qonnect\Kobo\Kobo\Exceptions\KoboException;
use Qonnect\Kobo\Kobo\Exceptions\NotFoundException;
use Qonnect\Kobo\Kobo\Exceptions\RateLimitException;
use Qonnect\Kobo\Kobo\Exceptions\TokenUnreadableException;
use Qonnect\Kobo\Kobo\Exceptions\TransportException;
use Qonnect\Kobo\Kobo\Http\HttpResponse;
use Qonnect\Kobo\Kobo\Http\HttpTransport;
use Qonnect\Kobo\Support\Logger;

/**
 * Reads assets and submissions for one connection. It only reads: every
 * request it makes is a GET, and it never creates, changes or deletes
 * anything in a Kobo account.
 *
 * The token is decrypted for each request, inside withToken() only, sent
 * only in the Authorization header to this connection's server, and never
 * stored, logged or returned (SEC-02). A subclass makes its requests
 * through withToken() and keeps these rules. Only admin and cron code
 * paths call this; front-end page views never do (FR-47).
 */
class Client {

	public const TIMEOUT = 20;

	/**
	 * Upper bound on asset pages fetched by listAssets().
	 */
	public const MAX_ASSET_PAGES = 50;

	/**
	 * Largest asset page requested by listSurveys().
	 */
	public const MAX_ASSET_PAGE_SIZE = 100;

	/**
	 * Default Retry-After when Kobo omits the header.
	 */
	public const DEFAULT_RETRY_AFTER = 60;

	/**
	 * Django's name for the anonymous user; never a valid token's account.
	 */
	public const ANONYMOUS_USER = 'AnonymousUser';

	/**
	 * Connection.
	 *
	 * @var Connection
	 */
	private Connection $connection;

	/**
	 * Transport.
	 *
	 * @var HttpTransport
	 */
	private HttpTransport $http;

	/**
	 * Source of the plain token (the connection repository).
	 *
	 * @var TokenSource
	 */
	private TokenSource $tokens;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $log;

	/**
	 * URL builder.
	 *
	 * @var Endpoints
	 */
	private Endpoints $endpoints;

	/**
	 * Constructor.
	 *
	 * @param Connection     $connection Connection.
	 * @param HttpTransport  $http       Transport.
	 * @param TokenSource    $tokens     Token source.
	 * @param Logger         $log        Logger.
	 * @throws \InvalidArgumentException When the server URL is invalid.
	 */
	public function __construct( Connection $connection, HttpTransport $http, TokenSource $tokens, Logger $log ) {
		$this->connection = $connection;
		$this->http       = $http;
		$this->tokens     = $tokens;
		$this->log        = $log;
		$this->endpoints  = new Endpoints( $connection->serverUrl() );
	}

	/**
	 * Username of the token owner; validates a connection (FR-02).
	 *
	 * @throws KoboException On any failure.
	 */
	public function whoAmI(): string {
		return $this->account()->username();
	}

	/**
	 * The token owner's account: username and whether forms require login
	 * (extra_details.require_auth; FR-25).
	 *
	 * @throws KoboException On any failure.
	 */
	public function account(): Account {
		$json     = $this->getJson( $this->endpoints->me(), 'me' );
		$username = isset( $json['username'] ) && is_string( $json['username'] ) ? $json['username'] : '';
		// Kobo answers some requests without a valid token with HTTP 200 and no
		// data, so success alone does not prove the token: only a
		// real account name does.
		if ( '' === $username || 0 === strcasecmp( $username, self::ANONYMOUS_USER ) ) {
			throw new AuthException( esc_html( 'The server did not identify an account for this token.' ) );
		}
		$details = isset( $json['extra_details'] ) && is_array( $json['extra_details'] ) ? $json['extra_details'] : [];
		$require = isset( $details['require_auth'] ) && is_bool( $details['require_auth'] ) ? $details['require_auth'] : null;
		return new Account( $username, $require );
	}

	/**
	 * One page of the account's surveys (asset_type survey only; FR-10).
	 * Kobo pages the asset list with limit and offset.
	 *
	 * @param int $limit  Page size, 1 to 100.
	 * @param int $offset Offset.
	 * @throws KoboException On any failure.
	 */
	public function listSurveys( int $limit, int $offset ): AssetPage {
		$limit  = max( 1, min( self::MAX_ASSET_PAGE_SIZE, $limit ) );
		$json   = $this->getJson( $this->endpoints->assets( $limit, max( 0, $offset ), 'survey' ), 'assets' );
		$assets = [];
		foreach ( self::results( $json ) as $item ) {
			$asset = Asset::fromArray( $item );
			// Defensive: the q filter is server-side; never list non-surveys.
			if ( $asset->isSurvey() ) {
				$assets[] = $asset;
			}
		}
		$count = isset( $json['count'] ) && is_numeric( $json['count'] ) ? (int) $json['count'] : count( $assets );
		return new AssetPage( $count, $assets );
	}

	/**
	 * Every asset the token can see, across pages (FR-10). Filter with
	 * Asset::isSurvey() for forms.
	 *
	 * @param int $limit Page size.
	 * @return Asset[]
	 * @throws KoboException On any failure.
	 */
	public function listAssets( int $limit = 100 ): array {
		$assets = [];
		$offset = 0;
		for ( $page = 0; $page < self::MAX_ASSET_PAGES; $page++ ) {
			$json    = $this->getJson( $this->endpoints->assets( $limit, $offset ), 'assets' );
			$results = self::results( $json );
			foreach ( $results as $item ) {
				$assets[] = Asset::fromArray( $item );
			}
			if ( [] === $results || empty( $json['next'] ) ) {
				break;
			}
			$offset += count( $results );
		}
		return $assets;
	}

	/**
	 * One asset with content and deployment links.
	 *
	 * @param string $uid Asset uid.
	 * @throws KoboException On any failure.
	 * @throws \InvalidArgumentException For a malformed uid.
	 */
	public function getAsset( string $uid ): Asset {
		return Asset::fromArray( $this->getJson( $this->endpoints->asset( $uid ), 'asset ' . $uid ) );
	}

	/**
	 * One page of submissions (FR-31).
	 *
	 * @param string               $uid    Asset uid.
	 * @param array<string, mixed> $query  Mongo-style filter on system fields.
	 * @param int                  $start  Offset.
	 * @param int                  $limit  Page size.
	 * @param string[]             $fields Paths to request; empty for all.
	 * @param array<string, int>   $sort   Sort spec, e.g. ['_submission_time' => 1].
	 * @throws KoboException On any failure.
	 * @throws \InvalidArgumentException For a malformed uid.
	 */
	public function getData( string $uid, array $query = [], int $start = 0, int $limit = 500, array $fields = [], array $sort = [] ): Page {
		$json = $this->getJson( $this->endpoints->data( $uid, $query, $start, $limit, $fields, $sort ), 'data ' . $uid );

		$results = [];
		foreach ( self::results( $json ) as $record ) {
			$results[] = Submission::fromArray( $record );
		}
		$count = isset( $json['count'] ) && is_numeric( $json['count'] ) ? (int) $json['count'] : count( $results );

		return new Page( $count, $results, $start, ! empty( $json['next'] ) );
	}

	/**
	 * URL builder for this connection's server.
	 */
	final protected function endpoints(): Endpoints {
		return $this->endpoints;
	}

	/**
	 * GETs a URL on this connection's server and decodes a JSON object.
	 *
	 * @param string $url   URL built by Endpoints.
	 * @param string $label Short label for the log (no query string).
	 * @return array<mixed>
	 * @throws KoboException On any failure.
	 */
	protected function getJson( string $url, string $label ): array {
		$http = $this->http;
		return self::decode(
			$this->withToken(
				'GET ' . $label,
				$url,
				static fn( array $headers ): HttpResponse => $http->get( $url, $headers, self::TIMEOUT )
			)
		);
	}

	/**
	 * Runs one request to this connection's server with the token in its
	 * headers, logs the outcome and maps HTTP errors to typed exceptions.
	 * The headers exist only for the call to $send.
	 *
	 * @param string                                        $label Log label: method and resource, no query string, no value.
	 * @param string                                        $url   URL built by Endpoints.
	 * @param callable(array<string, string>): HttpResponse $send  Sends the request with these headers.
	 * @throws KoboException On any failure.
	 */
	final protected function withToken( string $label, string $url, callable $send ): HttpResponse {
		if ( ! $this->endpoints->isSameServer( $url ) ) {
			throw new InvalidResponseException( esc_html( 'Refusing to send the token to another host.' ) );
		}

		try {
			$token = $this->tokens->tokenForClient( $this->connection );
		} catch ( CipherException $e ) {
			throw new TokenUnreadableException( esc_html( 'Kobo tokens cannot be decrypted on this site.' ) );
		}
		if ( null === $token ) {
			// The repository has marked the connection needs_reauth.
			throw new TokenUnreadableException( esc_html( 'The saved Kobo token could not be decrypted and must be re-entered.' ) );
		}
		if ( '' === trim( $token ) ) {
			// Never send an anonymous request: Kobo would answer 200 with no data.
			throw new TokenUnreadableException( esc_html( 'The saved Kobo token is empty.' ) );
		}

		$headers = [
			'Authorization' => 'Token ' . $token,
			'Accept'        => 'application/json',
		];
		$started = microtime( true );
		try {
			$response = $send( $headers );
		} catch ( TransportException $e ) {
			$this->log->log( 'warning', 'api', sprintf( '%s failed: %s', $label, $e->timedOut() ? 'timeout' : 'network error' ), null );
			throw $e;
		} finally {
			unset( $token, $headers );
		}

		$this->log->log(
			$response->status() >= 400 ? 'warning' : 'debug',
			'api',
			sprintf( '%s -> HTTP %d in %d ms', $label, $response->status(), (int) round( ( microtime( true ) - $started ) * 1000 ) ),
			null
		);

		$this->assertSuccess( $response );
		return $response;
	}

	/**
	 * A response body decoded as a JSON object.
	 *
	 * @param HttpResponse $response Successful response.
	 * @return array<mixed>
	 * @throws InvalidResponseException When the body is not a JSON object.
	 */
	final protected static function decode( HttpResponse $response ): array {
		$json = json_decode( $response->body(), true );
		if ( ! is_array( $json ) ) {
			throw new InvalidResponseException( esc_html( 'The server did not return JSON.' ) );
		}
		return $json;
	}

	/**
	 * Maps HTTP errors to typed exceptions.
	 *
	 * @param HttpResponse $response Response.
	 * @throws KoboException For any non-2xx status.
	 */
	private function assertSuccess( HttpResponse $response ): void {
		$status = $response->status();
		if ( $status >= 200 && $status < 300 ) {
			return;
		}
		if ( $status >= 300 && $status < 400 ) {
			throw new InvalidResponseException( esc_html( sprintf( 'The server redirected the request (HTTP %d). Check the server URL.', $status ) ), (int) $status );
		}
		if ( 401 === $status || 403 === $status ) {
			throw new AuthException( esc_html( sprintf( 'Kobo rejected the token (HTTP %d).', $status ) ), (int) $status );
		}
		if ( 404 === $status ) {
			throw new NotFoundException( esc_html( 'Kobo resource not found (HTTP 404).' ), 404 );
		}
		if ( 429 === $status ) {
			throw new RateLimitException( (int) self::retryAfter( $response->header( 'retry-after' ) ) );
		}
		if ( $status >= 500 ) {
			throw new TransportException( esc_html( sprintf( 'The Kobo server had an error (HTTP %d).', $status ) ), false, (int) $status );
		}
		throw new ApiException( esc_html( sprintf( 'Kobo refused the request (HTTP %d).', $status ) ), (int) $status );
	}

	/**
	 * Parses Retry-After (seconds or HTTP date), clamped to 1..3600.
	 *
	 * @param string|null $header Header value.
	 */
	public static function retryAfter( ?string $header ): int {
		if ( null === $header || '' === trim( $header ) ) {
			return self::DEFAULT_RETRY_AFTER;
		}
		$header = trim( $header );
		if ( ctype_digit( $header ) ) {
			$seconds = (int) $header;
		} else {
			$when    = strtotime( $header );
			$seconds = false === $when ? self::DEFAULT_RETRY_AFTER : $when - time();
		}
		return max( 1, min( 3600, $seconds ) );
	}

	/**
	 * The `results` list of a paginated response.
	 *
	 * @param array<mixed> $json Decoded response.
	 * @return array<int, array<mixed>>
	 * @throws InvalidResponseException When results is missing.
	 */
	private static function results( array $json ): array {
		if ( ! isset( $json['results'] ) || ! is_array( $json['results'] ) ) {
			throw new InvalidResponseException( esc_html( 'Paginated Kobo response without results.' ) );
		}
		$out = [];
		foreach ( $json['results'] as $item ) {
			if ( is_array( $item ) ) {
				$out[] = $item;
			}
		}
		return $out;
	}
}
