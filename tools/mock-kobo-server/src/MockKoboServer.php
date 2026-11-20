<?php
/**
 * Mock KoboToolbox KPI API v2 server.
 *
 * @package Qonnect\Kobo\Tools
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Tools\MockKobo;

/**
 * Serves fixtures with Kobo-like paging, filtering and errors.
 *
 * Routes:
 *   GET /me/
 *   GET /api/v2/assets/?limit=&offset= (or start=, which Kobo's next links use)
 *   GET /api/v2/assets/{uid}/
 *   GET /api/v2/assets/{uid}/data/?start=&limit=&query=&fields=&sort=
 *   GET, POST /api/v2/assets/{uid}/hooks/                 REST Services (HookStore)
 *   GET, PATCH, DELETE /api/v2/assets/{uid}/hooks/{hook}/
 *
 * Hooks follow a real KoboToolbox server: create is
 * 201 with a uid and the fields sent, settings.custom_headers kept; delete
 * is 204; an unknown hook or asset is 404.
 *
 * Auth: `Authorization: Token <anything>`; the token `invalid-token` gets 401.
 * Without a token the asset list answers 200 with no results, as real Kobo
 * does, so a missing token is not detectable from that endpoint; other routes
 * answer 401 without a token.
 *
 * Behaviour of a real KoboToolbox server:
 *   - `fields` matches exact paths only (a group name returns none of its
 *     children) and Kobo always adds _uuid, meta/rootUuid and _validation_status.
 *   - invalid `query` JSON is 400 with the message under a `query` key.
 *   - `limit` above the maximum is clamped, not rejected.
 *   - the asset list omits `content` and `deployment__links`.
 *
 * Error modes, chosen by request header `X-Mock-Error: <mode>` or by a token
 * of the form `mock-error-<mode>` (so e2e tests can pick a mode through the
 * plugin's connection form):
 *   401 | 403 | 404 | 500 | 502 | 503 | 429 | timeout | html | redirect
 * `X-Mock-Retry-After: <seconds>` sets Retry-After for 429 (default 30).
 * `X-Mock-Delay: <seconds>` delays any response; `timeout` delays 30 s.
 */
final class MockKoboServer {

	public const DEFAULT_LIMIT  = 100;
	public const MAX_LIMIT      = 30000;
	public const ASSET_MAX      = 100;
	public const INVALID_TOKEN  = 'invalid-token';
	public const TIMEOUT_DELAY  = 30;
	public const DEFAULT_RETRY  = 30;
	public const TOKEN_ERROR_RE = '/^mock-error-([a-z0-9]+)$/';

	/**
	 * Fixture store.
	 *
	 * @var FixtureStore
	 */
	private FixtureStore $fixtures;

	/**
	 * REST Services.
	 *
	 * @var HookStore
	 */
	private HookStore $hooks;

	/**
	 * Constructor.
	 *
	 * @param string $fixtureDir Path to tests/fixtures/kobo.
	 */
	public function __construct( string $fixtureDir ) {
		$this->fixtures = new FixtureStore( $fixtureDir );
		$this->hooks    = new HookStore( $fixtureDir );
	}

	/**
	 * Default fixture directory.
	 */
	public static function defaultFixtureDir(): string {
		return dirname( __DIR__, 3 ) . '/tests/fixtures/kobo';
	}

	/**
	 * Handles one request.
	 *
	 * @param MockRequest $request Request.
	 */
	public function handle( MockRequest $request ): MockResponse {
		$delay    = max( 0, (int) ( $request->header( 'x-mock-delay' ) ?? 0 ) );
		$response = $this->route( $request );
		if ( $delay > $response->delaySeconds ) {
			$response->delaySeconds = $delay;
		}
		return $response;
	}

