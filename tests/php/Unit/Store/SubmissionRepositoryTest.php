<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Store;

use Qonnect\Kobo\Database\Transaction;
use Qonnect\Kobo\Kobo\Dto\Submission;
use Qonnect\Kobo\Privacy\Allowlist;
use Qonnect\Kobo\Privacy\Policy;
use Qonnect\Kobo\Store\SubmissionNotSaved;
use Qonnect\Kobo\Store\SubmissionRecord;
use Qonnect\Kobo\Store\SubmissionRepository;
use Qonnect\Kobo\Tests\Support\FixtureForms as F;
use Qonnect\Kobo\Tests\Support\InMemoryWpdb;
use Qonnect\Kobo\Tests\Unit\TestCase;

/**
 * Submission storage: shared answers in, filtered answers out (FR-13,
 * FR-32; T-P1, T-P7).
 */
final class SubmissionRepositoryTest extends TestCase {

	private const TABLE  = 'wp_qonnect_submissions';
	private const VALUES = 'wp_qonnect_submission_values';

	private InMemoryWpdb $wpdb;
	private Policy $policy;
	private SubmissionRepository $repo;

	protected function setUp(): void {
		parent::setUp();
		$this->wpdb   = new InMemoryWpdb();
		$this->policy = new Policy();
		$this->repo   = new SubmissionRepository( $this->wpdb, $this->policy, new Transaction( $this->wpdb ) );
	}

	/**
	 * @param array<string, mixed> $raw Kobo record.
	 */
	private function record( array $raw, Allowlist $allowed ): SubmissionRecord {
		$submission = Submission::fromArray( $raw );
		$shared     = $this->policy->filterRecord( $submission->record(), $allowed );
		return new SubmissionRecord(
			$submission->id(),
			$submission->uuid(),
			str_replace( 'T', ' ', $submission->submissionTime() ),
			$submission->validationStatus(),
			$this->policy->coordinates( $shared, $allowed ),
			$shared,
			$this->policy->indexedValues( $shared, $allowed )
		);
	}

	public function test_tp1_stores_only_shared_answers_and_the_system_columns(): void {
		$form    = F::form( F::GEO );
		$allowed = F::sharing( $form, [ 'status', 'location' ] );
		$raw     = F::records( F::GEO )[0];

		$id  = $this->repo->insert( 7, $this->record( $raw, $allowed ), '2026-11-10 12:00:00' );
		$row = $this->wpdb->rows[ self::TABLE ][ $id ];

		self::assertSame( 300001, $row['kobo_id'] );
		self::assertSame( '6f0c2a1e-0000-4000-8000-000000300001', $row['uuid'] );
		self::assertSame( '2026-03-02 07:00:00', $row['submitted_at'] );
		self::assertNull( $row['validation_status'] );
		self::assertSame( [ '10.1000000', '20.1000000' ], [ $row['lat'], $row['lng'] ] );
		self::assertSame( [ 'location', 'status' ], array_keys( (array) json_decode( $row['data_json'], true ) ) );
		$stored = (string) json_encode( $this->wpdb->rows );
		foreach ( [ 'Synthetic Site 1', '+000 000 0001', 'point-1.jpg', 'download_url', 'rootUuid', '_geolocation' ] as $secret ) {
			self::assertStringNotContainsString( $secret, $stored, $secret . ' must not be stored' );
		}
	}

	public function test_validation_status_is_stored_as_its_code_only(): void {
		$form                      = F::form( F::GEO );
		$raw                       = F::records( F::GEO )[0];
		$raw['_validation_status'] = [
			'uid'       => 'validation_status_approved',
			'by_whom'   => 'synthetic_validator',
			'timestamp' => 1767225600,
			'label'     => 'Approved',
		];

		$id = $this->repo->insert( 7, $this->record( $raw, Allowlist::none() ), '2026-11-10 12:00:00' );

		self::assertSame( 'validation_status_approved', $this->wpdb->rows[ self::TABLE ][ $id ]['validation_status'] );
		self::assertStringNotContainsString( 'synthetic_validator', (string) json_encode( $this->wpdb->rows ), 'The validator is not stored' );
		self::assertSame( '{}', $this->wpdb->rows[ self::TABLE ][ $id ]['data_json'], 'Nothing shared: no answers' );
	}

