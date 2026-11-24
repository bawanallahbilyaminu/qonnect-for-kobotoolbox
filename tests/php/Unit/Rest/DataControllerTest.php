<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Rest;

use Brain\Monkey\Functions;
use Qonnect\Kobo\Database\Transaction;
use Qonnect\Kobo\Forms\FieldPolicies;
use Qonnect\Kobo\Forms\Form;
use Qonnect\Kobo\Rest\DataController as D;
use Qonnect\Kobo\Store\DataQuery;
use Qonnect\Kobo\Support\CacheVersion;
use Qonnect\Kobo\Support\Capabilities;
use Qonnect\Kobo\Support\RateLimiter;
use Qonnect\Kobo\Support\ResponseCache;
use Qonnect\Kobo\Sync\SyncRunner;
use Qonnect\Kobo\Tests\Support\ArraySubmissionReader;
use Qonnect\Kobo\Tests\Support\FixtureForms as F;
use Qonnect\Kobo\Tests\Support\InMemoryTransients;
use Qonnect\Kobo\Tests\Unit\Sync\SyncTestCase;

/**
 * GET /data, /count, /geo (FR-40, FR-41, FR-42, FR-47; SEC-04, SEC-07;
 * T-P2). Rows come from a real sync of the synthetic fixtures; the query is
 * applied by ArraySubmissionReader (the SQL is covered by the integration
 * suite).
 */
final class DataControllerTest extends SyncTestCase {

	use InMemoryTransients;

	private const GEO = 'aGeoFixture00000000003';

	private ArraySubmissionReader $reader;

	/** @var array<string, bool> */
	private array $caps = [];

	private int $koboRequests = 0;