	/**
	 * Routes after auth and error-mode checks.
	 *
	 * @param MockRequest $request Request.
	 */
	private function route( MockRequest $request ): MockResponse {
		$isHook = 1 === preg_match( '#^/api/v2/assets/[A-Za-z0-9]+/hooks/#', '/' . trim( $request->path, '/' ) . '/' );
		if ( 'GET' !== $request->method && ! $isHook ) {
			return MockResponse::json( 405, [ 'detail' => 'Method "' . $request->method . '" not allowed.' ] );
		}

		$token = $this->token( $request );
		$mode  = $request->header( 'x-mock-error' );
		if ( null === $mode && null !== $token && 1 === preg_match( self::TOKEN_ERROR_RE, $token, $m ) ) {
			$mode = $m[1];
		}
		if ( null !== $mode && '' !== $mode ) {
			return $this->errorMode( $mode, $request );
		}

		$path = '/' . trim( $request->path, '/' ) . '/';

		if ( null === $token ) {
			if ( '/api/v2/assets/' === $path ) {
				return MockResponse::json( 200, self::emptyPage() );
			}
			return MockResponse::json( 401, [ 'detail' => 'Authentication credentials were not provided.' ] );
		}
		if ( self::INVALID_TOKEN === $token ) {
			return MockResponse::json( 401, [ 'detail' => 'Invalid token.' ], [ 'WWW-Authenticate' => 'Session' ] );
		}

		if ( '/me/' === $path ) {
			return MockResponse::json( 200, $this->fixtures->me() );
		}
		if ( '/api/v2/assets/' === $path ) {
			return $this->assetList( $request );
		}
		if ( 1 === preg_match( '#^/api/v2/assets/([A-Za-z0-9]+)/$#', $path, $m ) ) {
			return $this->assetDetail( $m[1], $request );
		}
		if ( 1 === preg_match( '#^/api/v2/assets/([A-Za-z0-9]+)/data/$#', $path, $m ) ) {
			return $this->data( $m[1], $request );
		}
		if ( 1 === preg_match( '#^/api/v2/assets/([A-Za-z0-9]+)/hooks/(?:([A-Za-z0-9]+)/)?$#', $path, $m ) ) {
			return $this->hooks( $m[1], $m[2] ?? '', $request );
		}
		return self::notFound();
	}

	/**
	 * REST Services: list, create, read, update, delete.
	 *
	 * @param string      $asset   Asset uid.
	 * @param string      $hookUid Hook uid, or '' for the list.
	 * @param MockRequest $request Request.
	 */
	private function hooks( string $asset, string $hookUid, MockRequest $request ): MockResponse {
		if ( null === $this->fixtures->asset( $asset ) ) {
			return self::notFound();
		}
		if ( '' === $hookUid ) {
			if ( 'GET' === $request->method ) {
				$all = $this->hooks->all( $asset );
				return MockResponse::json(
					200,
					[
						'count'    => count( $all ),
						'next'     => null,
						'previous' => null,
						'results'  => $all,
					]
				);
			}
			if ( 'POST' !== $request->method ) {
				return MockResponse::json( 405, [ 'detail' => 'Method "' . $request->method . '" not allowed.' ] );
			}
			$sent = json_decode( $request->body, true );
			if ( ! is_array( $sent ) || ! isset( $sent['name'], $sent['endpoint'] ) || ! is_string( $sent['endpoint'] ) || 1 !== preg_match( '#^https?://#', $sent['endpoint'] ) ) {
				return MockResponse::json( 400, [ 'endpoint' => [ 'Enter a valid URL.' ] ] );
			}
			$uid  = 'h' . substr( hash( 'sha256', $asset . microtime() . random_int( 0, PHP_INT_MAX ) ), 0, 21 );
			$hook = self::hook( $request, $asset, $uid, $sent, [] );
			$this->hooks->put( $asset, $hook );
			return MockResponse::json( 201, $hook );
		}

		$hook = $this->hooks->find( $asset, $hookUid );
		if ( null === $hook ) {
			return self::notFound();
		}
		switch ( $request->method ) {
			case 'GET':
				return MockResponse::json( 200, $hook );
			case 'PATCH':
				$sent = json_decode( $request->body, true );
				if ( ! is_array( $sent ) ) {
					return MockResponse::json( 400, [ 'detail' => 'JSON parse error.' ] );
				}
				$hook = self::hook( $request, $asset, $hookUid, $sent, $hook );
				$this->hooks->put( $asset, $hook );
				return MockResponse::json( 200, $hook );
			case 'DELETE':
				$this->hooks->delete( $asset, $hookUid );
				return new MockResponse( 204, [], '' );
			default:
				return MockResponse::json( 405, [ 'detail' => 'Method "' . $request->method . '" not allowed.' ] );
		}
	}

