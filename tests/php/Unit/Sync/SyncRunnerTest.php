<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Sync;

use Brain\Monkey\Actions;
use Qonnect\Kobo\Forms\Form;
use Qonnect\Kobo\Kobo\Http\HttpResponse;
use Qonnect\Kobo\Kobo\Http\HttpTransport;
use Qonnect\Kobo\Sync\SyncFailed;
use Qonnect\Kobo\Sync\SyncRunner;
use Qonnect\Kobo\Sync\SyncState;
use Qonnect\Kobo\Tests\Support\FixtureForms as F;

/**
 * A connection's run (FR-30, FR-34–FR-37): due forms, a fair
 * share of the connection's budget each, the lock, skips, backoff, the
 * FR-36 stop, the 24-hour re-fetch and the sweep.
 */
final class SyncRunnerTest extends SyncTestCase {

	private function form(): Form {
		return $this->register( F::GROUPED, [ 'household/size' ] );
	}

	private function state( Form $form ): SyncState {
		$state = $this->states->state( $form->id() );
		self::assertNotNull( $state );
		return $state;
	}

	/**
	 * Runs the connection's scheduled event.
	 *
	 * @return array<int, string>
	 */
	private function tick( ?HttpTransport $http = null, int $budget = 60 ): array {
		return $this->runner( $http, $budget )->scheduled( (string) $this->connectionId );
	}

	// ---- Runs and skips --------------------------------------------------------------------

	public function test_a_run_pulls_rereads_sweeps_and_schedules_the_form_by_its_interval(): void {
		$form = $this->form();

		self::assertSame( [ $form->id() => SyncRunner::SYNCED ], $this->tick() );

		self::assertCount( 3, $this->rows( $form ) );
		$queries = $this->dataQueries();
		self::assertArrayNotHasKey( 'query', $queries[0], 'Incremental pull (first sync)' );
		self::assertSame( '{"_submission_time":{"$gte":"2026-10-30T12:00:00"}}', $queries[1]['query'], 'Then the last 24 hours again' );
		self::assertSame( '{"_id":{"$gt":0}}', $queries[2]['query'], 'Then the sweep' );
		$state = $this->state( $form );
		self::assertNull( $state->lockUntil() );
		self::assertSame( 0, $state->failureCount() );
		self::assertSame( $this->clock->now + 3600, $state->nextSyncAt(), 'Due again after its own interval (hourly)' );

		self::assertSame( [ $form->id() => SyncRunner::SKIP_NOT_DUE ], $this->tick() );
		$this->clock->advance( 3601 );
		self::assertSame( [ $form->id() => SyncRunner::SYNCED ], $this->tick() );
	}

	public function test_a_needs_reauth_connection_is_skipped_until_fixed(): void {
		$form = $this->form();
		$this->connections->markNeedsReauth( $this->connectionId );

		self::assertSame( [], $this->tick() );
		self::assertSame( [], $this->http->requests );
		self::assertSame( SyncRunner::SKIP_NEEDS_REAUTH, $this->runner()->manual( $form->id() ), 'Even by hand: there is no usable token' );

		$this->connections->replaceCredentials( $this->connectionId, self::SERVER, self::TOKEN, 'synthetic_user' );
		self::assertSame( [ $form->id() => SyncRunner::SYNCED ], $this->tick() );
	}

	public function test_runs_of_the_same_form_never_overlap(): void {
		$form = $this->form();
		$this->states->acquireLock( $form->id(), 'a-running-run', $this->clock->now, SyncRunner::LOCK_TTL );

		self::assertSame( [ $form->id() => SyncRunner::SKIP_LOCKED ], $this->tick() );
		self::assertSame( SyncRunner::SKIP_LOCKED, $this->runner()->manual( $form->id() ) );
		self::assertSame( [], $this->http->requests );
		self::assertNotNull( $this->state( $form )->lockUntil(), "The other run's lock is left alone" );
	}

