<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Sync;

use Qonnect\Kobo\Connections\Connection;
use Qonnect\Kobo\Kobo\Exceptions\TransportException;
use Qonnect\Kobo\Kobo\Http\HttpResponse;
use Qonnect\Kobo\Kobo\Http\HttpTransport;
use Qonnect\Kobo\Sync\Puller;
use Qonnect\Kobo\Sync\SyncFailed;
use Qonnect\Kobo\Tests\Support\FixtureForms as F;
use Qonnect\Kobo\Tests\Support\InProcessTransport;

/**
 * Puller against the mock Kobo server (FR-30, FR-31, NFR-05; T-P1, T-P7,
 * T-P8).
 */
final class PullerTest extends SyncTestCase {

	private function expectFailure( callable $run, string $reason ): SyncFailed {
		try {
			$run();
		} catch ( SyncFailed $e ) {
			self::assertSame( $reason, $e->reason() );
			return $e;
		}
		self::fail( 'Expected SyncFailed ' . $reason );
	}

	// ---- Paging and the cursor --------------------------------------------------------

	public function test_fr31_pages_through_every_record_with_start_and_limit(): void {
		$form = $this->register( self::SIMPLE, [ 'district', 'age' ] );

		$result = $this->puller()->run( $form );

		self::assertSame( 3, $result->pages, '1,200 records in pages of 500' );
		self::assertSame( 1200, $result->inserted );
		self::assertTrue( $result->complete );
		self::assertSame( 1200, $this->submissions->count( $form->id() ) );
		self::assertSame( [ '0', '500', '1000' ], array_column( $this->dataQueries(), 'start' ) );
		self::assertSame( [ '500' ], array_values( array_unique( array_column( $this->dataQueries(), 'limit' ) ) ) );
		self::assertSame( '{"_submission_time":1}', $this->dataQueries()[0]['sort'] );
		self::assertArrayNotHasKey( 'query', $this->dataQueries()[0], 'First sync: no cursor yet' );
		self::assertNotNull( $this->states->state( $form->id() )->lastSyncedAt() );
	}

	public function test_fr31_the_next_run_asks_only_for_records_from_the_cursor_on(): void {
		$form = $this->register( F::GROUPED, [ 'household/size' ] );
		$this->puller()->run( $form );
		$this->http->requests = [];

		$result = $this->puller()->run( $form );

		self::assertSame( '{"_submission_time":{"$gte":"2026-02-04T08:15:00"}}', $this->dataQueries()[0]['query'] );
		self::assertSame( 1, $result->fetched, 'Only the cursor second is read again' );
		self::assertSame( 1, $result->unchanged );
		self::assertSame( 0, $result->inserted );
	}

	public function test_ty2_the_budget_stops_a_run_and_the_next_one_continues(): void {
		$form = $this->register( self::SIMPLE, [ 'district' ] );

		$first = $this->puller()->run( $form, 2 );
		self::assertFalse( $first->complete );
		self::assertSame( 1000, $this->submissions->count( $form->id() ) );
		self::assertNull( $this->states->state( $form->id() )->lastSyncedAt(), 'Not finished yet' );

		$second = $this->puller()->run( $form );
		self::assertTrue( $second->complete );
		self::assertSame( 200, $second->inserted );
		self::assertSame( 1, $second->unchanged, 'The record at the cursor is read again and skipped' );
		self::assertSame( 1200, $this->submissions->count( $form->id() ) );
	}

