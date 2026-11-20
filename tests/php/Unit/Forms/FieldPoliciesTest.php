<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Forms;

use Qonnect\Kobo\Database\Transaction;
use Qonnect\Kobo\Forms\Field;
use Qonnect\Kobo\Forms\FieldPolicies;
use Qonnect\Kobo\Forms\FieldPolicy;
use Qonnect\Kobo\Forms\FieldPolicyRepository;
use Qonnect\Kobo\Forms\Form;
use Qonnect\Kobo\Forms\FormNotSaved;
use Qonnect\Kobo\Forms\PolicyRejected;
use Qonnect\Kobo\Kobo\SchemaParser;
use Qonnect\Kobo\Tests\Support\InMemoryWpdb;
use Qonnect\Kobo\Tests\Unit\TestCase;

/**
 * Field sharing rules (FR-12, FR-13, FR-14): default deny, confirmation for
 * sensitive fields, all-or-nothing saves, orphaned policies.
 */
final class FieldPoliciesTest extends TestCase {

	private const TABLE = 'wp_qonnect_field_policies';

	private InMemoryWpdb $wpdb;
	private FieldPolicyRepository $repo;
	private FieldPolicies $policies;
	private Form $form;

	protected function setUp(): void {
		parent::setUp();
		$this->wpdb     = new InMemoryWpdb();
		$this->repo     = new FieldPolicyRepository( $this->wpdb );
		$this->policies = new FieldPolicies( $this->repo, new Transaction( $this->wpdb ) );
		$this->form     = self::groupedForm();
	}

	/**
	 * The grouped fixture as a registered form (id 7).
	 */
	private static function groupedForm(): Form {
		$asset   = self::fixture( 'kobo/assets/aGroupedFixture0000002.json' );
		$content = is_array( $asset['content'] ) ? $asset['content'] : [];
		$fields  = ( new SchemaParser() )->parse( $content );
		return new Form( 7, 1, 'aGroupedFixture0000002', 'household_survey_synthetic', 'Household', null, [ 'fields' => array_map( static fn( Field $f ): array => $f->toArray(), $fields ) ], 'v1' );
	}

	public function test_fr12_default_deny_every_field_starts_blocked(): void {
		$effective = $this->policies->effective( $this->form );

		self::assertNotEmpty( $effective );
		self::assertSame( [ FieldPolicy::BLOCKED ], array_values( array_unique( $effective ) ) );
		self::assertArrayNotHasKey( 'thanks', $effective, 'Notes carry no value and have no policy' );
		self::assertArrayNotHasKey( self::TABLE, $this->wpdb->rows, 'Nothing is written to deny by default' );
	}

	public function test_allowing_a_plain_field_needs_no_confirmation(): void {
		$effective = $this->policies->save( $this->form, [ 'household/size' => FieldPolicy::ALLOWED ], [] );

		self::assertSame( FieldPolicy::ALLOWED, $effective['household/size'] );
		self::assertSame( FieldPolicy::BLOCKED, $effective['household/head_name'], 'Other fields are unchanged' );
		self::assertSame( [ 'START TRANSACTION', 'COMMIT' ], $this->wpdb->transactions );
	}

	public function test_fr14_sensitive_field_is_rejected_without_confirmation(): void {
		try {
			$this->policies->save( $this->form, [ 'household/head_name' => FieldPolicy::ALLOWED ], [] );
			self::fail( 'Expected PolicyRejected.' );
		} catch ( PolicyRejected $e ) {
			self::assertSame( PolicyRejected::REASON_SENSITIVE_UNCONFIRMED, $e->reason() );
			self::assertSame( [ 'household/head_name' ], $e->paths() );
		}
		self::assertSame( FieldPolicy::BLOCKED, $this->policies->effective( $this->form )['household/head_name'] );
	}