	public function test_a_lock_left_by_a_dead_run_expires(): void {
		$form = $this->form();
		$this->states->acquireLock( $form->id(), 'a-dead-run', $this->clock->now, SyncRunner::LOCK_TTL );

		$this->clock->advance( SyncRunner::LOCK_TTL + 1 );

		self::assertSame( [ $form->id() => SyncRunner::SYNCED ], $this->tick() );
	}

	public function test_the_lock_is_released_after_a_failure_and_an_unexpected_error(): void {
		$form                     = $this->form();
		$this->http->extraHeaders = [ 'X-Mock-Error' => '500' ];
		$this->tick();
		self::assertNull( $this->state( $form )->lockUntil() );

		$broken = new class() implements HttpTransport {
			public function get( string $url, array $headers, int $timeout ): HttpResponse {
				throw new \RuntimeException( 'Synthetic bug with an answer: Synthetic Head One' );
			}
		};
		$this->clock->advance( 86400 );
		self::assertSame( [ $form->id() => SyncRunner::FAILED ], $this->tick( $broken ) );
		$state = $this->state( $form );
		self::assertNull( $state->lockUntil() );
		self::assertSame( SyncFailed::REASON_INTERNAL, $state->lastError()['reason'] );
		self::assertStringContainsString( 'RuntimeException', $this->log->text() );
		self::assertStringNotContainsString( 'Synthetic Head One', $this->log->text(), 'Only the class is logged' );
	}

	// ---- Failures, backoff and FR-36 -------------------------------------------------------

	public function test_ty4_fr36_failures_back_off_then_stop_and_a_manual_run_resumes(): void {
		$form                     = $this->form();
		$this->http->extraHeaders = [ 'X-Mock-Error' => '500' ];
		$start                    = $this->clock->now;

		self::assertSame( [ $form->id() => SyncRunner::FAILED ], $this->tick() );
		self::assertSame( 1, $this->state( $form )->failureCount() );
		self::assertSame( $start + 300, $this->state( $form )->nextSyncAt(), '5 minutes after the first failure' );
		self::assertSame( [ $form->id() => SyncRunner::SKIP_BACKOFF ], $this->tick() );

		$this->clock->advance( 301 );
		self::assertSame( [ $form->id() => SyncRunner::FAILED ], $this->tick() );
		self::assertSame( 2, $this->state( $form )->failureCount() );
		self::assertSame( $this->clock->now + 1200, $this->state( $form )->nextSyncAt(), '20 minutes after the second' );

		Actions\expectDone( 'qonnect_sync_failed' )->once();
		$this->clock->advance( 1201 );
		self::assertSame( [ $form->id() => SyncRunner::FAILED ], $this->tick() );
		self::assertSame( SyncState::STATUS_ERROR, $this->state( $form )->status() );

		$this->clock->advance( 86400 );
		self::assertSame( [ $form->id() => SyncRunner::SKIP_STOPPED ], $this->tick(), 'Stopped until someone runs it by hand' );

		$this->http->extraHeaders = [];
		self::assertSame( SyncRunner::SYNCED, $this->runner()->manual( $form->id() ) );
		$state = $this->state( $form );
		self::assertSame( SyncState::STATUS_IDLE, $state->status() );
		self::assertSame( 0, $state->failureCount() );
		self::assertNull( $state->lastError() );
		$this->clock->advance( 3601 );
		self::assertSame( [ $form->id() => SyncRunner::SYNCED ], $this->tick(), 'Scheduled runs resume' );
	}

	public function test_ty3_a_rate_limit_backs_off_without_counting_and_ends_the_connections_run(): void {
		$first                    = $this->form();
		$second                   = $this->register( F::GEO, [ 'status' ] );
		$this->http->extraHeaders = [
			'X-Mock-Error'       => '429',
			'X-Mock-Retry-After' => '900',
		];

		for ( $i = 0; $i < 4; $i++ ) {
			$outcomes = $this->tick();
			self::assertSame( [ $first->id() => SyncRunner::FAILED ], $outcomes, 'The second form is not tried: same server, same limit' );
			self::assertSame( $this->clock->now + 900, $this->state( $first )->nextSyncAt() );
			$this->clock->advance( 901 );
		}

		self::assertSame( 0, $this->state( $first )->failureCount() );
		self::assertSame( SyncState::STATUS_IDLE, $this->state( $first )->status() );
		self::assertSame( 'rate_limited', $this->state( $first )->lastError()['reason'] );
		self::assertNull( $this->state( $second )->lastError() );
	}