	public function test_nfr05_records_sharing_a_second_across_a_run_boundary_are_not_missed(): void {
		// Three records in the same second; the first run stops after one page
		// of two, in the middle of that second.
		$this->serveRecords(
			F::GROUPED,
			[
				self::groupedRecord( 1, '2026-02-02T10:00:00' ),
				self::groupedRecord( 2, '2026-02-02T10:00:05' ),
				self::groupedRecord( 3, '2026-02-02T10:00:05' ),
				self::groupedRecord( 4, '2026-02-02T10:00:05' ),
				self::groupedRecord( 5, '2026-02-02T10:00:09' ),
			]
		);
		$form = $this->register( F::GROUPED, [ 'household/size' ] );

		$first = $this->puller( 2 )->run( $form, 1 );
		self::assertSame( 2, $first->inserted );
		self::assertSame( '2026-02-02T10:00:05', $first->cursor );

		$second = $this->puller( 2 )->run( $form );

		self::assertTrue( $second->complete );
		self::assertSame( 3, $second->inserted, 'Records 3 and 4 share the cursor second; $gt would have skipped them' );
		self::assertSame( 1, $second->unchanged, 'Record 2 is read again and de-duplicated by _uuid' );
		$ids = array_column( $this->rows( $form ), 'kobo_id' );
		sort( $ids );
		self::assertSame( [ 1, 2, 3, 4, 5 ], $ids );
	}

	// ---- Privacy -------------------------------------------------------------------------

	public function test_tp1_blocked_fields_are_never_stored(): void {
		$form = $this->register( F::GEO, [ 'status' ] );

		$this->puller()->run( $form );

		$stored = $this->storedText();
		foreach ( [ 'Synthetic Site', '+000 000', 'point-1.jpg', '10.1 20.1', 'download_url', 'rootUuid', 'submitted_via_web', 'vSynthGeo' ] as $secret ) {
			self::assertStringNotContainsString( $secret, $stored, $secret . ' is not shared and must not be stored' );
		}
		foreach ( $this->rows( $form ) as $row ) {
			self::assertSame( [ 'status' ], array_keys( (array) json_decode( $row['data_json'], true ) ) );
			self::assertNull( $row['lat'], 'The geopoint is blocked: no coordinates, whatever _geolocation says' );
		}
		self::assertCount( 3, $this->rows( $form ) );
	}

	public function test_tp1_requests_full_paths_of_shared_fields_only(): void {
		$form = $this->register( F::GEO, [ 'status', 'location' ] );

		$this->puller()->run( $form );

		self::assertSame( '["_id","_uuid","_submission_time","_validation_status","location","status"]', $this->dataQueries()[0]['fields'] );
	}

	public function test_tp1_a_repeat_question_is_requested_through_its_repeat_container(): void {
		$form = $this->register( F::GROUPED, [ 'household/members/member_age' ] );

		$this->puller()->run( $form );

		self::assertSame( [ '_id', '_uuid', '_submission_time', '_validation_status', 'household', 'household/members' ], json_decode( $this->dataQueries()[0]['fields'], true ), 'Not the whole record, and not the question path (which returns nothing)' );
		$first = json_decode( $this->rows( $form )[0]['data_json'], true );
		self::assertSame(
			[
				'household/members' => [
					[ 'household/members/member_age' => '41' ],
					[ 'household/members/member_age' => '12' ],
				],
			],
			$first,
			'The container comes back whole; only the shared question is kept'
		);
		self::assertStringNotContainsString( 'member_sex', (string) json_encode( $this->wpdb->rows[ self::SUBMISSIONS ] ), 'member_sex is in the same repeat but not shared' );
	}

	public function test_tp7_a_field_blocked_after_a_sync_is_purged_at_the_next_one(): void {
		$form = $this->register( F::GEO, [ 'status', 'site_name' ] );
		$this->puller()->run( $form );
		self::assertStringContainsString( 'Synthetic Site 1', $this->storedText() );

		$this->share( $form, [ 'status' ] );
		$result = $this->puller()->run( $form );

		self::assertSame( 3, $result->purged );
		self::assertStringNotContainsString( 'Synthetic Site', $this->storedText() );
	}

