<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Kobo;

use Qonnect\Kobo\Connections\CipherUnavailable;
use Qonnect\Kobo\Connections\Connection;
use Qonnect\Kobo\Connections\TokenSource;
use Qonnect\Kobo\Kobo\Client;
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
use Qonnect\Kobo\Tests\Support\FakeTokens;
use Qonnect\Kobo\Tests\Support\InProcessTransport;
use Qonnect\Kobo\Tests\Support\RecordingLogger;
use Qonnect\Kobo\Tests\Unit\TestCase;

final class ClientTest extends TestCase {

	private const TOKEN   = 'synthetic-token-0123456789abcdef';
	private const SERVER  = 'http://mock-kobo.test';
	private const SIMPLE  = 'aSimpleFixture00000001';
	private const GROUPED = 'aGroupedFixture0000002';

	private InProcessTransport $http;
	private FakeTokens $tokens;
	private RecordingLogger $log;

	protected function setUp(): void {
		parent::setUp();
		$this->http   = new InProcessTransport();
		$this->tokens = new FakeTokens();
		$this->log    = new RecordingLogger();
	}

	private function client( string $token = self::TOKEN, string $server = self::SERVER, ?HttpTransport $http = null ): Client {
		return new Client(
			new Connection( 1, 'Test', $server, FakeTokens::encrypt( $token ) ),
			$http ?? $this->http,
			$this->tokens,
			$this->log
		);
	}

	public function test_fr02_who_am_i_returns_username(): void {
		self::assertSame( 'synthetic_user', $this->client()->whoAmI() );
		self::assertSame( self::SERVER . '/me/', $this->http->requests[0]['url'] );
	}

	public function test_sends_token_header_json_accept_and_20s_timeout(): void {
		$this->client()->whoAmI();

		$request = $this->http->requests[0];
		self::assertSame( 'Token ' . self::TOKEN, $request['headers']['Authorization'] );
		self::assertSame( 'application/json', $request['headers']['Accept'] );
		self::assertSame( 20, $request['timeout'] );
	}

	public function test_sec02_token_is_decrypted_per_request_and_never_logged(): void {
		$client = $this->client();
		$client->whoAmI();
		$client->getAsset( self::SIMPLE );
		$client->getData( self::SIMPLE );

		self::assertSame( 3, $this->tokens->calls );
		self::assertNotEmpty( $this->log->entries );
		self::assertStringNotContainsString( self::TOKEN, $this->log->text() );
		self::assertStringNotContainsString( 'Authorization', $this->log->text() );
	}

	public function test_sec02_token_is_not_in_exception_messages(): void {
		$thrown = [];
		foreach ( [ '401', '403', '404', '429', '500', 'html', 'redirect', 'timeout' ] as $mode ) {
			$this->http->extraHeaders = [ 'X-Mock-Error' => $mode ];
			try {
				$this->client()->whoAmI();
			} catch ( KoboException $e ) {
				$thrown[] = $e->getMessage();
			}
		}
		self::assertCount( 8, $thrown );
		self::assertStringNotContainsString( self::TOKEN, implode( "\n", $thrown ) );
	}

	public function test_token_is_never_sent_to_another_host(): void {
		$client = $this->client( self::TOKEN, 'http://mock-kobo.test' );
		$ref    = new \ReflectionMethod( $client, 'getJson' );
		$ref->setAccessible( true );

		try {
			$ref->invoke( $client, 'http://mock-kobo.test.evil.example/me/', 'me' );
			self::fail( 'Expected refusal.' );
		} catch ( InvalidResponseException $e ) {
			self::assertSame( [], $this->http->requests );
			self::assertSame( 0, $this->tokens->calls, 'Token must not even be decrypted.' );
		}
	}

	/**
	 * @return array<string, array{0: string, 1: class-string<KoboException>, 2: string}>
	 */
	public static function errorMap(): array {
		return [
			'401 invalid token' => [ '401', AuthException::class, 'auth_failed' ],
			'403 forbidden'     => [ '403', AuthException::class, 'auth_failed' ],
			'not found 404'     => [ '404', NotFoundException::class, 'not_found' ],
			'rate limit 429'    => [ '429', RateLimitException::class, 'rate_limited' ],
			'server error 500'  => [ '500', TransportException::class, 'server_unreachable' ],
			'unavailable 503'   => [ '503', TransportException::class, 'server_unreachable' ],
			'timeout'           => [ 'timeout', TransportException::class, 'server_unreachable' ],
			'not kobo (html)'   => [ 'html', InvalidResponseException::class, 'not_kobo' ],
			'redirect'          => [ 'redirect', InvalidResponseException::class, 'not_kobo' ],
		];
	}