	protected function setUp(): void {
		parent::setUp();
		$this->stubTransients( $this->wpdb );
		$this->reader = new ArraySubmissionReader( $this->submissions, $this->wpdb );
		Functions\when( 'current_user_can' )->alias( fn( string $cap ): bool => $this->caps[ $cap ] ?? false );
		Functions\when( 'wp_salt' )->justReturn( 'synthetic-nonce-salt' );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ): string => trim( strip_tags( (string) $v ) ) );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
	}

	protected function tearDown(): void {
		unset( $_SERVER['REMOTE_ADDR'] );
		parent::tearDown();
	}

	private function controller(): D {
		$versions = new CacheVersion( $this->wpdb );
		return new D(
			$this->forms,
			new FieldPolicies( $this->policyRows, new Transaction( $this->wpdb ), $versions ),
			$this->reader,
			$this->states,
			new ResponseCache( $versions ),
			new RateLimiter( $this->clock )
		);
	}

	/** A synced grouped form; the head's name stays Blocked. */
	private function grouped(): Form {
		$form = $this->register( F::GROUPED, [ 'household/size', 'household/members/member_age', 'monthly_income', 'services' ] );
		$this->forms->setPublished( $form->id(), true );
		$this->sync( $form );
		return $form;
	}

	/**
	 * A synced geo form.
	 *
	 * @param string[] $shared
	 */
	private function geo( array $shared = [ 'site_name', 'location', 'status' ] ): Form {
		$form = $this->register( self::GEO, $shared );
		$this->forms->setPublished( $form->id(), true );
		$this->sync( $form );
		return $form;
	}

	private function sync( Form $form ): void {
		self::assertSame( SyncRunner::SYNCED, $this->runner()->manual( $form->id() ) );
		$this->koboRequests = count( $this->http->requests );
	}

	/**
	 * @param array<string, mixed> $params
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function get( string $route, Form $form, array $params = [] ) {
		$request = new \WP_REST_Request( 'GET', '/qonnect/v1/' . $route . '/' . $form->id() );
		$request->set_param( 'id', (string) $form->id() );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return $this->controller()->{$route}( $request );
	}

	/**
	 * @param mixed $result
	 * @return array<string, mixed>
	 */
	private static function body( $result ): array {
		self::assertInstanceOf( \WP_REST_Response::class, $result, $result instanceof \WP_Error ? $result->get_error_code() : '' );
		self::assertSame( 200, $result->get_status() );
		return (array) json_decode( (string) json_encode( $result->get_data() ), true );
	}

	/**
	 * @param mixed $result
	 */
	private static function assertError( $result, string $code, int $status ): \WP_Error {
		self::assertInstanceOf( \WP_Error::class, $result, 'Expected ' . $code );
		self::assertSame( $code, $result->get_error_code() );
		self::assertSame( $status, ( (array) $result->get_error_data() )['status'] );
		return $result;
	}

	private function assertNoKoboRequest(): void {
		self::assertCount( $this->koboRequests, $this->http->requests, 'FR-47: no Kobo request from a public route' );
	}

	// ---- Routes ------------------------------------------------------------------------

	public function test_uc07_the_read_routes_are_public_get_routes(): void {
		$routes = [];
		Functions\expect( 'register_rest_route' )->times( 3 )->andReturnUsing(
			static function ( string $ns, string $route, array $args ) use ( &$routes ): bool {
				$routes[ $route ] = [ $ns, $args[0]['methods'], $args[0]['permission_callback'] ];
				return true;
			}
		);
		$this->controller()->registerRoutes();
		self::assertSame(
			[
				'/data/(?P<id>\d+)'  => [ 'qonnect/v1', 'GET', '__return_true' ],
				'/count/(?P<id>\d+)' => [ 'qonnect/v1', 'GET', '__return_true' ],
				'/geo/(?P<id>\d+)'   => [ 'qonnect/v1', 'GET', '__return_true' ],
			],
			$routes
		);
	}

	public function test_an_unknown_form_is_404(): void {
		$form                                 = $this->grouped();
		$this->wpdb->rows['wp_qonnect_forms'] = [];
		foreach ( [ 'data', 'count', 'geo' ] as $route ) {
			self::assertError( $this->get( $route, $form ), D::E_FORM_NOT_FOUND, 404 );
		}
	}

	public function test_tp10_fr16_an_unpublished_form_answers_like_a_missing_one_and_leaks_nothing(): void {
		$form    = $this->grouped();
		$missing = [];
		foreach ( [ 'data', 'count', 'geo' ] as $route ) {
			$missing[ $route ] = $this->get( $route, F::form( F::GROUPED, 987654 ) );
		}
		self::body( $this->get( 'count', $form ) ); // Cached while published.
		$this->forms->setPublished( $form->id(), false );

		foreach ( [ 'data', 'count', 'geo' ] as $route ) {
			$error = self::assertError( $this->get( $route, $form, [ 'fields' => 'household/size' ] ), D::E_FORM_NOT_FOUND, 404 );
			self::assertInstanceOf( \WP_Error::class, $missing[ $route ] );
			self::assertSame( $missing[ $route ]->get_error_message(), $error->get_error_message(), 'Same answer as for a form that does not exist' );
			self::assertSame( [ 'status' => 404 ], $error->get_error_data() );
			$text = (string) json_encode( [ $error->get_error_code(), $error->get_error_message(), $error->get_error_data() ] );
			foreach ( [ 'household', '120.5', 'Synthetic', (string) $form->id() ] as $secret ) {
				self::assertStringNotContainsString( $secret, $text, $route );
			}
		}
		self::assertCount( 1, $this->reader->calls, 'Nothing was read for the unpublished form, not even from the cache' );
		$this->assertNoKoboRequest();
	}

	// ---- T-P2: only shared fields --------------------------------------------------------

	public function test_tp2_a_blocked_field_requested_by_name_is_refused_with_no_value(): void {
		$form  = $this->grouped();
		$error = self::assertError( $this->get( 'data', $form, [ 'fields' => 'household/size,household/head_name' ] ), D::E_FIELD_NOT_SHARED, 400 );

		self::assertSame( [ 'household/head_name' ], ( (array) $error->get_error_data() )['fields'] );
		self::assertStringNotContainsString( 'Synthetic Head', (string) json_encode( $error ), 'No value in the error' );
		self::assertSame( [], $this->reader->calls, 'Refused before any read' );
	}

	public function test_tp2_a_field_not_in_the_form_or_a_system_key_is_refused(): void {
		$form = $this->grouped();
		foreach ( [ 'no_such_field', '_uuid', '_id', '_attachments', 'meta/instanceID', 'household' ] as $field ) {
			self::assertError( $this->get( 'data', $form, [ 'fields' => [ $field ] ] ), D::E_FIELD_NOT_SHARED, 400 );
		}
	}

	public function test_tp2_rows_hold_only_shared_fields_and_repeat_answers_as_lists(): void {
		$body = self::body(
			$this->get(
				'data',
				$this->grouped(),
				[
					'sort'  => '_submission_time',
					'order' => 'asc',
				]
			)
		);

		self::assertSame( [ 'household/members/member_age', 'household/size', 'monthly_income', 'services' ], $body['fields'], 'Default: every shared field' );
		self::assertSame( 3, $body['total'] );
		self::assertSame(
			[
				'household/members/member_age' => [ '41', '12' ],
				'household/size'               => '3',
				'monthly_income'               => '120.5',
				'services'                     => 'water health',
			],
			$body['rows'][0]['values']
		);
		self::assertArrayNotHasKey( 'submitted_at', $body['rows'][0], 'Only when asked for' );
		self::assertStringNotContainsString( 'Synthetic Head', (string) json_encode( $body ) );
		self::assertStringNotContainsString( 'member_sex', (string) json_encode( $body ) );
		self::assertStringNotContainsString( '6f0c2a1e', (string) json_encode( $body ), 'No uuid or id is published' );
		$this->assertNoKoboRequest();
	}

	private function stubDisplay(): void {
		Functions\when( 'number_format_i18n' )->alias( static fn( $n, $decimals = 0 ): string => number_format( (float) $n, (int) $decimals ) );
		Functions\when( 'wp_date' )->alias(
			static fn( string $format, int $time, ?\DateTimeZone $zone = null ): string => ( new \DateTimeImmutable( '@' . $time ) )->setTimezone( $zone ?? new \DateTimeZone( 'UTC' ) )->format( $format )
		);
		$this->options['date_format'] = 'Y-m-d';
		$this->options['time_format'] = 'H:i';
	}

	public function test_display_mode_returns_text_in_the_forms_formats_and_still_refuses_blocked_fields(): void {
		$this->stubDisplay();
		$form = $this->grouped();
		$this->forms->saveSettings( $form->id(), [ 'number_format' => 'dot_comma' ] );

		$body = self::body(
			$this->get(
				'data',
				$form,
				[
					'fields'  => '_submission_time,services,monthly_income,household/members/member_age',
					'display' => '1',
					'sort'    => '_submission_time',
					'order'   => 'asc',
				]
			)
		);
		self::assertSame(
			[
				'_submission_time'             => '2026-02-02 10:00',
				'services'                     => 'Water point, Health centre',
				'monthly_income'               => '120,5',
				'household/members/member_age' => '41, 12',
			],
			$body['rows'][0]['values'],
			'Choice labels, number format, repeat answers as a list'
		);
		self::assertArrayNotHasKey( 'submitted_at', $body['rows'][0] );
		self::assertError(
			$this->get(
				'data',
				$form,
				[
					'fields'  => 'household/head_name',
					'display' => '1',
				]
			),
			D::E_FIELD_NOT_SHARED,
			400
		);

		$raw = self::body(
			$this->get(
				'data',
				$form,
				[
					'fields' => 'monthly_income',
					'sort'   => '_submission_time',
					'order'  => 'asc',
				]
			)
		);
		self::assertSame( '120.5', $raw['rows'][0]['values']['monthly_income'], 'Raw values without display' );
	}

	public function test_display_mode_on_the_map_formats_popup_values(): void {
		$this->stubDisplay();
		$form = $this->geo();
		$body = self::body(
			$this->get(
				'geo',
				$form,
				[
					'fields'  => 'status',
					'display' => 'true',
				]
			)
		);
		self::assertSame( [ 'status' => 'Working' ], $body['points'][0]['values'] );
	}

	public function test_requested_fields_and_the_submission_time(): void {
		$body = self::body(
			$this->get(
				'data',
				$this->grouped(),
				[
					'fields' => [ '_submission_time', 'household/size' ],
					'sort'   => '_submission_time',
					'order'  => 'desc',
				]
			)
		);

		self::assertSame( [ '_submission_time', 'household/size' ], $body['fields'] );
		self::assertSame( [ 'household/size' => '0' ], $body['rows'][0]['values'] );
		self::assertSame( '2026-02-04T08:15:00Z', $body['rows'][0]['submitted_at'] );
	}

	public function test_a_field_blocked_after_the_sync_is_refused_and_never_returned(): void {
		$form = $this->grouped();
		$this->share( $form, [ 'household/size' ] );

		self::assertError( $this->get( 'data', $form, [ 'fields' => 'monthly_income' ] ), D::E_FIELD_NOT_SHARED, 400 );
		$body = self::body( $this->get( 'data', $form ) );
		self::assertSame( [ 'household/size' ], $body['fields'] );
		self::assertStringNotContainsString( '120.5', (string) json_encode( $body ), 'Still stored until the next sync purges it, but never served' );
	}

	public function test_too_many_fields_are_refused(): void {
		$fields = array_map( static fn( int $i ): string => 'f' . $i, range( 1, D::MAX_FIELDS + 1 ) );
		self::assertError( $this->get( 'data', $this->grouped(), [ 'fields' => $fields ] ), D::E_TOO_MANY_FIELDS, 400 );
	}

	// ---- Sort, filters, dates, search, paging -----------------------------------------------

	public function test_sort_only_on_a_shared_field_outside_repeats(): void {
		$form = $this->grouped();
		self::assertError( $this->get( 'data', $form, [ 'sort' => 'household/head_name' ] ), D::E_SORT_INVALID, 400 );
		self::assertError( $this->get( 'data', $form, [ 'sort' => 'household/members/member_age' ] ), D::E_SORT_INVALID, 400 );
		self::assertError(
			$this->get(
				'data',
				$form,
				[
					'sort'  => 'household/size',
					'order' => 'sideways',
				]
			),
			D::E_SORT_INVALID,
			400
		);

		$body = self::body(
			$this->get(
				'data',
				$form,
				[
					'sort'   => 'monthly_income',
					'order'  => 'asc',
					'fields' => 'monthly_income',
				]
			)
		);
		self::assertSame( [ '0', '80', '120.5' ], array_column( array_column( $body['rows'], 'values' ), 'monthly_income' ), 'Numbers sort as numbers' );
		$query = $this->reader->calls[0][1];
		self::assertInstanceOf( DataQuery::class, $query );
		self::assertTrue( $query->sortNumeric );
	}

	public function test_filters_only_on_shared_indexed_fields(): void {
		$form = $this->geo();
		self::assertError( $this->get( 'data', $form, [ 'filters' => [ 'caretaker_phone' => '+000 000 0001' ] ] ), D::E_FILTER_INVALID, 400 );
		self::assertError( $this->get( 'data', $form, [ 'filters' => [ 'site_name' => 'Synthetic Site 1' ] ] ), D::E_FILTER_INVALID, 400 );
		self::assertError( $this->get( 'data', $form, [ 'filters' => 'not json' ] ), D::E_FILTER_INVALID, 400 );
		self::assertError( $this->get( 'data', $form, [ 'filters' => [ 'status' => [ 'working' ] ] ] ), D::E_FILTER_INVALID, 400 );

		$body = self::body(
			$this->get(
				'data',
				$form,
				[
					'filters' => '{"status":"broken"}',
					'fields'  => 'site_name',
				]
			)
		);
		self::assertSame( 1, $body['total'] );
		self::assertSame( 'Synthetic Site 2', $body['rows'][0]['values']['site_name'] );
	}

	/**
	 * Every date reaches the database as a date that exists.
	 *
	 * @dataProvider dates
	 */
	public function test_fr40_a_date_becomes_a_valid_datetime( string $value, string $time, ?string $expected ): void {
		$date = new \ReflectionMethod( D::class, 'date' );
		$date->setAccessible( true );
		self::assertSame( $expected, $date->invoke( null, $value, $time ) );
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string|null}>
	 */
	public static function dates(): array {
		$from = '00:00:00';
		$to   = '23:59:59';
		return [
			'from'                    => [ '2026-02-03', $from, '2026-02-03 00:00:00' ],
			'to'                      => [ '2026-02-03', $to, '2026-02-03 23:59:59' ],
			'leap day'                => [ '2028-02-29', $to, '2028-02-29 23:59:59' ],
			'from 31 February'        => [ '2026-02-31', $from, '2026-03-01 00:00:00' ],
			'to 31 February'          => [ '2026-02-31', $to, '2026-02-28 23:59:59' ],
			'to 31 November'          => [ '2026-11-31', $to, '2026-11-30 23:59:59' ],
			'from day 0'              => [ '2026-03-00', $from, '2026-03-01 00:00:00' ],
			'to day 0'                => [ '2026-03-00', $to, '2026-02-28 23:59:59' ],
			'from month 0'            => [ '2026-00-10', $from, '2026-01-01 00:00:00' ],
			'to month 0'              => [ '2026-00-10', $to, '2025-12-31 23:59:59' ],
			'year 0'                  => [ '0000-00-00', $from, '1000-01-01 00:00:00' ],
			'month 13'                => [ '2026-13-01', $from, null ],
			'date and time'           => [ '2026-02-03T10:00:00Z', $from, '2026-02-03 10:00:00' ],
			'time past the year 9999' => [ '9999-12-31T23:00:00-05:00', $to, '9999-12-31 23:59:59' ],
		];
	}

	public function test_dates_filter_the_submission_time(): void {
		$form = $this->grouped();
		self::assertError( $this->get( 'data', $form, [ 'from' => '02/03/2026' ] ), D::E_DATE_INVALID, 400 );
		self::assertError( $this->get( 'count', $form, [ 'to' => 'yesterday' ] ), D::E_DATE_INVALID, 400 );

		self::assertSame( 2, self::body( $this->get( 'count', $form, [ 'from' => '2026-02-03' ] ) )['count'] );
		self::assertSame(
			1,
			self::body(
				$this->get(
					'count',
					$form,
					[
						'from' => '2026-02-03',
						'to'   => '2026-02-03',
					]
				)
			)['count']
		);
		self::assertSame( 1, self::body( $this->get( 'count', $form, [ 'to' => '2026-02-02T10:00:00Z' ] ) )['count'] );
	}

	public function test_search_runs_only_while_the_stored_rows_match_the_shared_fields(): void {
		$form = $this->geo();
		$body = self::body( $this->get( 'data', $form, [ 'search' => 'site 3' ] ) );
		self::assertSame( 1, $body['total'] );

		// Blocked now, still stored until the next sync: searching could match it.
		$this->share( $form, [ 'location', 'status' ] );
		self::assertError( $this->get( 'data', $form, [ 'search' => 'site 3' ] ), D::E_SEARCH_UNAVAILABLE, 409 );

		$this->clock->advance( 7200 );
		$this->sync( $form );
		self::assertSame( 0, self::body( $this->get( 'data', $form, [ 'search' => 'site 3' ] ) )['total'], 'After the purge' );
	}

	public function test_page_size_is_capped_and_paging_is_clamped(): void {
		$form = $this->grouped();
		$body = self::body(
			$this->get(
				'data',
				$form,
				[
					'per_page' => 5000,
					'page'     => -3,
				]
			)
		);
		self::assertSame( D::PER_PAGE_MAX, $body['per_page'] );
		self::assertSame( 1, $body['page'] );

		$body = self::body(
			$this->get(
				'data',
				$form,
				[
					'per_page' => 2,
					'page'     => 2,
				]
			)
		);
		self::assertSame( 2, $body['total_pages'] );
		self::assertCount( 1, $body['rows'] );
		self::assertSame( D::PER_PAGE_DEFAULT, self::body( $this->get( 'data', $form, [ 'per_page' => 'lots' ] ) )['per_page'] );
	}

	// ---- Count (Free: no aggregates) -------------------------------------------------------

	public function test_fr40_count_is_a_number_only(): void {
		$form = $this->geo();
		self::assertSame(
			[
				'form_id' => $form->id(),
				'count'   => 3,
			],
			self::body( $this->get( 'count', $form ) )
		);
		self::assertSame( 1, self::body( $this->get( 'count', $form, [ 'filters' => [ 'status' => 'dry' ] ] ) )['count'] );
		self::assertError( $this->get( 'count', $form, [ 'filters' => [ 'caretaker_phone' => 'x' ] ] ), D::E_FILTER_INVALID, 400 );
		$this->assertNoKoboRequest();
	}

	// ---- Geo -----------------------------------------------------------------------------------

	public function test_fr42_points_come_only_from_the_shared_geopoint_with_shared_popup_fields(): void {
		$form = $this->geo();
		$body = self::body( $this->get( 'geo', $form, [ 'fields' => 'site_name,status' ] ) );

		self::assertSame( 2, $body['total'], 'The third record has no location' );
		self::assertFalse( $body['truncated'] );
		self::assertSame(
			[
				'lat'    => 10.1,
				'lng'    => 20.1,
				'values' => [
					'site_name' => 'Synthetic Site 1',
					'status'    => 'working',
				],
			],
			$body['points'][0]
		);
		self::assertSame( [], self::body( $this->get( 'geo', $form ) )['points'][0]['values'], 'No popup fields unless asked for' );
		self::assertError( $this->get( 'geo', $form, [ 'fields' => 'caretaker_phone' ] ), D::E_FIELD_NOT_SHARED, 400 );
		self::assertError( $this->get( 'geo', $form, [ 'fields' => '_submission_time' ] ), D::E_FIELD_NOT_SHARED, 400 );
		$this->assertNoKoboRequest();
	}

	public function test_fr42_no_map_without_a_shared_geopoint(): void {
		$form = $this->geo( [ 'site_name', 'status' ] );
		self::assertError( $this->get( 'geo', $form ), D::E_GEO_UNAVAILABLE, 400 );
	}

	public function test_the_map_waits_for_a_sync_when_the_shared_geopoint_changed(): void {
		$form = $this->geo( [ 'site_name' ] );
		$this->share( $form, [ 'site_name', 'location' ] );
		self::assertError( $this->get( 'geo', $form ), D::E_GEO_PENDING, 409 );

		$this->clock->advance( 7200 );
		$this->sync( $form );
		self::assertSame( 2, self::body( $this->get( 'geo', $form ) )['total'] );
	}

	public function test_a_bounding_box_limits_the_points(): void {
		$form = $this->geo();
		foreach ( [ '1,2,3', 'a,b,c,d', '10,20,5,30', '-91,0,0,0', '0,10,1,5' ] as $bad ) {
			self::assertError( $this->get( 'geo', $form, [ 'bbox' => $bad ] ), D::E_BBOX_INVALID, 400 );
		}
		$body = self::body( $this->get( 'geo', $form, [ 'bbox' => '10.15,20.15,11,21' ] ) );
		self::assertSame( [ 10.2 ], array_column( $body['points'], 'lat' ) );
	}

	// ---- Cache ---------------------------------------------------------------------------------

	public function test_responses_are_cached_until_a_sync_changes_the_rows(): void {
		$form  = $this->grouped();
		$first = $this->get( 'count', $form );
		self::assertInstanceOf( \WP_REST_Response::class, $first );
		self::assertSame( 'miss', $first->get_headers()['X-Qonnect-Cache'] );
		$second = $this->get( 'count', $form );
		self::assertInstanceOf( \WP_REST_Response::class, $second );
		self::assertSame( 'hit', $second->get_headers()['X-Qonnect-Cache'] );
		self::assertCount( 1, $this->reader->calls, 'The hit read nothing' );

		// Kobo has a new record; the next sync bumps the form's cache version.
		$records   = F::records( F::GROUPED );
		$records[] = self::groupedRecord( 200004, '2026-02-05T09:00:00' );
		$this->serveRecords( F::GROUPED, $records );
		$this->clock->advance( 7200 );
		$this->sync( $form );

		$third = $this->get( 'count', $form );
		self::assertInstanceOf( \WP_REST_Response::class, $third );
		self::assertSame( 'miss', $third->get_headers()['X-Qonnect-Cache'] );
		self::assertSame( 4, self::body( $third )['count'] );
	}

	public function test_fr13_a_policy_change_is_never_served_from_the_cache(): void {
		$form = $this->grouped();
		self::assertContains( 'monthly_income', self::body( $this->get( 'data', $form ) )['fields'] );

		$policies = new FieldPolicies( $this->policyRows, new Transaction( $this->wpdb ), new CacheVersion( $this->wpdb ) );
		$policies->save( $form, [ 'monthly_income' => 'blocked' ], [] );

		self::assertSame( [], $this->transientKeysFor( $form ), 'Saving policies cleared the cached responses' );
		$response = $this->get( 'data', $form );
		self::assertInstanceOf( \WP_REST_Response::class, $response );
		self::assertSame( 'miss', $response->get_headers()['X-Qonnect-Cache'] );
		self::assertNotContains( 'monthly_income', self::body( $response )['fields'] );
	}

	public function test_the_cache_key_includes_the_shared_fields(): void {
		$form = $this->grouped();
		self::body( $this->get( 'count', $form ) );
		// A policy row changed without going through FieldPolicies::save().
		$this->share( $form, [ 'household/size' ] );
		$response = $this->get( 'count', $form );
		self::assertInstanceOf( \WP_REST_Response::class, $response );
		self::assertSame( 'miss', $response->get_headers()['X-Qonnect-Cache'] );
	}

	/**
	 * @return string[]
	 */
	private function transientKeysFor( Form $form ): array {
		return array_values( array_filter( $this->transientKeys( $this->wpdb ), static fn( string $k ): bool => 0 === strpos( $k, CacheVersion::transientPrefix( $form->id() ) ) ) );
	}

	// ---- Rate limit ------------------------------------------------------------------------------

	public function test_sec07_sixty_requests_a_minute_per_client(): void {
		$form = $this->grouped();
		for ( $i = 0; $i < RateLimiter::LIMIT; $i++ ) {
			self::body( $this->get( 'count', $form ) );
		}
		$error = self::assertError( $this->get( 'data', $form ), D::E_TOO_MANY_REQUESTS, 429 );
		self::assertSame( RateLimiter::WINDOW, ( (array) $error->get_error_data() )['retry_after'] );

		$_SERVER['REMOTE_ADDR'] = '203.0.113.8';
		self::body( $this->get( 'count', $form ) );

		$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
		$this->clock->advance( RateLimiter::WINDOW );
		self::body( $this->get( 'count', $form ) );
	}

	public function test_sec07_administrators_are_not_rate_limited(): void {
		$form                               = $this->grouped();
		$this->caps[ Capabilities::MANAGE ] = true;
		for ( $i = 0; $i <= RateLimiter::LIMIT; $i++ ) {
			self::body( $this->get( 'count', $form ) );
		}
		self::assertSame( [], array_filter( array_keys( $this->transients ), static fn( string $k ): bool => 0 === strpos( $k, 'qonnect_rl_' ) ) );
	}

	public function test_sec07_the_client_ip_is_stored_only_as_a_hash(): void {
		self::body( $this->get( 'count', $this->grouped() ) );
		self::assertStringNotContainsString( '203.0.113.7', (string) json_encode( [ $this->transients, $this->wpdb->rows ] ) );
	}
}