	public function test_fr14_sensitive_field_is_saved_with_confirmation(): void {
		$effective = $this->policies->save( $this->form, [ 'household/head_name' => FieldPolicy::ALLOWED ], [ 'household/head_name' ] );

		self::assertSame( FieldPolicy::ALLOWED, $effective['household/head_name'] );
	}

	public function test_confirming_one_sensitive_field_does_not_confirm_another(): void {
		$geo = new Form(
			8,
			1,
			'aGeo',
			'geo',
			'Geo',
			null,
			[
				'fields' => [
					( new Field( 'site_name', 'site_name', 'text', 'text' ) )->toArray(),
					( new Field( 'location', 'location', 'geopoint', 'geopoint' ) )->toArray(),
				],
			],
			'v1'
		);

		try {
			$this->policies->save(
				$geo,
				[
					'site_name' => FieldPolicy::ALLOWED,
					'location'  => FieldPolicy::ALLOWED,
				],
				[ 'site_name' ]
			);
			self::fail( 'Expected PolicyRejected.' );
		} catch ( PolicyRejected $e ) {
			self::assertSame( [ 'location' ], $e->paths() );
		}
		self::assertArrayNotHasKey( self::TABLE, $this->wpdb->rows, 'Nothing saved: all or nothing' );
	}

	public function test_already_shared_sensitive_field_can_be_resaved_without_confirmation(): void {
		$this->policies->save( $this->form, [ 'household/head_name' => FieldPolicy::ALLOWED ], [ 'household/head_name' ] );

		$effective = $this->policies->save(
			$this->form,
			[
				'household/head_name' => FieldPolicy::ALLOWED,
				'household/size'      => FieldPolicy::ALLOWED,
			],
			[]
		);

		self::assertSame( FieldPolicy::ALLOWED, $effective['household/head_name'] );
	}

	public function test_blocking_never_needs_confirmation(): void {
		$this->policies->save( $this->form, [ 'household/head_name' => FieldPolicy::ALLOWED ], [ 'household/head_name' ] );

		$effective = $this->policies->save( $this->form, [ 'household/head_name' => FieldPolicy::BLOCKED ], [] );

		self::assertSame( FieldPolicy::BLOCKED, $effective['household/head_name'] );
	}

	/**
	 * @return array<string, array{0: array<string, mixed>, 1: string, 2: string[]}>
	 */
	public static function rejected(): array {
		return [
			'unknown path'      => [ [ 'not/a/field' => 'allowed' ], PolicyRejected::REASON_UNKNOWN_FIELD, [ 'not/a/field' ] ],
			'note has no value' => [ [ 'thanks' => 'allowed' ], PolicyRejected::REASON_UNKNOWN_FIELD, [ 'thanks' ] ],
			'group is no field' => [ [ 'household' => 'allowed' ], PolicyRejected::REASON_UNKNOWN_FIELD, [ 'household' ] ],
			'invalid policy'    => [ [ 'household/size' => 'public' ], PolicyRejected::REASON_INVALID_POLICY, [ 'household/size' ] ],
			'non-string policy' => [ [ 'household/size' => true ], PolicyRejected::REASON_INVALID_POLICY, [ 'household/size' ] ],
			'masked'            => [ [ 'household/size' => 'masked' ], PolicyRejected::REASON_INVALID_POLICY, [ 'household/size' ] ],
			'nothing to change' => [ [], PolicyRejected::REASON_EMPTY, [] ],
		];
	}

	/**
	 * @dataProvider rejected
	 * @param array<string, mixed> $changes
	 * @param string[]             $paths
	 */
	public function test_invalid_changes_are_rejected_and_nothing_is_saved( array $changes, string $reason, array $paths ): void {
		try {
			$this->policies->save( $this->form, $changes + [], [] );
			self::fail( 'Expected PolicyRejected.' );
		} catch ( PolicyRejected $e ) {
			self::assertSame( $reason, $e->reason() );
			self::assertSame( $paths, $e->paths() );
		}
		self::assertArrayNotHasKey( self::TABLE, $this->wpdb->rows );
	}

