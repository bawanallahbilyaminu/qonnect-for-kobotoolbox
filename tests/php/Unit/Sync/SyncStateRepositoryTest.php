<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Sync;

use Qonnect\Kobo\Forms\FormRepository;
use Qonnect\Kobo\Sync\SyncState;
use Qonnect\Kobo\Sync\SyncStateRepository;
use Qonnect\Kobo\Tests\Support\InMemoryWpdb;
use Qonnect\Kobo\Tests\Unit\TestCase;

/**
 * Sync columns of qonnect_forms: the run lock (compare-and-set with
 * expiry), failures, backoff and the last error.
 */
final class SyncStateRepositoryTest extends TestCase {

	private const NOW = 1793448000;

	private InMemoryWpdb $wpdb;
	private SyncStateRepository $states;
	private int $formId;

	protected function setUp(): void {
		parent::setUp();
		$this->wpdb   = new InMemoryWpdb();
		$this->states = new SyncStateRepository( $this->wpdb );
		[ $form ]     = ( new FormRepository( $this->wpdb ) )->save( 1, 'aForm', 'aForm', 'Form', null, [ 'fields' => [] ], 'v1' );
		$this->formId = $form->id();
	}

	public function test_only_one_run_holds_the_lock(): void {
		self::assertTrue( $this->states->acquireLock( $this->formId, 'run-a', self::NOW, 900 ) );
		self::assertFalse( $this->states->acquireLock( $this->formId, 'run-b', self::NOW + 10, 900 ), 'A second run of the same form waits' );
		self::assertSame( self::NOW + 900, $this->states->state( $this->formId )->lockUntil() );
	}

	public function test_an_expired_lock_can_be_taken_over(): void {
		$this->states->acquireLock( $this->formId, 'dead-run', self::NOW, 900 );

		self::assertFalse( $this->states->acquireLock( $this->formId, 'next-run', self::NOW + 899, 900 ) );
		self::assertTrue( $this->states->acquireLock( $this->formId, 'next-run', self::NOW + 901, 900 ), 'The lock expires if its run died' );
	}

	public function test_release_frees_only_this_runs_lock(): void {
		$this->states->acquireLock( $this->formId, 'run-a', self::NOW, 900 );

		$this->states->releaseLock( $this->formId, 'someone-else' );
		self::assertNotNull( $this->states->state( $this->formId )->lockUntil() );

		$this->states->releaseLock( $this->formId, 'run-a' );
		self::assertNull( $this->states->state( $this->formId )->lockUntil() );
		self::assertTrue( $this->states->acquireLock( $this->formId, 'run-b', self::NOW, 900 ) );
	}

	public function test_clear_expired_lock_leaves_a_live_one(): void {
		$this->states->acquireLock( $this->formId, 'run-a', self::NOW, 900 );

		self::assertFalse( $this->states->clearExpiredLock( $this->formId, self::NOW + 100 ) );
		self::assertTrue( $this->states->clearExpiredLock( $this->formId, self::NOW + 1000 ) );
		self::assertNull( $this->states->state( $this->formId )->lockUntil() );
	}

	public function test_failure_and_success_bookkeeping(): void {
		$this->states->recordFailure( $this->formId, 2, 'server_error', 503, null, self::NOW, self::NOW + 1200, SyncState::STATUS_IDLE );

		$state = $this->states->state( $this->formId );
		self::assertSame( 2, $state->failureCount() );
		self::assertSame( self::NOW + 1200, $state->nextSyncAt() );
		self::assertSame(
			[
				'reason'      => 'server_error',
				'http_status' => 503,
				'retry_after' => null,
				'at'          => '2026-10-31 12:00:00',
			],
			$state->lastError()
		);

		$this->states->recordFailure( $this->formId, 3, 'timeout', null, null, self::NOW, null, SyncState::STATUS_ERROR );
		self::assertSame( SyncState::STATUS_ERROR, $this->states->state( $this->formId )->status() );

		$this->states->recordSuccess( $this->formId );
		$state = $this->states->state( $this->formId );
		self::assertSame( SyncState::STATUS_IDLE, $state->status() );
		self::assertSame( 0, $state->failureCount() );
		self::assertNull( $state->lastError() );
		self::assertNull( $state->nextSyncAt() );
	}

	public function test_reconciled_at_is_recorded(): void {
		self::assertNull( $this->states->state( $this->formId )->reconciledAt() );

		$this->states->markReconciled( $this->formId, self::NOW );

		self::assertSame( self::NOW, $this->states->state( $this->formId )->reconciledAt() );
	}
}