	public function test_the_last_error_is_a_typed_reason_never_a_response_body(): void {
		$form    = $this->form();
		$leaking = new class() implements HttpTransport {
			public function get( string $url, array $headers, int $timeout ): HttpResponse {
				return new HttpResponse( 503, [], '{"detail":"Synthetic secret body","household/head_name":"Synthetic Head One"}' );
			}
		};

		$this->tick( $leaking );

		self::assertSame(
			[
				'reason'      => 'server_error',
				'http_status' => 503,
				'retry_after' => null,
				'at'          => '2026-10-31 12:00:00',
			],
			$this->state( $form )->lastError()
		);
		foreach ( [ 'Synthetic secret body', 'Synthetic Head One' ] as $secret ) {
			self::assertStringNotContainsString( $secret, $this->storedText() );
			self::assertStringNotContainsString( $secret, (string) json_encode( $this->wpdb->rows['wp_qonnect_forms'] ) );
			self::assertStringNotContainsString( $secret, $this->log->text() );
		}
	}

	public function test_a_rejected_token_marks_the_connection_and_later_runs_skip(): void {
		$this->form();
		$this->http->extraHeaders = [ 'X-Mock-Error' => '401' ];

		$this->tick();
		$this->clock->advance( 3600 );

		self::assertSame( [], $this->tick() );
	}

	public function test_a_missing_form_or_connection_runs_nothing(): void {
		self::assertSame( SyncRunner::SKIP_NO_FORM, $this->runner()->manual( 999 ) );
		self::assertSame( [], $this->runner()->scheduled( 999 ) );

		$form = $this->form();
		$this->connections->delete( $this->connectionId );
		self::assertSame( SyncRunner::SKIP_NO_CONNECTION, $this->runner()->manual( $form->id() ) );
	}

	// ---- FR-37: one budget per connection, shared fairly ------------------------------------

	public function test_fr37_a_busy_form_cannot_starve_the_others(): void {
		$busy  = $this->register( self::SIMPLE, [ 'district' ] );
		$small = $this->form();

		$outcomes = $this->tick( null, 2 );

		self::assertSame( SyncRunner::SYNCED, $outcomes[ $busy->id() ] );
		self::assertSame( SyncRunner::SYNCED, $outcomes[ $small->id() ] );
		self::assertCount( 500, $this->rows( $busy ), 'One request each: the busy form gets one page' );
		self::assertCount( 3, $this->rows( $small ), 'and the small form is fully synced' );
		self::assertCount( 2, $this->dataQueries(), 'The connection used exactly its budget' );
		self::assertSame( $this->clock->now, $this->state( $busy )->nextSyncAt(), 'The busy form is due again at once' );
	}

	public function test_fr37_what_one_form_leaves_goes_to_forms_with_more_to_read(): void {
		$busy  = $this->register( self::SIMPLE, [ 'district' ] );
		$small = $this->form();
		// The small form needs its pull and the 24-hour re-read: 2 of its 2; the
		// busy form needs 3 pages. With 5, the busy form gets the odd one over.
		$this->states->markReconciled( $small->id(), $this->clock->now );

		$this->tick( null, 5 );

		self::assertCount( 1200, $this->rows( $busy ) );
		self::assertCount( 3, $this->rows( $small ) );
		self::assertCount( 5, $this->dataQueries() );
	}

	public function test_fr37_forms_of_another_connection_are_not_part_of_the_run(): void {
		$mine       = $this->form();
		$other      = (int) $this->connections->create( 'Other', self::SERVER, self::TOKEN, 'synthetic_user' )->id();
		[ $theirs ] = $this->forms->save( $other, F::GEO, F::GEO, 'Geo', null, F::form( F::GEO )->schema(), 'v1' );

		$outcomes = $this->tick();

		self::assertSame( [ $mine->id() ], array_keys( $outcomes ) );
		self::assertSame( [], $this->rows( $theirs ) );
	}

