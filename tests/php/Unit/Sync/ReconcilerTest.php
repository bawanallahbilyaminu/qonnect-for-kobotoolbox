<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Sync;

use Qonnect\Kobo\Forms\Form;
use Qonnect\Kobo\Kobo\Http\HttpResponse;
use Qonnect\Kobo\Kobo\Http\HttpTransport;
use Qonnect\Kobo\Support\CacheVersion;
use Qonnect\Kobo\Sync\RequestBudget;
use Qonnect\Kobo\Sync\SyncFailed;
use Qonnect\Kobo\Tests\Support\FixtureForms as F;
use Qonnect\Kobo\Tests\Support\InProcessTransport;

/**
 * The daily sweep (FR-35 and edits): submissions deleted in Kobo are
 * removed range by range, edited ones (new `_uuid`, same `_id`) are read
 * again, and nothing is deleted from a range no successful page covered.
 */
final class ReconcilerTest extends SyncTestCase {

	/**
	 * Records 1..4 in Kobo and stored.
	 */
	private function seeded(): Form {
		$this->koboKeeps( [ 1, 2, 3, 4 ] );
		$form = $this->register( F::GROUPED, [ 'household/size' ] );
		$this->puller()->run( $form );
		self::assertSame( [ 1, 2, 3, 4 ], $this->storedIds( $form ) );
		return $form;
	}

	/**
	 * Kobo now has only these records (sizes by id, default 3).
	 *
	 * @param int[]              $ids   Kobo ids still in Kobo.
	 * @param array<int, string> $sizes household/size by id.
	 * @param array<int, string> $uuids New _uuid by id (an edit).
	 */
	private function koboKeeps( array $ids, array $sizes = [], array $uuids = [] ): InProcessTransport {
		$records = [];
		foreach ( $ids as $id ) {
			$record = self::groupedRecord( $id, sprintf( '2026-02-02T%02d:00:00', 9 + $id ), $sizes[ $id ] ?? '3' );
			if ( isset( $uuids[ $id ] ) ) {
				$record['_uuid'] = $uuids[ $id ];
			}
			$records[] = $record;
		}
		return $this->serveRecords( F::GROUPED, $records );
	}

	public function test_ty5_fr35_removes_only_submissions_deleted_in_kobo(): void {
		$form = $this->seeded();
		$this->koboKeeps( [ 1, 3, 4 ] );

		$result = $this->reconciler()->run( $form, new RequestBudget( 10 ) );

		self::assertSame( 1, $result['deleted'] );
		self::assertTrue( $result['complete'] );
		self::assertSame( [ 1, 3, 4 ], $this->storedIds( $form ) );
		self::assertSame( $this->clock->now, $this->states->state( $form->id() )->reconciledAt() );
		self::assertNull( $this->states->state( $form->id() )->sweepAfterId() );
		self::assertGreaterThan( 1, $this->options[ CacheVersion::OPTION_PREFIX . $form->id() ] );
		self::assertCount( 3, $this->wpdb->rows[ self::VALUES ], 'Indexed values of the removed submission go too' );
	}

	public function test_an_edited_submission_is_found_by_its_new_uuid_and_read_again(): void {
		$form = $this->seeded();
		// Edited in Kobo: same _id and _submission_time, new _uuid and answer.
		$this->koboKeeps( [ 1, 2, 3, 4 ], [ 2 => '9' ], [ 2 => '6f0c2a1e-0000-4000-8000-0000000e0002' ] );

		$result = $this->reconciler()->run( $form, new RequestBudget( 10 ) );

		self::assertSame( 1, $result['edited'] );
		self::assertSame( 1, $result['refetched'] );
		self::assertSame( 0, $result['deleted'] );
		$row = array_values( array_filter( $this->rows( $form ), static fn( array $r ): bool => 2 === (int) $r['kobo_id'] ) )[0];
		self::assertSame( '6f0c2a1e-0000-4000-8000-0000000e0002', $row['uuid'] );
		self::assertSame( [ 'household/size' => '9' ], json_decode( $row['data_json'], true ) );
		self::assertCount( 4, $this->rows( $form ), 'Updated, not added' );
		$queries = $this->dataQueries();
		self::assertSame( '{"_id":{"$in":[2]}}', end( $queries )['query'], 'Read again by _id' );
	}

	public function test_the_listing_pages_by_id_with_system_fields_only(): void {
		$form = $this->seeded();

		$this->reconciler( 2 )->run( $form, new RequestBudget( 10 ) );

		$queries = array_slice( $this->dataQueries(), 1 );
		self::assertSame( '{"_id":{"$gt":0}}', $queries[0]['query'] );
		self::assertSame( '{"_id":{"$gt":2}}', $queries[1]['query'], 'Keyset paging: the next page starts after the last id seen' );
		self::assertSame( '["_id","_submission_time"]', $queries[0]['fields'] );
		self::assertSame( '{"_id":1}', $queries[0]['sort'] );
		self::assertSame( [ 1, 2, 3, 4 ], $this->storedIds( $form ), 'Nothing is gone, nothing is removed' );
	}