	/**
	 * A hook as Kobo returns it: the fields sent over the stored ones.
	 *
	 * @param MockRequest          $request Request.
	 * @param string               $asset   Asset uid.
	 * @param string               $uid     Hook uid.
	 * @param array<mixed>         $sent    Fields sent.
	 * @param array<string, mixed> $stored  Stored hook ([] when new).
	 * @return array<string, mixed>
	 */
	private static function hook( MockRequest $request, string $asset, string $uid, array $sent, array $stored ): array {
		$hook = $stored + [
			'name'               => '',
			'endpoint'           => '',
			'active'             => true,
			'export_type'        => 'json',
			'auth_level'         => 'no_auth',
			'settings'           => [],
			'email_notification' => true,
			'subset_fields'      => [],
			'payload_template'   => '',
			'success_count'      => 0,
			'failed_count'       => 0,
			'pending_count'      => 0,
		];
		foreach ( [ 'name', 'endpoint', 'active', 'export_type', 'auth_level', 'settings', 'email_notification', 'subset_fields', 'payload_template' ] as $key ) {
			if ( array_key_exists( $key, $sent ) ) {
				$hook[ $key ] = $sent[ $key ];
			}
		}
		$base                  = $request->baseUrl . '/api/v2/assets/' . $asset;
		$hook['uid']           = $uid;
		$hook['asset']         = $base . '/';
		$hook['url']           = $base . '/hooks/' . $uid . '/';
		$hook['logs_url']      = $base . '/hooks/' . $uid . '/logs/';
		$hook['date_modified'] = gmdate( 'Y-m-d\TH:i:s\Z' );
		return $hook;
	}

	/**
	 * GET /api/v2/assets/.
	 *
	 * @param MockRequest $request Request.
	 */
	private function assetList( MockRequest $request ): MockResponse {
		$limit = $this->intParam( $request, 'limit', self::ASSET_MAX, 1, self::ASSET_MAX );
		// Kobo accepts offset= and writes start= into its next/previous links.
		$offset = $this->intParam( $request, 'start', $this->intParam( $request, 'offset', 0, 0, PHP_INT_MAX ), 0, PHP_INT_MAX );

		// Only the q=asset_type:<type> filter is supported.
		$type = null;
		if ( isset( $request->query['q'] ) && 1 === preg_match( '/^asset_type:([a-z_]+)$/', $request->query['q'], $m ) ) {
			$type = $m[1];
		}

		$all = [];
		foreach ( $this->fixtures->assetUids() as $uid ) {
			$asset = $this->fixtures->asset( $uid );
			if ( null !== $asset && ( null === $type || ( $asset['asset_type'] ?? '' ) === $type ) ) {
				$all[] = $this->summary( $asset, $request );
			}
		}

		$slice = array_slice( $all, $offset, $limit );
		$count = count( $all );

		return MockResponse::json(
			200,
			[
				'count'    => $count,
				'next'     => $offset + $limit < $count ? $this->pageUrl(
					$request,
					[
						'start' => $offset + $limit,
						'limit' => $limit,
					]
				) : null,
				'previous' => $offset > 0 ? $this->pageUrl(
					$request,
					[
						'start' => max( 0, $offset - $limit ),
						'limit' => $limit,
					]
				) : null,
				'results'  => $slice,
			]
		);
	}

	/**
	 * GET /api/v2/assets/{uid}/.
	 *
	 * @param string      $uid     Asset uid.
	 * @param MockRequest $request Request.
	 */
	private function assetDetail( string $uid, MockRequest $request ): MockResponse {
		$asset = $this->fixtures->asset( $uid );
		if ( null === $asset ) {
			return self::notFound();
		}
		$asset['url']                          = $request->baseUrl . '/api/v2/assets/' . $uid . '/';
		$asset['deployment__submission_count'] = count( $this->fixtures->records( $uid ) );
		return MockResponse::json( 200, $asset );
	}