	// ---- Recent window and sweep -----------------------------------------------------------

	public function test_the_recent_window_picks_up_an_edit_of_a_recent_record(): void {
		$this->serveRecords(
			F::GROUPED,
			[
				self::groupedRecord( 1, '2026-10-31T07:00:00', '3' ),
				self::groupedRecord( 2, '2026-10-31T09:00:00', '4' ),
			]
		);
		$form = $this->form();
		$this->tick();

		// Kobo: an edit keeps _submission_time and _id, changes _uuid.
		$edited          = self::groupedRecord( 1, '2026-10-31T07:00:00', '5' );
		$edited['_uuid'] = '6f0c2a1e-0000-4000-8000-0000000e0001';
		$this->serveRecords( F::GROUPED, [ $edited, self::groupedRecord( 2, '2026-10-31T09:00:00', '4' ) ] );
		$this->clock->advance( 3601 );
		$this->tick();

		$rows = $this->rows( $form );
		self::assertCount( 2, $rows, 'Matched by _id: not stored twice' );
		self::assertSame( '6f0c2a1e-0000-4000-8000-0000000e0001', $rows[0]['uuid'] );
		self::assertSame( [ 'household/size' => '5' ], json_decode( $rows[0]['data_json'], true ), 'The incremental pull ($gte 09:00) cannot see record 1; the 24-hour re-read does' );
	}

	public function test_an_edit_of_an_older_record_is_caught_by_the_next_daily_sweep(): void {
		$this->serveRecords( F::GROUPED, [ self::groupedRecord( 1, '2026-02-01T07:00:00', '3' ), self::groupedRecord( 2, '2026-02-01T08:00:00', '4' ) ] );
		$form = $this->form();
		$this->tick();

		$edited          = self::groupedRecord( 1, '2026-02-01T07:00:00', '8' );
		$edited['_uuid'] = '6f0c2a1e-0000-4000-8000-0000000e0001';
		$this->serveRecords( F::GROUPED, [ $edited, self::groupedRecord( 2, '2026-02-01T08:00:00', '4' ) ] );
		$this->clock->advance( 3601 );
		$this->tick();
		self::assertSame( [ 'household/size' => '3' ], json_decode( $this->rows( $form )[0]['data_json'], true ), 'Too old for the 24-hour window; the sweep is not due yet' );

		$this->clock->advance( 86400 );
		$this->tick();
		self::assertSame( [ 'household/size' => '8' ], json_decode( $this->rows( $form )[0]['data_json'], true ), 'The sweep saw the new _uuid and read it again' );
	}

	public function test_fr35_a_run_removes_what_was_deleted_in_kobo_once_a_day(): void {
		$this->serveRecords( F::GROUPED, [ self::groupedRecord( 1, '2026-02-01T07:00:00' ), self::groupedRecord( 2, '2026-02-01T08:00:00' ) ] );
		$form = $this->form();
		$this->tick();
		self::assertSame( [ 1, 2 ], $this->storedIds( $form ) );

		$this->serveRecords( F::GROUPED, [ self::groupedRecord( 2, '2026-02-01T08:00:00' ) ] );
		$this->clock->advance( 3601 );
		$this->tick();
		self::assertSame( [ 1, 2 ], $this->storedIds( $form ), 'The sweep runs once a day' );

		$this->clock->advance( 86400 );
		$this->tick();
		self::assertSame( [ 2 ], $this->storedIds( $form ) );
	}

	public function test_backoff_grows_and_is_capped(): void {
		self::assertSame( 300, SyncRunner::backoff( 1 ) );
		self::assertSame( 1200, SyncRunner::backoff( 2 ) );
		self::assertSame( 4800, SyncRunner::backoff( 3 ) );
		self::assertSame( SyncRunner::BACKOFF_MAX, SyncRunner::backoff( 10 ) );
	}
}