	public function test_a_sweep_cut_by_the_budget_deletes_only_in_ranges_it_listed_and_resumes(): void {
		$form = $this->seeded();
		$this->koboKeeps( [ 2, 4 ] );

		// One id per page, one request: only the range (0, 2] is listed.
		$first = $this->reconciler( 1 )->run( $form, new RequestBudget( 1 ) );

		self::assertFalse( $first['complete'] );
		self::assertSame( [ 2, 3, 4 ], $this->storedIds( $form ), '1 is in the listed range and gone; 3 is not listed yet, so it stays' );
		self::assertSame( 2, $this->states->state( $form->id() )->sweepAfterId() );
		self::assertNull( $this->states->state( $form->id() )->reconciledAt() );
		self::assertTrue( $this->reconciler()->isDue( $this->states->state( $form->id() ) ), 'An unfinished sweep is due again' );

		$this->http->requests = [];
		$second               = $this->reconciler( 1 )->run( $form, new RequestBudget( 10 ) );

		self::assertTrue( $second['complete'] );
		self::assertSame( '{"_id":{"$gt":2}}', $this->dataQueries()[0]['query'], 'It resumed after id 2' );
		self::assertSame( [ 2, 4 ], $this->storedIds( $form ) );
	}

	public function test_a_failed_page_deletes_nothing_from_its_range(): void {
		$form  = $this->seeded();
		$inner = $this->koboKeeps( [ 1, 2, 3 ] );
		$flaky = new class( $inner ) implements HttpTransport {
			private InProcessTransport $inner;
			private int $data = 0;
			public function __construct( InProcessTransport $inner ) {
				$this->inner = $inner;
			}
			public function get( string $url, array $headers, int $timeout ): HttpResponse {
				if ( false !== strpos( $url, '/data/' ) && 2 === ++$this->data ) {
					return new HttpResponse( 502, [], '{"detail":"Synthetic gateway body"}' );
				}
				return $this->inner->get( $url, $headers, $timeout );
			}
		};

		try {
			$this->reconciler( 1, $flaky )->run( $form, new RequestBudget( 10 ) );
			self::fail( 'Expected SyncFailed.' );
		} catch ( SyncFailed $e ) {
			self::assertSame( SyncFailed::REASON_SERVER_ERROR, $e->reason() );
		}
		self::assertSame( [ 1, 2, 3, 4 ], $this->storedIds( $form ), 'Id 4 is gone in Kobo, but no successful page covered it' );
		self::assertSame( 1, $this->states->state( $form->id() )->sweepAfterId(), 'It resumes after the last good page' );
		self::assertStringContainsString( 'resumes there', $this->log->text() );
	}

	public function test_an_empty_page_that_kobo_counts_as_not_empty_deletes_nothing(): void {
		$form  = $this->seeded();
		$inner = $this->koboKeeps( [] );
		$odd   = new class( $inner ) implements HttpTransport {
			private InProcessTransport $inner;
			public function __construct( InProcessTransport $inner ) {
				$this->inner = $inner;
			}
			public function get( string $url, array $headers, int $timeout ): HttpResponse {
				$response = $this->inner->get( $url, $headers, $timeout );
				if ( false === strpos( $url, '/data/' ) ) {
					return $response;
				}
				$json          = (array) json_decode( $response->body(), true );
				$json['count'] = 4;
				return new HttpResponse( $response->status(), [], (string) json_encode( $json ) );
			}
		};

		$result = $this->reconciler( 1000, $odd )->run( $form, new RequestBudget( 10 ) );

		self::assertFalse( $result['complete'] );
		self::assertSame( [ 1, 2, 3, 4 ], $this->storedIds( $form ) );
	}

	public function test_rows_above_the_last_listed_id_go_only_if_submitted_before_the_sweep(): void {
		$form = $this->seeded();
		$this->koboKeeps( [ 1, 2 ] );
		// Id 4 arrived (by the incremental pull) while the listing was being read.
		$this->wpdb->rows[ self::SUBMISSIONS ] = array_map(
			fn( array $row ): array => 4 === (int) $row['kobo_id'] ? [ 'submitted_at' => gmdate( 'Y-m-d H:i:s', $this->clock->now ) ] + $row : $row,
			$this->wpdb->rows[ self::SUBMISSIONS ]
		);

		$this->reconciler()->run( $form, new RequestBudget( 10 ) );

		self::assertSame( [ 1, 2, 4 ], $this->storedIds( $form ), '3 predates the sweep and is gone; 4 may simply be newer than the listing' );
	}

	public function test_other_forms_are_never_touched(): void {
		$form  = $this->seeded();
		$other = $this->register( F::GEO, [ 'status' ] );
		$this->puller()->run( $other );
		$before = $this->storedIds( $other );
		$this->koboKeeps( [] );

		$this->reconciler()->run( $form, new RequestBudget( 10 ) );

		self::assertSame( [], $this->storedIds( $form ), 'Every submission was deleted in Kobo' );
		self::assertSame( $before, $this->storedIds( $other ) );
	}

	public function test_due_once_a_day(): void {
		$form = $this->seeded();
		self::assertTrue( $this->reconciler()->isDue( $this->states->state( $form->id() ) ) );

		$this->reconciler()->run( $form, new RequestBudget( 10 ) );
		self::assertFalse( $this->reconciler()->isDue( $this->states->state( $form->id() ) ) );

		$this->clock->advance( 86400 );
		self::assertTrue( $this->reconciler()->isDue( $this->states->state( $form->id() ) ) );
	}
}
