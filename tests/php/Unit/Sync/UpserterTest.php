<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Sync;

use Qonnect\Kobo\Kobo\Dto\Submission;
use Qonnect\Kobo\Kobo\Exceptions\InvalidResponseException;
use Qonnect\Kobo\Privacy\Allowlist;
use Qonnect\Kobo\Store\SubmissionNotSaved;
use Qonnect\Kobo\Support\CacheVersion;
use Qonnect\Kobo\Tests\Support\FixtureForms as F;

/**
 * Upserter: insert new, update changed, skip unchanged by `_uuid` (then
 * `_id`), one transaction per batch, high-water mark per form (NFR-05,
 * FR-32).
 */
final class UpserterTest extends SyncTestCase {

	/**
	 * @param array<int, array<string, mixed>> $records
	 * @return Submission[]
	 */
	private static function batch( array $records ): array {
		return array_map( static fn( array $r ): Submission => Submission::fromArray( $r ), $records );
	}

	public function test_inserts_new_submissions_and_moves_the_high_water_mark(): void {
		$form    = $this->register( F::GROUPED, [ 'household/size' ] );
		$allowed = F::sharing( $form, [ 'household/size' ] );

		$result = $this->upserter->upsert( $form, $allowed, self::batch( F::records( F::GROUPED ) ), '2026-11-10 12:00:00' );

		self::assertSame(
			[
				'inserted'  => 3,
				'updated'   => 0,
				'unchanged' => 0,
				'cursor'    => '2026-02-04T08:15:00',
			],
			$result
		);
		self::assertCount( 3, $this->rows( $form ) );
		self::assertSame( '2026-02-04T08:15:00', $this->states->state( $form->id() )->cursor() );
	}

	public function test_ty1_nfr05_a_record_already_stored_is_skipped_not_duplicated(): void {
		$form    = $this->register( F::GROUPED, [ 'household/size' ] );
		$allowed = F::sharing( $form, [ 'household/size' ] );
		$this->upserter->upsert( $form, $allowed, self::batch( F::records( F::GROUPED ) ), '2026-11-10 12:00:00' );
		$before = $this->wpdb->rows;

		$again = $this->upserter->upsert( $form, $allowed, self::batch( F::records( F::GROUPED ) ), '2026-11-10 13:00:00' );

		self::assertSame( 3, $again['unchanged'] );
		self::assertSame( 0, $again['inserted'] + $again['updated'] );
		self::assertSame( $before[ self::SUBMISSIONS ], $this->wpdb->rows[ self::SUBMISSIONS ], 'Unchanged rows are not rewritten (synced_at too)' );
	}

	public function test_a_changed_submission_is_updated_in_place(): void {
		$form    = $this->register( F::GROUPED, [ 'household/size' ] );
		$allowed = F::sharing( $form, [ 'household/size' ] );
		$this->upserter->upsert( $form, $allowed, self::batch( [ self::groupedRecord( 1, '2026-02-02T10:00:00', '3' ) ] ), '2026-11-10 12:00:00' );

		$result = $this->upserter->upsert( $form, $allowed, self::batch( [ self::groupedRecord( 1, '2026-02-02T10:00:00', '5' ) ] ), '2026-11-10 13:00:00' );

		self::assertSame( 1, $result['updated'] );
		$rows = $this->rows( $form );
		self::assertCount( 1, $rows );
		self::assertSame( [ 'household/size' => '5' ], json_decode( $rows[0]['data_json'], true ) );
		self::assertSame( '2026-11-10 13:00:00', $rows[0]['synced_at'] );
		self::assertSame( [ '5' ], array_column( array_values( $this->wpdb->rows[ self::VALUES ] ), 'value_text' ), 'Indexed values are replaced, not added' );
	}