	/**
	 * GET /api/v2/assets/{uid}/data/.
	 *
	 * @param string      $uid     Asset uid.
	 * @param MockRequest $request Request.
	 */
	private function data( string $uid, MockRequest $request ): MockResponse {
		$asset = $this->fixtures->asset( $uid );
		if ( null === $asset ) {
			return self::notFound();
		}
		if ( empty( $asset['deployment__active'] ) ) {
			return MockResponse::json( 404, [ 'detail' => 'Not found.' ] );
		}

		$start = $this->intParam( $request, 'start', 0, 0, PHP_INT_MAX );
		$limit = $this->intParam( $request, 'limit', self::DEFAULT_LIMIT, 1, self::MAX_LIMIT );

		$param = 'query';
		try {
			$query  = $this->jsonParam( $request, 'query' );
			$filter = new QueryMatcher( self::stringKeyed( $query ?? [] ) );
			$param  = 'fields';
			$fields = $this->jsonParam( $request, 'fields' );
			$param  = 'sort';
			$sort   = $this->jsonParam( $request, 'sort' );
		} catch ( \InvalidArgumentException $e ) {
			// Kobo puts the message under the offending parameter's name.
			return MockResponse::json( 400, [ $param => $e->getMessage() ] );
		}

		$records = array_values( array_filter( $this->fixtures->records( $uid ), [ $filter, 'matches' ] ) );

		if ( is_array( $sort ) && [] !== $sort ) {
			$key = (string) array_key_first( $sort );
			$dir = (int) $sort[ $key ] < 0 ? -1 : 1;
			usort(
				$records,
				static function ( array $a, array $b ) use ( $key, $dir ): int {
					$av = $a[ $key ] ?? null;
					$bv = $b[ $key ] ?? null;
					$c  = is_numeric( $av ) && is_numeric( $bv ) ? (float) $av <=> (float) $bv : strcmp( (string) json_encode( $av ), (string) json_encode( $bv ) );
					return $c * $dir;
				}
			);
		}

		$count = count( $records );
		$page  = array_slice( $records, $start, $limit );

		if ( is_array( $fields ) && [] !== $fields ) {
			$page = array_map( static fn( array $r ): array => self::project( $r, $fields ), $page );
		}

		return MockResponse::json(
			200,
			[
				'count'    => $count,
				'next'     => $start + $limit < $count ? $this->pageUrl(
					$request,
					[
						'start' => $start + $limit,
						'limit' => $limit,
					]
				) : null,
				'previous' => $start > 0 ? $this->pageUrl(
					$request,
					[
						'start' => max( 0, $start - $limit ),
						'limit' => $limit,
					]
				) : null,
				'results'  => $page,
			]
		);
	}

	/**
	 * Keys Kobo returns whatever `fields` asks for.
	 */
	public const ALWAYS_RETURNED = [ '_uuid', 'meta/rootUuid', '_validation_status' ];

	/**
	 * Keeps requested keys by exact path, plus the keys Kobo always adds. A
	 * group name ("household") matches nothing, as on real Kobo.
	 *
	 * @param array<string, mixed> $record Record.
	 * @param array<mixed>         $fields Requested paths.
	 * @return array<string, mixed>
	 */
	private static function project( array $record, array $fields ): array {
		$keep = array_merge( array_map( 'strval', $fields ), self::ALWAYS_RETURNED );
		return array_filter( $record, static fn( $key ): bool => in_array( (string) $key, $keep, true ), ARRAY_FILTER_USE_KEY );
	}

	/**
	 * An empty list page.
	 *
	 * @return array{count: int, next: null, previous: null, results: array<mixed>}
	 */
	private static function emptyPage(): array {
		return [
			'count'    => 0,
			'next'     => null,
			'previous' => null,
			'results'  => [],
		];
	}

	/**
	 * Asset list entry: the detail without content or deployment links (the
	 * real list has neither; FR-21 embeds must read links from the detail).
	 *
	 * @param array<mixed> $asset   Asset detail.
	 * @param MockRequest  $request Request.
	 * @return array<mixed>
	 */
	private function summary( array $asset, MockRequest $request ): array {
		$uid = (string) $asset['uid'];
		unset( $asset['content'], $asset['deployment__links'] );
		$asset['url']                          = $request->baseUrl . '/api/v2/assets/' . $uid . '/';
		$asset['deployment__submission_count'] = count( $this->fixtures->records( $uid ) );
		return $asset;
	}