	public function test_one_bad_change_blocks_the_whole_save(): void {
		try {
			$this->policies->save(
				$this->form,
				[
					'household/size' => FieldPolicy::ALLOWED,
					'ghost'          => FieldPolicy::ALLOWED,
				],
				[]
			);
			self::fail( 'Expected PolicyRejected.' );
		} catch ( PolicyRejected $e ) {
			self::assertSame( FieldPolicy::BLOCKED, $this->policies->effective( $this->form )['household/size'] );
		}
	}

	public function test_database_failure_rolls_back(): void {
		$this->policies->save( $this->form, [ 'household/size' => FieldPolicy::ALLOWED ], [] );
		$before                 = $this->wpdb->rows;
		$this->wpdb->failWrites = true;

		try {
			$this->policies->save( $this->form, [ 'services' => FieldPolicy::ALLOWED ], [] );
			self::fail( 'Expected FormNotSaved.' );
		} catch ( FormNotSaved $e ) {
			self::assertSame( 'ROLLBACK', (string) end( $this->wpdb->transactions ) );
			self::assertSame( $before, $this->wpdb->rows );
		}
	}

	public function test_orphaned_policies_are_listed_but_never_shared(): void {
		$this->policies->save( $this->form, [ 'household/size' => FieldPolicy::ALLOWED ], [] );
		$this->repo->set( 7, [ 'old_question' => FieldPolicy::ALLOWED ] );

		$marked = $this->repo->orphanMissing( 7, array_keys( FieldPolicies::valueFields( $this->form ) ) );

		self::assertSame( [ 'old_question' ], $marked );
		$orphans = $this->policies->orphaned( $this->form );
		self::assertCount( 1, $orphans );
		self::assertSame( 'old_question', $orphans[0]->path() );
		self::assertSame( FieldPolicy::ALLOWED, $orphans[0]->policy(), 'Kept, not deleted' );
		self::assertFalse( $orphans[0]->isShared() );
		self::assertArrayNotHasKey( 'old_question', $this->policies->effective( $this->form ) );
		self::assertSame( [], $this->repo->orphanMissing( 7, array_keys( FieldPolicies::valueFields( $this->form ) ) ), 'Already orphaned rows keep their time' );
	}

	public function test_a_field_that_comes_back_stays_blocked_until_saved_again(): void {
		$this->policies->save( $this->form, [ 'household/size' => FieldPolicy::ALLOWED ], [] );
		$this->repo->orphanMissing( 7, [ 'start' ] ); // household/size left the form...

		self::assertSame( FieldPolicy::BLOCKED, $this->policies->effective( $this->form )['household/size'], '...and came back: not shared' );

		$effective = $this->policies->save( $this->form, [ 'household/size' => FieldPolicy::ALLOWED ], [] );
		self::assertSame( FieldPolicy::ALLOWED, $effective['household/size'] );
		self::assertSame( [], $this->policies->orphaned( $this->form ), 'Saving clears the orphan mark' );
	}

	public function test_block_resets_shared_fields_only(): void {
		$this->policies->save( $this->form, [ 'household/size' => FieldPolicy::ALLOWED ], [] );

		self::assertSame( [ 'household/size' ], $this->repo->block( 7, [ 'household/size', 'services' ] ) );
		self::assertSame( FieldPolicy::BLOCKED, $this->policies->effective( $this->form )['household/size'] );
	}

	public function test_policies_are_per_form(): void {
		$this->policies->save( $this->form, [ 'household/size' => FieldPolicy::ALLOWED ], [] );
		$other = new Form( 9, 1, 'aOther', 'other', 'Other', null, $this->form->schema(), 'v1' );

		self::assertSame( FieldPolicy::BLOCKED, $this->policies->effective( $other )['household/size'] );
		self::assertSame( 1, $this->repo->deleteForForms( [ 7, 9 ] ) );
		self::assertSame( [], $this->repo->forForm( 7 ) );
	}
}