	public function test_fr13_reads_never_return_a_field_that_is_not_shared_now(): void {
		$form = F::form( F::GROUPED );
		$then = F::sharing( $form, [ 'household/size', 'household/head_name' ] );
		$now  = F::sharing( $form, [ 'household/size' ] );
		$this->repo->insert( 7, $this->record( F::records( F::GROUPED )[0], $then ), '2026-11-10 12:00:00' );

		$found = $this->repo->find( 7, '6f0c2a1e-0000-4000-8000-000000200001', $now );
		self::assertNotNull( $found );
		self::assertSame( [ 'household/size' => '3' ], $found->data(), 'Blocked since it was stored, not yet purged: still not returned' );
		self::assertSame( [ 'household/size' => '3' ], $this->repo->page( 7, $now )[0]->data() );
		self::assertNull( $this->repo->find( 8, '6f0c2a1e-0000-4000-8000-000000200001', $now ), 'Other forms do not see it' );
	}

	public function test_coordinates_are_returned_only_while_the_geopoint_is_shared(): void {
		$form = F::form( F::GEO );
		$this->repo->insert( 7, $this->record( F::records( F::GEO )[0], F::sharing( $form, [ 'location' ] ) ), '2026-11-10 12:00:00' );

		self::assertSame( [ 10.1, 20.1 ], $this->repo->page( 7, F::sharing( $form, [ 'location' ] ) )[0]->coordinates() );
		self::assertNull( $this->repo->page( 7, F::sharing( $form, [ 'status' ] ) )[0]->coordinates() );
	}

	public function test_indexed_values_are_written_and_read_for_shared_fields_only(): void {
		$form    = F::form( F::GROUPED );
		$allowed = F::sharing( $form, [ 'household/size', 'monthly_income' ] );
		$id      = $this->repo->insert( 7, $this->record( F::records( F::GROUPED )[0], $allowed ), '2026-11-10 12:00:00' );

		self::assertCount( 2, $this->wpdb->rows[ self::VALUES ] );
		self::assertSame(
			[
				'household/size' => [
					'text' => '3',
					'num'  => 3.0,
				],
			],
			$this->repo->valuesFor( $id, F::sharing( $form, [ 'household/size' ] ) )
		);
	}

	public function test_tp7_purge_removes_answers_that_are_no_longer_shared(): void {
		$form = F::form( F::GEO );
		$then = F::sharing( $form, [ 'status', 'location', 'site_name' ] );
		foreach ( F::records( F::GEO ) as $raw ) {
			$this->repo->insert( 7, $this->record( $raw, $then ), '2026-11-10 12:00:00' );
		}
		$other = F::form( F::GEO, 8 );
		$this->repo->insert( 8, $this->record( F::records( F::GEO )[0], F::sharing( $other, [ 'site_name' ] ) ), '2026-11-10 12:00:00' );

		$rewritten = $this->repo->purge( 7, F::sharing( $form, [ 'status' ] ) );

		self::assertSame( 3, $rewritten );
		foreach ( $this->wpdb->rows[ self::TABLE ] as $row ) {
			if ( 7 === $row['form_id'] ) {
				self::assertSame( [ 'status' ], array_keys( (array) json_decode( $row['data_json'], true ) ) );
				self::assertNull( $row['lat'] );
				self::assertNull( $row['lng'] );
			} else {
				self::assertSame( 'Synthetic Site 1', json_decode( $row['data_json'], true )['site_name'], 'Other forms are untouched' );
			}
		}
		self::assertSame( 0, $this->repo->purge( 7, F::sharing( $form, [ 'status' ] ) ), 'Nothing left to purge' );
	}

	public function test_purge_runs_in_one_transaction_per_batch(): void {
		$form = F::form( F::GEO );
		$this->repo->insert( 7, $this->record( F::records( F::GEO )[0], F::sharing( $form, [ 'status', 'site_name' ] ) ), '2026-11-10 12:00:00' );

		$this->repo->purge( 7, F::sharing( $form, [ 'status' ] ) );

		self::assertSame( [ 'START TRANSACTION', 'COMMIT' ], $this->wpdb->transactions );
	}