	public function test_a_newly_shared_field_is_backfilled(): void {
		$form = $this->register( F::GEO, [ 'status' ] );
		$this->puller()->run( $form );

		$this->share( $form, [ 'status', 'site_name' ] );
		$this->http->requests = [];
		$result               = $this->puller()->run( $form );

		self::assertArrayNotHasKey( 'query', $this->dataQueries()[0], 'Read from the first record again' );
		self::assertSame( 3, $result->updated );
		self::assertStringContainsString( 'Synthetic Site 1', $this->storedText() );
	}

	public function test_orphaned_policies_never_bring_their_field_back(): void {
		$form = $this->register( F::GROUPED, [ 'household/size' ] );
		$this->policyRows->set( $form->id(), [ 'old_question' => 'allowed' ] );
		$this->policyRows->orphanMissing( $form->id(), array_map( static fn( $f ): string => $f->path(), $form->fields() ) );
		$this->serveRecords( F::GROUPED, [ self::groupedRecord( 1, '2026-02-02T10:00:00' ) + [ 'old_question' => 'Synthetic orphan answer' ] ] );

		$this->puller()->run( $form );

		self::assertStringNotContainsString( 'Synthetic orphan answer', $this->storedText() );
	}

	// ---- Errors ---------------------------------------------------------------------------

	public function test_401_marks_the_connection_needs_reauth(): void {
		$form                     = $this->register( F::GROUPED, [] );
		$this->http->extraHeaders = [ 'X-Mock-Error' => '401' ];

		$failure = $this->expectFailure( fn() => $this->puller()->run( $form ), SyncFailed::REASON_AUTH );

		self::assertTrue( $failure->needsReauth() );
		self::assertSame( 401, $failure->httpStatus() );
		self::assertSame( Connection::STATUS_NEEDS_REAUTH, $this->connections->find( $this->connectionId )->status() );
		self::assertSame( [], $this->rows( $form ) );
	}

	public function test_http_0_is_unreachable_not_a_token_problem(): void {
		$form    = $this->register( F::GROUPED, [] );
		$offline = new class() implements HttpTransport {
			public function get( string $url, array $headers, int $timeout ): HttpResponse {
				throw new TransportException( 'Could not connect.', false, 0 );
			}
		};

		$failure = $this->expectFailure( fn() => $this->puller( Puller::PAGE_SIZE, $offline )->run( $form ), SyncFailed::REASON_UNREACHABLE );

		self::assertFalse( $failure->needsReauth() );
		self::assertNull( $failure->httpStatus() );
		self::assertSame( Connection::STATUS_ACTIVE, $this->connections->find( $this->connectionId )->status() );
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: int|null}>
	 */
	public function errorModes(): array {
		return [
			'timeout'      => [ 'timeout', SyncFailed::REASON_TIMEOUT, null ],
			'server error' => [ '500', SyncFailed::REASON_SERVER_ERROR, 500 ],
			'bad gateway'  => [ '502', SyncFailed::REASON_SERVER_ERROR, 502 ],
			'not found'    => [ '404', SyncFailed::REASON_NOT_FOUND, 404 ],
			'forbidden'    => [ '403', SyncFailed::REASON_AUTH, 403 ],
			'not json'     => [ 'html', SyncFailed::REASON_BAD_RESPONSE, null ],
			'redirect'     => [ 'redirect', SyncFailed::REASON_BAD_RESPONSE, 301 ],
		];
	}

	/**
	 * @dataProvider errorModes
	 */
	public function test_kobo_errors_are_typed( string $mode, string $reason, ?int $status ): void {
		$form                     = $this->register( F::GROUPED, [] );
		$this->http->extraHeaders = [ 'X-Mock-Error' => $mode ];

		$failure = $this->expectFailure( fn() => $this->puller()->run( $form ), $reason );

		self::assertSame( $status, $failure->httpStatus() );
	}

