<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Contract;

use PHPUnit\Framework\TestCase;
use Qonnect\Kobo\Tools\MockKobo\MockKoboServer;
use Qonnect\Kobo\Tools\MockKobo\MockRequest;
use Qonnect\Kobo\Tools\MockKobo\MockResponse;

/**
 * Contract of the fixture server (QA strategy "Fixture server"). The client
 * and the sync engine are tested against this behaviour, so these tests
 * pin it down. Shapes match what a real KoboToolbox server returns.
 */
final class MockKoboServerTest extends TestCase {

	private const SIMPLE  = 'aSimpleFixture00000001';
	private const GROUPED = 'aGroupedFixture0000002';
	private const GEO     = 'aGeoFixture00000000003';
	private const DRAFT   = 'aDraftFixture000000004';

	private MockKoboServer $server;

	protected function setUp(): void {
		$this->server = new MockKoboServer( MockKoboServer::defaultFixtureDir() );
	}

	/**
	 * @param array<string, string> $headers
	 */
	private function get( string $pathAndQuery, array $headers = [ 'Authorization' => 'Token synthetic-token' ] ): MockResponse {
		return $this->server->handle( MockRequest::fromUrl( 'http://mock-kobo.test' . $pathAndQuery, $headers ) );
	}

	/**
	 * @param array<string, mixed> $params
	 */
	private static function dataPath( string $uid, array $params ): string {
		$encoded = [];
		foreach ( $params as $k => $v ) {
			$encoded[ $k ] = is_array( $v ) ? json_encode( $v ) : $v;
		}
		return '/api/v2/assets/' . $uid . '/data/?' . http_build_query( $encoded, '', '&', PHP_QUERY_RFC3986 );
	}

	public function test_me_returns_username(): void {
		$res = $this->get( '/me/' );

		self::assertSame( 200, $res->status );
		self::assertSame( 'synthetic_user', $res->decoded()['username'] );
	}

	public function test_missing_or_invalid_token_is_401(): void {
		self::assertSame( 401, $this->get( '/me/', [] )->status );
		$invalid = $this->get( '/me/', [ 'Authorization' => 'Token invalid-token' ] );
		self::assertSame( 401, $invalid->status );
		self::assertSame( [ 'detail' => 'Invalid token.' ], $invalid->decoded() );
		self::assertSame( 401, $this->get( '/me/', [ 'Authorization' => 'Bearer x' ] )->status );
	}

	public function test_kobo_asset_list_without_token_is_200_and_empty(): void {
		$res = $this->get( '/api/v2/assets/?format=json&limit=1', [] );

		self::assertSame( 200, $res->status );
		self::assertSame( 0, $res->decoded()['count'] );
		self::assertSame( [], $res->decoded()['results'] );
	}

	public function test_asset_list_pages_with_limit_and_offset(): void {
		$first = $this->get( '/api/v2/assets/?format=json&limit=2&offset=0' )->decoded();

		self::assertSame( 5, $first['count'] );
		self::assertCount( 2, $first['results'] );
		self::assertNull( $first['previous'] );
		self::assertStringContainsString( 'start=2', $first['next'], 'Kobo writes start= into next links' );

		$last = $this->get( '/api/v2/assets/?format=json&limit=2&offset=4' )->decoded();
		self::assertCount( 1, $last['results'] );
		self::assertNull( $last['next'] );
	}

	public function test_kobo_asset_list_filters_by_asset_type(): void {
		$res = $this->get( '/api/v2/assets/?format=json&limit=2&q=asset_type:survey' )->decoded();

		self::assertSame( 4, $res['count'], 'Five fixtures, one is a block' );
		self::assertCount( 2, $res['results'] );
		self::assertStringContainsString( 'q=asset_type%3Asurvey', (string) $res['next'] );
	}

	public function test_kobo_asset_permissions_carry_the_anonymous_grant(): void {
		$byUid = array_column( $this->get( '/api/v2/assets/' )->decoded()['results'], null, 'uid' );
		$anon  = static function ( array $asset ): array {
			$codes = [];
			foreach ( $asset['permissions'] as $perm ) {
				if ( str_contains( (string) $perm['user'], '/users/AnonymousUser/' ) ) {
					$codes[] = basename( (string) parse_url( (string) $perm['permission'], PHP_URL_PATH ) );
				}
			}
			return $codes;
		};

		self::assertSame( [ 'add_submissions' ], $anon( $byUid[ self::GROUPED ] ) );
		self::assertSame( [ 'view_asset' ], $anon( $byUid[ self::GEO ] ) );
		self::assertSame( [], $anon( $byUid[ self::SIMPLE ] ) );
	}

	public function test_asset_list_follows_its_own_next_link(): void {
		$first  = $this->get( '/api/v2/assets/?format=json&limit=2&offset=0' )->decoded();
		$next   = (string) $first['next'];
		$second = $this->get( (string) substr( $next, strlen( 'http://mock-kobo.test' ) ) )->decoded();

		self::assertNotSame( array_column( $first['results'], 'uid' ), array_column( $second['results'], 'uid' ) );
		self::assertCount( 2, $second['results'] );
	}