	/**
	 * @dataProvider errorMap
	 * @param class-string<KoboException> $exception
	 */
	public function test_fr02_maps_errors_to_typed_exceptions( string $mode, string $exception, string $code ): void {
		$this->http->extraHeaders = [ 'X-Mock-Error' => $mode ];

		try {
			$this->client()->whoAmI();
			self::fail( 'Expected ' . $exception );
		} catch ( KoboException $e ) {
			self::assertInstanceOf( $exception, $e );
			self::assertSame( $code, $e->errorCode() );
		}
	}

	public function test_fr02_invalid_token_raises_auth_exception(): void {
		$this->expectException( AuthException::class );
		$this->client( 'invalid-token' )->whoAmI();
	}

	public function test_timeout_is_flagged(): void {
		$this->http->extraHeaders = [ 'X-Mock-Error' => 'timeout' ];
		try {
			$this->client()->whoAmI();
			self::fail( 'Expected timeout.' );
		} catch ( TransportException $e ) {
			self::assertTrue( $e->timedOut() );
		}
	}

	public function test_fr37_rate_limit_exposes_retry_after(): void {
		$this->http->extraHeaders = [
			'X-Mock-Error'       => '429',
			'X-Mock-Retry-After' => '42',
		];
		try {
			$this->client()->getData( self::SIMPLE );
			self::fail( 'Expected rate limit.' );
		} catch ( RateLimitException $e ) {
			self::assertSame( 42, $e->retryAfter() );
		}
	}

	public function test_retry_after_parsing(): void {
		self::assertSame( Client::DEFAULT_RETRY_AFTER, Client::retryAfter( null ) );
		self::assertSame( Client::DEFAULT_RETRY_AFTER, Client::retryAfter( 'soon' ) );
		self::assertSame( 1, Client::retryAfter( '0' ) );
		self::assertSame( 3600, Client::retryAfter( '999999' ) );
		$inTwoMinutes = gmdate( 'D, d M Y H:i:s', time() + 120 ) . ' GMT';
		self::assertEqualsWithDelta( 120, Client::retryAfter( $inTwoMinutes ), 2 );
	}