	public function test_validation_status_change_is_an_update(): void {
		$form   = $this->register( F::GROUPED, [] );
		$record = self::groupedRecord( 1, '2026-02-02T10:00:00' );
		$this->upserter->upsert( $form, Allowlist::none(), self::batch( [ $record ] ), '2026-11-10 12:00:00' );
		$record['_validation_status'] = [
			'uid'     => 'validation_status_approved',
			'by_whom' => 'synthetic_validator',
		];

		$result = $this->upserter->upsert( $form, Allowlist::none(), self::batch( [ $record ] ), '2026-11-10 13:00:00' );

		self::assertSame( 1, $result['updated'] );
		self::assertSame( 'validation_status_approved', $this->rows( $form )[0]['validation_status'] );
		self::assertStringNotContainsString( 'synthetic_validator', $this->storedText() );
	}

	public function test_an_edit_that_changes_the_uuid_updates_the_row_with_the_same_kobo_id(): void {
		$form    = $this->register( F::GROUPED, [ 'household/size' ] );
		$allowed = F::sharing( $form, [ 'household/size' ] );
		$this->upserter->upsert( $form, $allowed, self::batch( [ self::groupedRecord( 1, '2026-02-02T10:00:00', '3' ) ] ), '2026-11-10 12:00:00' );
		$edited          = self::groupedRecord( 1, '2026-02-02T10:00:00', '4' );
		$edited['_uuid'] = '6f0c2a1e-0000-4000-8000-0000000e0001';

		$result = $this->upserter->upsert( $form, $allowed, self::batch( [ $edited ] ), '2026-11-10 13:00:00' );

		self::assertSame( 1, $result['updated'] );
		$rows = $this->rows( $form );
		self::assertCount( 1, $rows, 'Not stored twice' );
		self::assertSame( '6f0c2a1e-0000-4000-8000-0000000e0001', $rows[0]['uuid'] );
	}

	public function test_a_record_repeated_within_one_page_is_stored_once(): void {
		$form    = $this->register( F::GROUPED, [ 'household/size' ] );
		$allowed = F::sharing( $form, [ 'household/size' ] );
		$record  = self::groupedRecord( 1, '2026-02-02T10:00:00' );

		$result = $this->upserter->upsert( $form, $allowed, self::batch( [ $record, $record ] ), '2026-11-10 12:00:00' );

		self::assertSame( 1, $result['inserted'] );
		self::assertSame( 1, $result['unchanged'] );
		self::assertCount( 1, $this->rows( $form ) );
	}

	public function test_one_transaction_per_batch(): void {
		$form                     = $this->register( F::GROUPED, [ 'household/size' ] );
		$allowed                  = F::sharing( $form, [ 'household/size' ] );
		$this->wpdb->transactions = [];

		$this->upserter->upsert( $form, $allowed, self::batch( F::records( F::GROUPED ) ), '2026-11-10 12:00:00' );

		self::assertSame( [ 'START TRANSACTION', 'COMMIT' ], $this->wpdb->transactions );
	}

	public function test_a_failed_write_rolls_the_whole_batch_back_with_its_cursor(): void {
		$form    = $this->register( F::GROUPED, [ 'household/size' ] );
		$allowed = F::sharing( $form, [ 'household/size' ] );
		$this->upserter->upsert( $form, $allowed, self::batch( [ self::groupedRecord( 1, '2026-02-02T10:00:00' ) ] ), '2026-11-10 12:00:00' );
		$before                   = $this->wpdb->rows;
		$this->wpdb->failDeleteOn = self::VALUES;

		try {
			$this->upserter->upsert( $form, $allowed, self::batch( [ self::groupedRecord( 2, '2026-02-05T10:00:00' ) ] ), '2026-11-10 13:00:00' );
			self::fail( 'Expected SubmissionNotSaved.' );
		} catch ( SubmissionNotSaved $e ) {
			self::assertSame( 'ROLLBACK', (string) end( $this->wpdb->transactions ) );
			self::assertSame( $before, $this->wpdb->rows );
			self::assertSame( '2026-02-02T10:00:00', $this->states->state( $form->id() )->cursor(), 'The high-water mark did not move' );
		}
	}