	public function test_asset_list_omits_content_and_reports_counts(): void {
		$results = $this->get( '/api/v2/assets/' )->decoded()['results'];
		$byUid   = array_column( $results, null, 'uid' );

		self::assertArrayNotHasKey( 'content', $byUid[ self::SIMPLE ] );
		self::assertArrayNotHasKey( 'deployment__links', $byUid[ self::SIMPLE ], 'The real list has no links; read them from the detail' );
		self::assertSame( 1200, $byUid[ self::SIMPLE ]['deployment__submission_count'] );
		self::assertSame( 'block', $byUid['aBlockFixture000000005']['asset_type'] );
		self::assertFalse( $byUid[ self::DRAFT ]['deployment__active'] );
	}

	public function test_asset_detail_has_survey_and_deployment_links(): void {
		$asset = $this->get( '/api/v2/assets/' . self::GROUPED . '/' )->decoded();

		self::assertSame( self::GROUPED, $asset['uid'] );
		self::assertNotEmpty( $asset['content']['survey'] );
		self::assertNotEmpty( $asset['content']['choices'] );
		self::assertSame( [ 'English (en)', 'Hausa (ha)' ], $asset['content']['translations'] );
		self::assertStringStartsWith( 'https://ee.mock-kobo.test/i/', $asset['deployment__links']['iframe_url'] );
	}

	public function test_unknown_asset_is_404(): void {
		self::assertSame( 404, $this->get( '/api/v2/assets/aDoesNotExist/' )->status );
		self::assertSame( 404, $this->get( '/api/v2/assets/aDoesNotExist/data/' )->status );
	}

	public function test_undeployed_form_has_no_data_endpoint(): void {
		self::assertSame( 404, $this->get( '/api/v2/assets/' . self::DRAFT . '/data/' )->status );
	}

	public function test_large_form_has_1200_records_paged_by_start_and_limit(): void {
		$first = $this->get(
			self::dataPath(
				self::SIMPLE,
				[
					'start' => 0,
					'limit' => 500,
				]
			)
		)->decoded();
		self::assertSame( 1200, $first['count'] );
		self::assertCount( 500, $first['results'] );
		self::assertStringContainsString( 'start=500', $first['next'] );

		$last = $this->get(
			self::dataPath(
				self::SIMPLE,
				[
					'start' => 1000,
					'limit' => 500,
				]
			)
		)->decoded();
		self::assertCount( 200, $last['results'] );
		self::assertNull( $last['next'] );

		$ids = [];
		foreach ( [ 0, 500, 1000 ] as $start ) {
			foreach ( $this->get(
				self::dataPath(
					self::SIMPLE,
					[
						'start' => $start,
						'limit' => 500,
					]
				)
			)->decoded()['results'] as $r ) {
				$ids[] = $r['_id'];
			}
		}
		self::assertCount( 1200, array_unique( $ids ), 'Pages must not overlap or skip.' );
	}

	public function test_default_limit_is_100(): void {
		self::assertCount( 100, $this->get( self::dataPath( self::SIMPLE, [] ) )->decoded()['results'] );
	}

	public function test_generated_records_are_deterministic_and_have_system_fields(): void {
		$a = $this->get( self::dataPath( self::SIMPLE, [ 'limit' => 3 ] ) )->decoded()['results'];
		$b = $this->get( self::dataPath( self::SIMPLE, [ 'limit' => 3 ] ) )->decoded()['results'];

		self::assertSame( $a, $b );
		self::assertSame( 100001, $a[0]['_id'] );
		self::assertSame( '2026-01-01T06:00:00', $a[0]['_submission_time'] );
		self::assertMatchesRegularExpression( '/^[0-9a-f-]{36}$/', $a[0]['_uuid'] );
		self::assertSame( 'north', $a[0]['district'] );
		self::assertIsString( $a[0]['age'], 'Kobo returns answers as strings.' );
	}

	public function test_fr31_query_filters_on_submission_time(): void {
		$res = $this->get(
			self::dataPath(
				self::SIMPLE,
				[
					'query' => [ '_submission_time' => [ '$gt' => '2026-02-01T00:00:00' ] ],
					'limit' => 30000,
				]
			)
		)->decoded();

		// 1,200 hourly records from 2026-01-01T06:00; Feb 1 00:00 is hour 738.
		self::assertSame( 1200 - 739, $res['count'] );
		foreach ( $res['results'] as $r ) {
			self::assertGreaterThan( '2026-02-01T00:00:00', $r['_submission_time'] );
		}
	}

	public function test_query_supports_in_on_id(): void {
		$res = $this->get( self::dataPath( self::GROUPED, [ 'query' => [ '_id' => [ '$in' => [ 200001, 200003 ] ] ] ] ) )->decoded();

		self::assertSame( [ 200001, 200003 ], array_column( $res['results'], '_id' ) );
	}