	public function test_rate_limit_says_when_to_retry(): void {
		$form                     = $this->register( F::GROUPED, [] );
		$this->http->extraHeaders = [
			'X-Mock-Error'       => '429',
			'X-Mock-Retry-After' => '120',
		];

		$failure = $this->expectFailure( fn() => $this->puller()->run( $form ), SyncFailed::REASON_RATE_LIMITED );

		self::assertSame( 120, $failure->retryAfter() );
	}

	public function test_a_failure_keeps_the_pages_stored_before_it(): void {
		$form  = $this->register( self::SIMPLE, [ 'district' ] );
		$inner = $this->http;
		$flaky = new class( $inner ) implements HttpTransport {
			private InProcessTransport $inner;
			private int $data = 0;
			public function __construct( InProcessTransport $inner ) {
				$this->inner = $inner;
			}
			public function get( string $url, array $headers, int $timeout ): HttpResponse {
				if ( false !== strpos( $url, '/data/' ) && 2 === ++$this->data ) {
					return new HttpResponse( 503, [], '{"detail":"Synthetic outage"}' );
				}
				return $this->inner->get( $url, $headers, $timeout );
			}
		};

		$failure = $this->expectFailure( fn() => $this->puller( Puller::PAGE_SIZE, $flaky )->run( $form ), SyncFailed::REASON_SERVER_ERROR );

		self::assertSame( 500, $failure->partial()->inserted );
		self::assertSame( 500, $this->submissions->count( $form->id() ) );
		self::assertNotNull( $this->states->state( $form->id() )->cursor(), 'The first page moved the cursor' );

		$resumed = $this->puller()->run( $form );
		self::assertSame( 700, $resumed->inserted );
		self::assertSame( 1200, $this->submissions->count( $form->id() ) );
	}

	public function test_tp8_logs_after_a_failed_sync_hold_no_answers_or_token(): void {
		$form = $this->register( F::GEO, [ 'status', 'site_name', 'caretaker_phone' ] );
		$this->puller()->run( $form );
		$this->http->extraHeaders = [ 'X-Mock-Error' => '500' ];

		$this->expectFailure( fn() => $this->puller()->run( $form ), SyncFailed::REASON_SERVER_ERROR );

		$log = $this->log->text();
		self::assertStringContainsString( 'server_error', $log );
		foreach ( [ self::TOKEN, substr( self::TOKEN, 0, 8 ), 'Synthetic Site', '+000 000', 'working', 'point-1' ] as $secret ) {
			self::assertStringNotContainsString( $secret, $log, 'The log must not contain ' . $secret );
		}
	}

	public function test_sec13_a_blocked_saved_url_stops_the_run_before_any_request(): void {
		$id   = (int) $this->connections->create( 'Private', 'https://10.0.0.5', self::TOKEN, 'synthetic_user' )->id();
		$form = $this->forms->save( $id, F::GROUPED, F::GROUPED, 'Grouped', null, F::form( F::GROUPED )->schema(), 'v1' )[0];

		$this->expectFailure( fn() => $this->puller()->run( $form ), SyncFailed::REASON_BLOCKED_URL );

		self::assertSame( [], $this->http->requests );
	}

	public function test_a_form_without_its_connection_fails_cleanly(): void {
		$form = $this->register( F::GROUPED, [] );
		$this->connections->delete( $this->connectionId );

		$this->expectFailure( fn() => $this->puller()->run( $form ), SyncFailed::REASON_NO_CONNECTION );
	}

	public function test_an_unreadable_token_is_needs_reauth_without_calling_kobo(): void {
		$form = $this->register( F::GROUPED, [] );
		$this->wpdb->rows['wp_qonnect_connections'][ $this->connectionId ]['token_cipher'] = 'v1:not-a-real-ciphertext';

		$failure = $this->expectFailure( fn() => $this->puller()->run( $form ), SyncFailed::REASON_TOKEN_UNREADABLE );

		self::assertTrue( $failure->needsReauth() );
		self::assertSame( [], $this->http->requests );
	}
}
