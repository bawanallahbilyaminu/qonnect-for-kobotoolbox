<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Connections;

use Qonnect\Kobo\Connections\ConnectionNotSaved;
use Qonnect\Kobo\Connections\ConnectionRemover;
use Qonnect\Kobo\Connections\ConnectionRepository;
use Qonnect\Kobo\Connections\TokenCipher;
use Qonnect\Kobo\Database\Transaction;
use Qonnect\Kobo\Forms\FieldPolicy;
use Qonnect\Kobo\Forms\FieldPolicyRepository;
use Qonnect\Kobo\Forms\FormRepository;
use Qonnect\Kobo\Privacy\Policy;
use Qonnect\Kobo\Store\SubmissionRecord;
use Qonnect\Kobo\Store\SubmissionRepository;
use Qonnect\Kobo\Support\CacheVersion;
use Qonnect\Kobo\Tests\Support\InMemoryOptions;
use Qonnect\Kobo\Tests\Support\InMemoryWpdb;
use Qonnect\Kobo\Tests\Unit\TestCase;

/**
 * FR-05 cascade: a connection goes with its forms, field policies, synced
 * submissions and their indexed values, in one transaction, and its forms'
 * caches are invalidated.
 */
final class ConnectionRemoverTest extends TestCase {

	use InMemoryOptions;

	private InMemoryWpdb $wpdb;
	private ConnectionRepository $connections;
	private FormRepository $forms;
	private FieldPolicyRepository $policies;
	private SubmissionRepository $submissions;

	protected function setUp(): void {
		parent::setUp();
		if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
			self::markTestSkipped( 'sodium is not available in this PHP build.' );
		}
		$this->wpdb        = new InMemoryWpdb();
		$this->connections = new ConnectionRepository( $this->wpdb, TokenCipher::fromSalts( 'synthetic-auth-key-remover-0123456789', 'synthetic-salt-remover-0123456789' ) );
		$this->forms       = new FormRepository( $this->wpdb );
		$this->policies    = new FieldPolicyRepository( $this->wpdb );
		$this->submissions = new SubmissionRepository( $this->wpdb, new Policy(), new Transaction( $this->wpdb ) );
		$this->stubOptions( $this->wpdb );
	}

	private function remover(): ConnectionRemover {
		return new ConnectionRemover( $this->connections, $this->forms, $this->policies, new Transaction( $this->wpdb ), $this->submissions, new CacheVersion( $this->wpdb ) );
	}

	/**
	 * A connection with two forms, each with policies, two synced submissions
	 * (one indexed value each) and a cached response.
	 *
	 * @return array{0: int, 1: int[]} Connection id and form ids.
	 */
	private function seed( string $name ): array {
		$id      = (int) $this->connections->create( $name, 'https://mock-kobo.test', 'synthetic-token-' . $name )->id();
		$formIds = [];
		foreach ( [ 'aOne' . $name, 'aTwo' . $name ] as $uid ) {
			[ $form ] = $this->forms->save( $id, $uid, $uid, $uid, null, [ 'fields' => [] ], 'v1' );
			$this->policies->set(
				$form->id(),
				[
					'a' => FieldPolicy::ALLOWED,
					'b' => FieldPolicy::BLOCKED,
				]
			);
			foreach ( [ 1, 2 ] as $n ) {
				$this->submissions->insert(
					$form->id(),
					new SubmissionRecord(
						1000 * $form->id() + $n,
						sprintf( '00000000-0000-4000-8000-%012d', 1000 * $form->id() + $n ),
						'2026-02-02 10:00:00',
						null,
						null,
						[ 'a' => 'x' ],
						[
							'a' => [
								'text' => 'x',
								'num'  => null,
							],
						]
					),
					'2026-11-10 12:00:00'
				);
			}
			$this->seedTransient( $this->wpdb, CacheVersion::transientPrefix( $form->id() ) . 'count_abc' );
			$formIds[] = $form->id();
		}
		return [ $id, $formIds ];
	}

	public function test_fr05_deletes_the_connection_with_its_forms_policies_and_synced_data(): void {
		[ $doomed, $doomedForms ] = $this->seed( 'Doomed' );
		[ $kept, $keptForms ]     = $this->seed( 'Kept' );

		$removed = $this->remover()->remove( $doomed );

		self::assertSame(
			[
				'forms'       => 2,
				'policies'    => 4,
				'submissions' => 4,
				'values'      => 4,
			],
			$removed
		);
		self::assertNull( $this->connections->find( $doomed ) );
		self::assertSame( [], $this->forms->idsForConnection( $doomed ) );
		foreach ( $doomedForms as $formId ) {
			self::assertSame( 0, $this->submissions->count( $formId ) );
		}
		self::assertNotNull( $this->connections->find( $kept ), 'Other connections are untouched' );
		foreach ( $keptForms as $formId ) {
			self::assertCount( 2, $this->policies->forForm( $formId ) );
			self::assertSame( 2, $this->submissions->count( $formId ) );
		}
		self::assertCount( 4, $this->wpdb->rows['wp_qonnect_submission_values'] );
		self::assertSame( [ 'START TRANSACTION', 'COMMIT' ], array_slice( $this->wpdb->transactions, -2 ) );
	}

	public function test_fr05_bumps_the_cache_version_and_clears_the_transients_of_deleted_forms_only(): void {
		[ $doomed, $doomedForms ] = $this->seed( 'Doomed' );
		[ , $keptForms ]          = $this->seed( 'Kept' );

		$this->remover()->remove( $doomed );

		foreach ( $doomedForms as $formId ) {
			self::assertSame( 1, $this->options[ CacheVersion::OPTION_PREFIX . $formId ] );
		}
		foreach ( $keptForms as $formId ) {
			self::assertArrayNotHasKey( CacheVersion::OPTION_PREFIX . $formId, $this->options );
		}
		self::assertSame(
			array_map( static fn( int $id ): string => CacheVersion::transientPrefix( $id ) . 'count_abc', $keptForms ),
			$this->transientKeys( $this->wpdb )
		);
	}

	public function test_fr05_failure_rolls_everything_back(): void {
		[ $id ]                   = $this->seed( 'Fragile' );
		$before                   = $this->wpdb->rows;
		$this->wpdb->failDeleteOn = 'wp_qonnect_forms';

		try {
			$this->remover()->remove( $id );
			self::fail( 'Expected ConnectionNotSaved.' );
		} catch ( ConnectionNotSaved $e ) {
			self::assertSame( 'ROLLBACK', (string) end( $this->wpdb->transactions ) );
			self::assertSame( $before, $this->wpdb->rows, 'Submissions, values and policies deleted before the failure are restored' );
			self::assertSame( [], $this->options, 'No cache was invalidated' );
		}
	}

	public function test_fr05_a_failed_submission_delete_rolls_back_too(): void {
		[ $id ]                   = $this->seed( 'Fragile' );
		$before                   = $this->wpdb->rows;
		$this->wpdb->failDeleteOn = 'wp_qonnect_submissions';

		$this->expectException( ConnectionNotSaved::class );
		try {
			$this->remover()->remove( $id );
		} finally {
			self::assertSame( $before, $this->wpdb->rows );
		}
	}

	public function test_unknown_connection_returns_null(): void {
		self::assertNull( $this->remover()->remove( 404 ) );
		self::assertSame( [], $this->wpdb->transactions );
	}
}