	public function test_bad_query_is_api_exception_with_status(): void {
		$bad = new class() implements HttpTransport {
			public function get( string $url, array $headers, int $timeout ): HttpResponse {
				return new HttpResponse( 400, [], '{"detail":"bad"}' );
			}
		};
		try {
			$this->client( self::TOKEN, self::SERVER, $bad )->getData( self::SIMPLE );
			self::fail( 'Expected ApiException.' );
		} catch ( ApiException $e ) {
			self::assertSame( 400, $e->getCode() );
			self::assertSame( 'api_error', $e->errorCode() );
		}
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function meWithoutAccount(): array {
		return [
			'anonymous user' => [ '{"username":"AnonymousUser"}' ],
			'no username'    => [ '{"server_time":"2026-11-10T09:00:00Z"}' ],
			'empty username' => [ '{"username":""}' ],
		];
	}

	/**
	 * Kobo can answer HTTP 200 without a valid token, so whoAmI() only
	 * accepts a response that names a real account.
	 *
	 * @dataProvider meWithoutAccount
	 */
	public function test_fr02_token_is_valid_only_when_me_names_an_account( string $body ): void {
		$http = new class( $body ) implements HttpTransport {
			public function __construct( private string $body ) {}
			public function get( string $url, array $headers, int $timeout ): HttpResponse {
				return new HttpResponse( 200, [ 'Content-Type' => 'application/json' ], $this->body );
			}
		};

		try {
			$this->client( self::TOKEN, self::SERVER, $http )->whoAmI();
			self::fail( 'Expected AuthException.' );
		} catch ( AuthException $e ) {
			self::assertSame( 'auth_failed', $e->errorCode() );
		}
	}

	public function test_empty_token_is_never_sent(): void {
		$this->expectException( TokenUnreadableException::class );
		try {
			$this->client( '  ' )->whoAmI();
		} finally {
			self::assertSame( [], $this->http->requests, 'No anonymous request reaches Kobo' );
		}
	}

	public function test_cipher_unavailable_raises_token_unreadable_without_a_request(): void {
		$noCipher = new class() implements TokenSource {
			public function tokenForClient( Connection $connection ): ?string {
				throw new CipherUnavailable( 'Token encryption needs the PHP sodium functions, which are not available.' );
			}
		};
		$client   = new Client( new Connection( 1, 'Test', self::SERVER, 'v1:AAAA' ), $this->http, $noCipher, $this->log );

		try {
			$client->whoAmI();
			self::fail( 'Expected TokenUnreadableException.' );
		} catch ( TokenUnreadableException $e ) {
			self::assertSame( 'token_unreadable', $e->errorCode() );
		}
		self::assertSame( [], $this->http->requests );
	}

	public function test_undecryptable_token_raises_token_unreadable(): void {
		$client = new Client( new Connection( 1, 'Test', self::SERVER, 'garbage' ), $this->http, $this->tokens, $this->log );

		$this->expectException( TokenUnreadableException::class );
		$client->whoAmI();
	}

	public function test_fr10_lists_all_assets_across_pages(): void {
		$assets = $this->client()->listAssets( 2 );

		self::assertCount( 5, $assets );
		self::assertCount( 3, $this->http->requests, '5 assets at 2 per page' );
		$surveys = array_filter( $assets, static fn( $a ) => $a->isSurvey() );
		self::assertCount( 4, $surveys );
		$deployed = array_filter( $surveys, static fn( $a ) => $a->isDeployed() );
		self::assertCount( 3, $deployed );
	}

	public function test_fr10_asset_summary_has_count(): void {
		$assets = $this->client()->listAssets();
		$byUid  = [];
		foreach ( $assets as $asset ) {
			$byUid[ $asset->uid() ] = $asset;
		}

		self::assertSame( 1200, $byUid[ self::SIMPLE ]->submissionCount() );
		self::assertSame( 'Service feedback (synthetic)', $byUid[ self::SIMPLE ]->name() );
		self::assertSame( [], $byUid[ self::SIMPLE ]->content(), 'List responses carry no content.' );
	}

	public function test_fr10_list_surveys_pages_with_limit_offset_and_the_survey_filter(): void {
		$first  = $this->client()->listSurveys( 2, 0 );
		$second = $this->client()->listSurveys( 2, 2 );

		self::assertSame( 4, $first->count(), 'Four surveys; the block is filtered out by Kobo' );
		self::assertCount( 2, $first->assets() );
		self::assertCount( 2, $second->assets() );
		self::assertSame( [], array_intersect( array_map( static fn( $a ) => $a->uid(), $first->assets() ), array_map( static fn( $a ) => $a->uid(), $second->assets() ) ) );
		$query = $this->http->lastQuery();
		self::assertSame( 'asset_type:survey', $query['q'] );
		self::assertSame( '2', $query['limit'] );
		self::assertSame( '2', $query['offset'] );
	}

	public function test_list_surveys_caps_the_page_size(): void {
		$this->client()->listSurveys( 5000, 0 );

		self::assertSame( (string) Client::MAX_ASSET_PAGE_SIZE, $this->http->lastQuery()['limit'] );
	}

	public function test_fr25_account_reports_require_auth(): void {
		$account = $this->client()->account();

		self::assertSame( 'synthetic_user', $account->username() );
		self::assertTrue( $account->requireAuth() );
	}

	public function test_account_without_extra_details_reports_require_auth_unknown(): void {
		$http = new class() implements HttpTransport {
			public function get( string $url, array $headers, int $timeout ): HttpResponse {
				return new HttpResponse( 200, [], '{"username":"synthetic_user","extra_details":{"require_auth":"yes"}}' );
			}
		};

		self::assertNull( $this->client( self::TOKEN, self::SERVER, $http )->account()->requireAuth(), 'Only a JSON boolean counts' );
	}

	public function test_get_asset_returns_content_and_enketo_iframe_url(): void {
		$asset = $this->client()->getAsset( self::GROUPED );

		self::assertSame( self::GROUPED, $asset->uid() );
		self::assertIsArray( $asset->content()['survey'] );
		self::assertSame( 'https://ee.mock-kobo.test/i/synth002', $asset->enketoUrl() );
		self::assertSame( 'vSynthGrouped000000002', $asset->deployedVersionId() );
	}

	public function test_fr25_undeployed_asset_has_no_enketo_url(): void {
		$asset = $this->client()->getAsset( 'aDraftFixture000000004' );

		self::assertFalse( $asset->isDeployed() );
		self::assertNull( $asset->enketoUrl() );
	}

	public function test_malformed_uid_is_rejected_before_any_request(): void {
		try {
			$this->client()->getAsset( '../me' );
			self::fail( 'Expected InvalidArgumentException.' );
		} catch ( \InvalidArgumentException $e ) {
			self::assertSame( [], $this->http->requests );
		}
	}

	public function test_fr31_get_data_pages_through_1200_records_with_cursor_query(): void {
		$client = $this->client();
		$query  = [ '_submission_time' => [ '$gt' => '2026-01-31T00:00:00' ] ];
		$sort   = [ '_submission_time' => 1 ];

		$seen  = [];
		$start = 0;
		$pages = 0;
		do {
			$page = $client->getData( self::SIMPLE, $query, $start, 500, [], $sort );
			foreach ( $page->results() as $s ) {
				$seen[] = $s->submissionTime();
			}
			$start = $page->nextStart();
			++$pages;
		} while ( $page->hasNext() && $pages < 10 );

		// Hourly from 2026-01-01T06:00; Jan 31 00:00 is hour 714, so 1200 - 715 newer.
		self::assertSame( 485, $page->count() );
		self::assertCount( 485, $seen );
		self::assertSame( 1, $pages );
		$sorted = $seen;
		sort( $sorted );
		self::assertSame( $sorted, $seen, 'Ascending by _submission_time' );
		self::assertGreaterThan( '2026-01-31T00:00:00', $seen[0] );

		$sent = $this->http->lastQuery();
		self::assertSame( $query, json_decode( (string) $sent['query'], true ) );
		self::assertSame( $sort, json_decode( (string) $sent['sort'], true ) );
	}

	public function test_get_data_paging_reports_next(): void {
		$client = $this->client();
		$first  = $client->getData( self::SIMPLE, [], 0, 500 );
		$third  = $client->getData( self::SIMPLE, [], 1000, 500 );

		self::assertTrue( $first->hasNext() );
		self::assertSame( 500, $first->nextStart() );
		self::assertSame( 1200, $first->count() );
		self::assertFalse( $third->hasNext() );
		self::assertCount( 200, $third->results() );
	}

	public function test_get_data_sends_fields_parameter(): void {
		$page = $this->client()->getData( self::GROUPED, [], 0, 10, [ '_id', '_uuid', '_submission_time', 'household/size' ] );

		self::assertSame( [ '_id', '_uuid', '_submission_time', 'household/size' ], json_decode( (string) $this->http->lastQuery()['fields'], true ) );
		$record = $page->results()[0]->record();
		self::assertArrayHasKey( 'household/size', $record );
		self::assertArrayNotHasKey( 'household/head_name', $record );
	}

	public function test_submission_exposes_system_fields_and_hides_values_from_dumps(): void {
		$records = $this->client()->getData( 'aGeoFixture00000000003' )->results();
		$first   = $records[0];

		self::assertSame( 300001, $first->id() );
		self::assertSame( '6f0c2a1e-0000-4000-8000-000000300001', $first->uuid() );
		self::assertSame( [ 10.1, 20.1 ], $first->geolocation() );
		self::assertNull( $records[2]->geolocation(), '[null, null] means no location' );
		self::assertStringNotContainsString( 'Synthetic Site', print_r( $first, true ) );
	}

	public function test_validation_status_uid(): void {
		$records = $this->client()->getData( self::GROUPED )->results();

		self::assertNull( $records[0]->validationStatus() );
		self::assertSame( 'validation_status_approved', $records[1]->validationStatus() );
	}

	public function test_the_client_only_reads_from_kobo(): void {
		$client = $this->client();
		$client->whoAmI();
		$client->listSurveys( 2, 0 );
		$client->listAssets( 2 );
		$client->getAsset( self::GROUPED );
		$client->getData( self::SIMPLE );

		self::assertNotEmpty( $this->http->requests );
		foreach ( $this->http->requests as $request ) {
			self::assertArrayNotHasKey( 'method', $request, 'Every request goes through HttpTransport::get().' );
		}
		$methods = array_map( static fn( \ReflectionMethod $m ): string => $m->getName(), ( new \ReflectionClass( Client::class ) )->getMethods() );
		self::assertNotContains( 'request', $methods );
		self::assertSame( [ 'get' ], array_values( array_diff( get_class_methods( \Qonnect\Kobo\Kobo\Http\WpHttpTransport::class ), [ '__construct', 'args', 'response' ] ) ) );
		self::assertSame( [ 'get' ], get_class_methods( HttpTransport::class ) );
	}
}
