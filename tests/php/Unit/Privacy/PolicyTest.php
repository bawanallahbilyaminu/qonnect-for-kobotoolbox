<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Privacy;

use Qonnect\Kobo\Forms\FieldPolicy;
use Qonnect\Kobo\Privacy\Allowlist;
use Qonnect\Kobo\Privacy\Policy;
use Qonnect\Kobo\Tests\Support\FixtureForms as F;
use Qonnect\Kobo\Tests\Unit\TestCase;

/**
 * Privacy at the sync boundary (FR-13, FR-32; T-P1): only shared
 * answers survive the filter, and no Kobo metadata does.
 */
final class PolicyTest extends TestCase {

	private Policy $policy;

	protected function setUp(): void {
		parent::setUp();
		$this->policy = new Policy();
	}

	public function test_tp1_only_shared_answers_survive(): void {
		$form    = F::form( F::GROUPED );
		$record  = F::records( F::GROUPED )[0];
		$allowed = F::sharing( $form, [ 'household/size', 'services' ] );

		self::assertSame(
			[
				'household/size' => '3',
				'services'       => 'water health',
			],
			$this->policy->filterRecord( $record, $allowed )
		);
	}

	public function test_tp1_kobo_metadata_is_never_kept(): void {
		$form   = F::form( F::GEO );
		$record = F::records( F::GEO )[0];
		$all    = F::sharing( $form, array_keys( array_filter( $record, static fn( $k ): bool => '_' !== $k[0] && 0 !== strpos( $k, 'meta/' ) && 0 !== strpos( $k, 'formhub/' ), ARRAY_FILTER_USE_KEY ) ) );

		$shared = $this->policy->filterRecord( $record, $all );

		foreach ( [ '_id', '_uuid', '_submission_time', '_validation_status', '_geolocation', '_attachments', '_submitted_by', '_status', '_xform_id_string', '__version__', 'meta/instanceID', 'meta/rootUuid' ] as $key ) {
			self::assertArrayNotHasKey( $key, $shared, $key . ' is Kobo metadata, not a shared answer' );
		}
		self::assertSame( 'Synthetic Site 1', $shared['site_name'], 'Shared answers are kept' );
	}

	public function test_nothing_shared_keeps_nothing(): void {
		self::assertSame( [], $this->policy->filterRecord( F::records( F::GEO )[0], Allowlist::none() ) );
	}

	public function test_fr12_orphaned_and_unknown_paths_are_not_shared(): void {
		$form    = F::form( F::GROUPED );
		$allowed = Allowlist::fromEffective(
			$form,
			[
				'household/size' => FieldPolicy::ALLOWED,
				// An orphaned policy: the field is no longer in the form.
				'old_question'   => FieldPolicy::ALLOWED,
			]
		);
		$record  = F::records( F::GROUPED )[0] + [ 'old_question' => 'Synthetic old answer' ];

		self::assertSame( [ 'household/size' => '3' ], $this->policy->filterRecord( $record, $allowed ) );
		self::assertSame( [ 'household/size' ], $allowed->paths() );
	}

	public function test_repeat_items_keep_only_shared_children_and_their_count(): void {
		$form    = F::form( F::GROUPED );
		$allowed = F::sharing( $form, [ 'household/members/member_age' ] );

		$shared = $this->policy->filterRecord( F::records( F::GROUPED )[0], $allowed );

		self::assertSame(
			[
				'household/members' => [
					[ 'household/members/member_age' => '41' ],
					[ 'household/members/member_age' => '12' ],
				],
			],
			$shared
		);
	}

	public function test_a_repeat_without_shared_children_is_dropped_whole(): void {
		$form    = F::form( F::GROUPED );
		$allowed = F::sharing( $form, [ 'household/size' ] );

		self::assertArrayNotHasKey( 'household/members', $this->policy->filterRecord( F::records( F::GROUPED )[0], $allowed ) );
	}

	public function test_fr32_coordinates_come_from_the_shared_geopoint_only(): void {
		$form   = F::form( F::GEO );
		$record = F::records( F::GEO )[0];

		$shared = F::sharing( $form, [ 'location', 'status' ] );
		self::assertSame( [ 10.1, 20.1 ], $this->policy->coordinates( $this->policy->filterRecord( $record, $shared ), $shared ) );

		// Kobo's _geolocation copies the geopoint even when it is blocked.
		$blocked = F::sharing( $form, [ 'status' ] );
		self::assertNull( $this->policy->coordinates( $this->policy->filterRecord( $record, $blocked ), $blocked ) );
		self::assertNull( $this->policy->coordinates( $record, $blocked ), 'Unfiltered input does not leak through _geolocation either' );
	}

	public function test_invalid_geopoint_answers_give_no_coordinates(): void {
		$form    = F::form( F::GEO );
		$allowed = F::sharing( $form, [ 'location' ] );

		foreach ( [ 'not a point', '95 20 0 0', '10 200 0 0', '' ] as $answer ) {
			self::assertNull( $this->policy->coordinates( [ 'location' => $answer ], $allowed ), $answer );
		}
	}

	public function test_indexed_values_cover_shared_select_one_and_numbers_only(): void {
		$form    = F::form( F::GROUPED );
		$allowed = F::sharing( $form, [ 'household/size', 'household/head_name', 'monthly_income', 'household/members/member_age' ] );

		$values = $this->policy->indexedValues( $this->policy->filterRecord( F::records( F::GROUPED )[0], $allowed ), $allowed );

		self::assertSame(
			[
				'household/size' => [
					'text' => '3',
					'num'  => 3.0,
				],
				'monthly_income' => [
					'text' => '120.5',
					'num'  => 120.5,
				],
			],
			$values,
			'Text is not indexed; answers inside repeats are not indexed'
		);
	}

	public function test_request_fields_name_full_paths_and_repeat_containers(): void {
		$form = F::form( F::GROUPED );

		self::assertSame(
			[ '_id', '_uuid', '_submission_time', '_validation_status', 'household/size', 'services' ],
			F::sharing( $form, [ 'services', 'household/size' ] )->requestFields()
		);
		self::assertSame(
			[ '_id', '_uuid', '_submission_time', '_validation_status', 'household', 'household/members', 'services' ],
			F::sharing( $form, [ 'household/members/member_age', 'services' ] )->requestFields(),
			'A repeat question is requested through its repeat path and the prefixes of it: the outermost repeat returns the data, a group path matches nothing'
		);
		self::assertSame( [ '_id', '_uuid', '_submission_time', '_validation_status' ], Allowlist::none()->requestFields() );
	}
}