	/**
	 * Responds for an error mode.
	 *
	 * @param string      $mode    Mode.
	 * @param MockRequest $request Request.
	 */
	private function errorMode( string $mode, MockRequest $request ): MockResponse {
		switch ( $mode ) {
			case '401':
				return MockResponse::json( 401, [ 'detail' => 'Invalid token.' ] );
			case '403':
				return MockResponse::json( 403, [ 'detail' => 'You do not have permission to perform this action.' ] );
			case '404':
				return self::notFound();
			case '429':
				$retry = (string) max( 0, (int) ( $request->header( 'x-mock-retry-after' ) ?? self::DEFAULT_RETRY ) );
				return MockResponse::json( 429, [ 'detail' => 'Request was throttled.' ], [ 'Retry-After' => $retry ] );
			case '500':
			case '502':
			case '503':
				return new MockResponse( (int) $mode, [ 'Content-Type' => 'text/html' ], '<h1>Server Error</h1>' );
			case 'timeout':
				return new MockResponse( 504, [ 'Content-Type' => 'text/plain' ], 'Gateway Timeout', self::TIMEOUT_DELAY );
			case 'html':
				return new MockResponse( 200, [ 'Content-Type' => 'text/html' ], '<!doctype html><title>Not Kobo</title><p>Hello</p>' );
			case 'redirect':
				return new MockResponse( 301, [ 'Location' => 'https://elsewhere.invalid/' ], '' );
			default:
				return MockResponse::json( 400, [ 'detail' => 'Unknown mock error mode ' . $mode ] );
		}
	}

	/**
	 * Token from `Authorization: Token <t>`.
	 *
	 * @param MockRequest $request Request.
	 */
	private function token( MockRequest $request ): ?string {
		$auth = $request->header( 'authorization' );
		if ( null === $auth || 1 !== preg_match( '/^Token\s+(\S+)$/', trim( $auth ), $m ) ) {
			return null;
		}
		return $m[1];
	}

	/**
	 * Integer query parameter, clamped.
	 *
	 * @param MockRequest $request Request.
	 * @param string      $name    Name.
	 * @param int         $fallback Default.
	 * @param int         $min     Min.
	 * @param int         $max     Max.
	 */
	private function intParam( MockRequest $request, string $name, int $fallback, int $min, int $max ): int {
		$raw = $request->query[ $name ] ?? null;
		if ( null === $raw || ! ctype_digit( $raw ) ) {
			return $fallback;
		}
		return max( $min, min( $max, (int) $raw ) );
	}

	/**
	 * JSON query parameter.
	 *
	 * @param MockRequest $request Request.
	 * @param string      $name    Name.
	 * @return array<mixed>|null
	 * @throws \InvalidArgumentException For invalid JSON.
	 */
	private function jsonParam( MockRequest $request, string $name ): ?array {
		if ( ! isset( $request->query[ $name ] ) || '' === $request->query[ $name ] ) {
			return null;
		}
		$data = json_decode( $request->query[ $name ], true );
		if ( ! is_array( $data ) ) {
			throw new \InvalidArgumentException( 'Invalid JSON in ' . $name );
		}
		return $data;
	}

	/**
	 * Same path and query with some parameters replaced.
	 *
	 * @param MockRequest           $request Request.
	 * @param array<string, scalar> $replace Parameters to set.
	 */
	private function pageUrl( MockRequest $request, array $replace ): string {
		$params = array_merge( $request->query, $replace );
		return $request->baseUrl . $request->path . '?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Drops non-string keys.
	 *
	 * @param array<mixed> $data Data.
	 * @return array<string, mixed>
	 */
	private static function stringKeyed( array $data ): array {
		$out = [];
		foreach ( $data as $k => $v ) {
			$out[ (string) $k ] = $v;
		}
		return $out;
	}

	/**
	 * Kobo-style 404.
	 */
	private static function notFound(): MockResponse {
		return MockResponse::json( 404, [ 'detail' => 'Not found.' ] );
	}
}