	public function test_the_high_water_mark_never_moves_back(): void {
		$form    = $this->register( F::GROUPED, [] );
		$allowed = Allowlist::none();
		$this->upserter->upsert( $form, $allowed, self::batch( [ self::groupedRecord( 2, '2026-02-05T10:00:00' ) ] ), '2026-11-10 12:00:00' );

		$this->upserter->upsert( $form, $allowed, self::batch( [ self::groupedRecord( 1, '2026-02-01T10:00:00' ) ] ), '2026-11-10 13:00:00' );

		self::assertSame( '2026-02-05T10:00:00', $this->states->state( $form->id() )->cursor() );
	}

	public function test_an_unreadable_submission_time_stores_nothing_of_the_batch(): void {
		$form = $this->register( F::GROUPED, [] );
		$bad  = self::groupedRecord( 2, '2026-02-05 10:00:00+00:00' );

		try {
			$this->upserter->upsert( $form, Allowlist::none(), self::batch( [ self::groupedRecord( 1, '2026-02-01T10:00:00' ), $bad ] ), '2026-11-10 12:00:00' );
			self::fail( 'Expected InvalidResponseException.' );
		} catch ( InvalidResponseException $e ) {
			self::assertSame( [], $this->rows( $form ) );
		}
	}

	public function test_cache_version_is_bumped_only_when_rows_change(): void {
		$form    = $this->register( F::GROUPED, [ 'household/size' ] );
		$allowed = F::sharing( $form, [ 'household/size' ] );
		$key     = CacheVersion::OPTION_PREFIX . $form->id();

		$this->upserter->upsert( $form, $allowed, self::batch( F::records( F::GROUPED ) ), '2026-11-10 12:00:00' );
		self::assertSame( 1, $this->options[ $key ] );
		$this->upserter->upsert( $form, $allowed, self::batch( F::records( F::GROUPED ) ), '2026-11-10 13:00:00' );
		self::assertSame( 1, $this->options[ $key ], 'Nothing changed, caches stay valid' );
	}

	public function test_tp7_apply_allowlist_purges_blocked_answers_and_restarts_for_new_ones(): void {
		$form = $this->register( F::GEO, [ 'status', 'site_name', 'location' ] );
		$then = F::sharing( $form, [ 'status', 'site_name', 'location' ] );
		self::assertSame( 0, $this->upserter->applyAllowlist( $form, $then )['purged'], 'First sync: nothing stored yet' );
		$this->upserter->upsert( $form, $then, self::batch( F::records( F::GEO ) ), '2026-11-10 12:00:00' );

		$fewer = F::sharing( $form, [ 'status' ] );
		self::assertSame(
			[
				'purged'    => 3,
				'restarted' => false,
			],
			$this->upserter->applyAllowlist( $form, $fewer )
		);
		self::assertStringNotContainsString( 'Synthetic Site', $this->storedText() );
		self::assertNull( $this->rows( $form )[0]['lat'] );
		self::assertSame( '2026-03-03T10:00:00', $this->states->state( $form->id() )->cursor(), 'Only removals: no re-pull' );

		$more = F::sharing( $form, [ 'status', 'visit_time' ] );
		self::assertTrue( $this->upserter->applyAllowlist( $form, $more )['restarted'] );
		self::assertNull( $this->states->state( $form->id() )->cursor(), 'A newly shared field is backfilled by reading every record again' );
		self::assertSame( [ 'status', 'visit_time' ], $this->states->state( $form->id() )->syncedFields() );

		self::assertSame(
			[
				'purged'    => 0,
				'restarted' => false,
			],
			$this->upserter->applyAllowlist( $form, $more ),
			'Same allowlist: nothing to do'
		);
	}
}