	public function test_sort_descending(): void {
		$res = $this->get( self::dataPath( self::GEO, [ 'sort' => [ '_submission_time' => -1 ] ] ) )->decoded();

		self::assertSame( [ 300003, 300002, 300001 ], array_column( $res['results'], '_id' ) );
	}

	public function test_kobo_fields_match_exact_paths_and_kobo_adds_system_keys(): void {
		$res = $this->get( self::dataPath( self::GROUPED, [ 'fields' => [ '_id', 'household/size', 'household/members' ] ] ) )->decoded();
		$row = $res['results'][0];

		self::assertSame(
			[ '_id', '_uuid', '_validation_status', 'meta/rootUuid', 'household/size', 'household/members' ],
			array_keys( $row ),
			'Requested paths plus the keys Kobo always adds, in record order'
		);
	}

	public function test_kobo_fields_group_name_matches_no_children(): void {
		$row = $this->get( self::dataPath( self::GROUPED, [ 'fields' => [ '_id', 'household' ] ] ) )->decoded()['results'][0];

		self::assertArrayNotHasKey( 'household/size', $row );
		self::assertArrayNotHasKey( 'household/head_name', $row );
		self::assertSame( [ '_id', '_uuid', '_validation_status', 'meta/rootUuid' ], array_keys( $row ) );
	}

	public function test_limit_above_maximum_is_clamped_not_rejected(): void {
		$res = $this->get( self::dataPath( self::SIMPLE, [ 'limit' => MockKoboServer::MAX_LIMIT + 1 ] ) );

		self::assertSame( 200, $res->status );
		self::assertCount( 1200, $res->decoded()['results'] );
	}

	public function test_bad_query_json_is_400(): void {
		$bad = $this->get( '/api/v2/assets/' . self::SIMPLE . '/data/?query=%7Bnot-json' );
		self::assertSame( 400, $bad->status );
		self::assertArrayHasKey( 'query', $bad->decoded(), 'Kobo keys the message by parameter name' );
		self::assertSame( 400, $this->get( self::dataPath( self::SIMPLE, [ 'query' => [ '$where' => 'x' ] ] ) )->status );
	}

	/**
	 * @return array<string, array{0: string, 1: int}>
	 */
	public static function errorModes(): array {
		return [
			'http 401' => [ '401', 401 ],
			'http 403' => [ '403', 403 ],
			'http 404' => [ '404', 404 ],
			'http 429' => [ '429', 429 ],
			'http 500' => [ '500', 500 ],
			'http 503' => [ '503', 503 ],
			'html'     => [ 'html', 200 ],
			'redirect' => [ 'redirect', 301 ],
			'timeout'  => [ 'timeout', 504 ],
		];
	}

	/**
	 * @dataProvider errorModes
	 */
	public function test_error_modes_by_header( string $mode, int $status ): void {
		$res = $this->get(
			'/me/',
			[
				'Authorization' => 'Token synthetic-token',
				'X-Mock-Error'  => $mode,
			]
		);

		self::assertSame( $status, $res->status );
	}

	/**
	 * @dataProvider errorModes
	 */
	public function test_error_modes_by_token( string $mode, int $status ): void {
		self::assertSame( $status, $this->get( '/me/', [ 'Authorization' => 'Token mock-error-' . $mode ] )->status );
	}

	public function test_429_carries_retry_after(): void {
		$default = $this->get( '/me/', [ 'Authorization' => 'Token mock-error-429' ] );
		self::assertSame( '30', $default->headers['Retry-After'] );

		$custom = $this->get(
			'/me/',
			[
				'Authorization'      => 'Token synthetic-token',
				'X-Mock-Error'       => '429',
				'X-Mock-Retry-After' => '7',
			]
		);
		self::assertSame( '7', $custom->headers['Retry-After'] );
	}

	public function test_timeout_and_delay_modes_ask_router_to_wait(): void {
		self::assertSame( MockKoboServer::TIMEOUT_DELAY, $this->get( '/me/', [ 'Authorization' => 'Token mock-error-timeout' ] )->delaySeconds );

		$slow = $this->get(
			'/me/',
			[
				'Authorization' => 'Token synthetic-token',
				'X-Mock-Delay'  => '3',
			]
		);
		self::assertSame( 200, $slow->status );
		self::assertSame( 3, $slow->delaySeconds );
	}

	public function test_fixtures_hold_only_synthetic_values(): void {
		$dir   = MockKoboServer::defaultFixtureDir();
		$files = array_merge( (array) glob( $dir . '/*.json' ), (array) glob( $dir . '/*/*.json' ) );
		foreach ( array_filter( $files, 'is_string' ) as $file ) {
			$text = (string) file_get_contents( $file );
			self::assertStringNotContainsString( 'kobotoolbox.org', $text, basename( $file ) . ' must use mock hosts only.' );
			self::assertDoesNotMatchRegularExpression( '/Token [0-9a-f]{40}/', $text, basename( $file ) . ' must not hold a token.' );
		}
	}
}