	public function test_existing_matches_by_kobo_id_without_returning_answers(): void {
		$form    = F::form( F::GROUPED );
		$allowed = F::sharing( $form, [ 'household/size' ] );
		$record  = $this->record( F::records( F::GROUPED )[0], $allowed );
		$id      = $this->repo->insert( 7, $record, '2026-11-10 12:00:00' );

		$byId = $this->repo->existing( 7, [ 200001 ] );

		self::assertSame( [ 'id', 'kobo_id', 'uuid', 'fingerprint' ], array_keys( $byId[ $id ] ) );
		self::assertSame( $this->repo->fingerprint( $record ), $byId[ $id ]['fingerprint'] );
		self::assertSame( [], $this->repo->existing( 7, [ 404 ] ) );
		self::assertSame( [], $this->repo->existing( 8, [ 200001 ] ), 'Other forms do not match' );
	}

	public function test_sweep_reads_identities_by_id_range(): void {
		$form    = F::form( F::GEO );
		$allowed = F::sharing( $form, [ 'status' ] );
		foreach ( F::records( F::GEO ) as $raw ) {
			$this->repo->insert( 7, $this->record( $raw, $allowed ), '2026-11-10 12:00:00' );
		}

		self::assertSame(
			[
				300002 => '6f0c2a1e-0000-4000-8000-000000300002',
				300003 => '6f0c2a1e-0000-4000-8000-000000300003',
			],
			$this->repo->identitiesInRange( 7, 300001, 300003 )
		);
		self::assertSame( [ 300002 ], $this->repo->idsAbove( 7, 300001, '2026-03-03 00:00:00' ), 'Only those submitted before the cut-off' );
	}

	public function test_count_and_paging_in_id_order(): void {
		$form    = F::form( F::GEO );
		$allowed = F::sharing( $form, [ 'status' ] );
		foreach ( F::records( F::GEO ) as $raw ) {
			$this->repo->insert( 7, $this->record( $raw, $allowed ), '2026-11-10 12:00:00' );
		}

		self::assertSame( 3, $this->repo->count( 7 ) );
		$first = $this->repo->page( 7, $allowed, 0, 2 );
		$rest  = $this->repo->page( 7, $allowed, end( $first )->id(), 2 );
		self::assertSame( [ 300001, 300002 ], array_map( static fn( $s ): int => $s->koboId(), $first ) );
		self::assertSame( [ 300003 ], array_map( static fn( $s ): int => $s->koboId(), $rest ) );
	}

	public function test_fr05_deletes_submissions_and_values_of_the_given_forms(): void {
		$form    = F::form( F::GROUPED );
		$allowed = F::sharing( $form, [ 'household/size' ] );
		foreach ( [ 7, 8 ] as $formId ) {
			$this->repo->insert( $formId, $this->record( F::records( F::GROUPED )[0], $allowed ), '2026-11-10 12:00:00' );
		}

		self::assertSame(
			[
				'submissions' => 1,
				'values'      => 1,
			],
			$this->repo->deleteForForms( [ 7 ] )
		);
		self::assertSame( 0, $this->repo->count( 7 ) );
		self::assertSame( 1, $this->repo->count( 8 ) );
	}

	public function test_failed_writes_throw_without_answers_in_the_message(): void {
		$form                   = F::form( F::GEO );
		$this->wpdb->failWrites = true;

		try {
			$this->repo->insert( 7, $this->record( F::records( F::GEO )[0], F::sharing( $form, [ 'site_name' ] ) ), '2026-11-10 12:00:00' );
			self::fail( 'Expected SubmissionNotSaved.' );
		} catch ( SubmissionNotSaved $e ) {
			self::assertStringNotContainsString( 'Synthetic', $e->getMessage() );
		}
	}

	public function test_debug_output_hides_answers(): void {
		$form   = F::form( F::GEO );
		$record = $this->record( F::records( F::GEO )[0], F::sharing( $form, [ 'site_name' ] ) );
		$this->repo->insert( 7, $record, '2026-11-10 12:00:00' );

		self::assertStringNotContainsString( 'Synthetic Site', print_r( $record, true ) );
		self::assertStringNotContainsString( 'Synthetic Site', print_r( $this->repo->page( 7, F::sharing( $form, [ 'site_name' ] ) ), true ) );
	}
}
