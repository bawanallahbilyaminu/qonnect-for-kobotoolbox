<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Kobo;

use Qonnect\Kobo\Forms\Field;
use Qonnect\Kobo\Kobo\SchemaParser;
use Qonnect\Kobo\Tests\Unit\TestCase;

final class SchemaParserTest extends TestCase {

	/**
	 * @return array<string, Field>
	 */
	private static function parseFixture( string $uid ): array {
		$asset  = self::fixture( 'kobo/assets/' . $uid . '.json' );
		$fields = ( new SchemaParser() )->parse( $asset['content'] );
		$byPath = [];
		foreach ( $fields as $field ) {
			$byPath[ $field->path() ] = $field;
		}
		return $byPath;
	}

	public function test_fr12_parses_every_question_of_a_flat_form_in_order(): void {
		$fields = self::parseFixture( 'aSimpleFixture00000001' );

		self::assertSame( [ 'start', 'end', 'respondent_name', 'district', 'age', 'satisfied', 'comments', 'visit_date' ], array_keys( $fields ) );
		self::assertSame( 'select_one', $fields['district']->type() );
		self::assertSame( 'integer', $fields['age']->type() );
		self::assertSame( 'date', $fields['visit_date']->type() );
		self::assertSame( 'datetime', $fields['start']->type() );
		self::assertSame( 'District', $fields['district']->label() );
	}

	public function test_fr12_builds_group_and_repeat_paths_matching_submission_keys(): void {
		$fields = self::parseFixture( 'aGroupedFixture0000002' );

		self::assertArrayHasKey( 'household/head_name', $fields );
		self::assertArrayHasKey( 'household/size', $fields );
		self::assertArrayHasKey( 'household/members/member_age', $fields );
		self::assertArrayHasKey( 'household/members/member_sex', $fields );
		self::assertArrayHasKey( 'services', $fields, 'Field after end_group is top level again' );
		self::assertArrayNotHasKey( 'household', $fields, 'Groups are structure, not fields' );

		// Every non-repeat path appears as a key in the fixture submission.
		$record = self::fixture( 'kobo/data/aGroupedFixture0000002.json' )[0];
		foreach ( $fields as $path => $field ) {
			if ( ! $field->inRepeat() && $field->hasValue() && ! in_array( $path, [ 'start' ], true ) ) {
				self::assertArrayHasKey( $path, $record, "Submission has key {$path}" );
			}
		}
		self::assertArrayHasKey( 'household/members/member_age', $record['household/members'][0] );
	}

	public function test_repeat_membership(): void {
		$fields = self::parseFixture( 'aGroupedFixture0000002' );

		self::assertTrue( $fields['household/members/member_age']->inRepeat() );
		self::assertSame( 'household/members', $fields['household/members/member_age']->repeatPath() );
		self::assertFalse( $fields['household/size']->inRepeat() );
		self::assertNull( $fields['household/size']->repeatPath() );
	}

	public function test_fr48_multi_language_labels_with_fallback(): void {
		$fields = self::parseFixture( 'aGroupedFixture0000002' );
		$size   = $fields['household/size'];

		self::assertSame(
			[
				'English (en)' => 'Household size',
				'Hausa (ha)'   => 'Yawan iyali',
			],
			$size->labels()
		);
		self::assertSame( 'Yawan iyali', $size->label( 'Hausa (ha)' ) );
		self::assertSame( 'Household size', $size->label( 'English (en)' ) );
		self::assertSame( 'Household size', $size->label( 'French (fr)' ), 'Unknown language falls back to first label' );
		self::assertSame( 'Services used', $fields['services']->label( 'Hausa (ha)' ), 'Missing translation falls back' );
		self::assertSame( 'total_people', $fields['total_people']->label(), 'No label falls back to the name' );
	}

	public function test_select_fields_carry_choices_with_labels(): void {
		$fields = self::parseFixture( 'aGroupedFixture0000002' );
		$sex    = $fields['household/members/member_sex'];

		self::assertSame( 'one', $sex->selectType() );
		self::assertSame( 'sex', $sex->listName() );
		self::assertSame( [ 'female', 'male' ], array_map( static fn( $c ) => $c->name(), $sex->choices() ) );
		self::assertSame( 'Mace', $sex->choices()[0]->label( 'Hausa (ha)' ) );

		$services = $fields['services'];
		self::assertSame( 'multiple', $services->selectType() );
		self::assertSame( 'School', $services->choices()[2]->label( 'Hausa (ha)' ), 'Choice label falls back' );
	}

	public function test_maps_types_to_display_classes(): void {
		$geo     = self::parseFixture( 'aGeoFixture00000000003' );
		$grouped = self::parseFixture( 'aGroupedFixture0000002' );

		self::assertSame( 'geopoint', $geo['location']->type() );
		self::assertSame( 'image', $geo['photo']->type() );
		self::assertSame( 'datetime', $geo['visit_time']->type(), 'dateTime is case-insensitive' );
		self::assertSame( 'datetime', $geo['visit_time']->koboType(), 'Raw type is normalised to lower case' );
		self::assertSame( 'other', $geo['route']->type(), 'geotrace has no display class' );
		self::assertSame( 'decimal', $grouped['monthly_income']->type() );
		self::assertSame( 'calculate', $grouped['total_people']->type() );
		self::assertSame( 'note', $grouped['thanks']->type() );
		self::assertFalse( $grouped['thanks']->hasValue() );
	}

	public function test_fr14_flags_sensitive_types(): void {
		$geo = self::parseFixture( 'aGeoFixture00000000003' );

		self::assertContains( 'free_text', $geo['site_name']->privacyWarnings() );
		self::assertContains( 'location', $geo['location']->privacyWarnings() );
		self::assertContains( 'location', $geo['route']->privacyWarnings(), 'geotrace is a location too' );
		self::assertContains( 'media', $geo['photo']->privacyWarnings() );
		self::assertSame( [], $geo['status']->privacyWarnings() );
		self::assertFalse( $geo['status']->isSensitive() );
	}

	public function test_fr14_flags_identifier_like_names(): void {
		$geo     = self::parseFixture( 'aGeoFixture00000000003' );
		$grouped = self::parseFixture( 'aGroupedFixture0000002' );

		self::assertContains( 'identifier_name', $geo['caretaker_phone']->privacyWarnings() );
		self::assertContains( 'identifier_name', $grouped['household/head_name']->privacyWarnings() );
		self::assertNotContains( 'identifier_name', $grouped['household/size']->privacyWarnings() );
		self::assertNotContains( 'identifier_name', $grouped['monthly_income']->privacyWarnings() );
	}

	public function test_handles_xlsform_style_types_and_missing_names(): void {
		$content = [
			'survey'  => [
				[
					'type' => 'begin group',
					'name' => 'g',
				],
				[
					'type'      => 'select_one yes_no',
					'$autoname' => 'consent',
					'label'     => 'Consent?',
				],
				[ 'type' => 'end group' ],
				[
					'type' => 'csv-external',
					'name' => 'lookup',
				],
				[
					'type' => 'text',
					'name' => '',
				],
				[ 'name' => 'no_type' ],
				'not-a-row',
				[
					'type' => 'rank',
					'name' => 'priorities',
				],
				[ 'type' => 'end_group' ],
			],
			'choices' => [
				[
					'list_name' => 'yes_no',
					'name'      => 'yes',
					'label'     => 'Yes',
				],
				[
					'list_name' => 'yes_no',
					'name'      => 1,
					'label'     => 'One',
				],
			],
		];

		$fields = ( new SchemaParser() )->parse( $content );

		self::assertCount( 2, $fields );
		self::assertSame( 'g/consent', $fields[0]->path() );
		self::assertSame( 'yes_no', $fields[0]->listName() );
		self::assertSame( 'Consent?', $fields[0]->label() );
		self::assertSame( [ 'yes', '1' ], array_map( static fn( $c ) => $c->name(), $fields[0]->choices() ) );
		self::assertSame( 'priorities', $fields[1]->path(), 'Stray end_group with empty stack is ignored' );
		self::assertSame( 'other', $fields[1]->type() );
	}

	public function test_empty_content_yields_no_fields(): void {
		self::assertSame( [], ( new SchemaParser() )->parse( [] ) );
	}

	public function test_language_keys_and_codes(): void {
		$parser = new SchemaParser();

		self::assertSame( [ Field::DEFAULT_LANGUAGE ], $parser->languages( [ 'translations' => [ null ] ] ) );
		self::assertSame( [ Field::DEFAULT_LANGUAGE ], $parser->languages( [] ) );
		self::assertSame( [ 'English (en)', 'Hausa (ha)' ], $parser->languages( [ 'translations' => [ 'English (en)', 'Hausa (ha)' ] ] ) );
		self::assertSame( 'ha', SchemaParser::languageCode( 'Hausa (ha)' ) );
		self::assertSame( 'pt-br', SchemaParser::languageCode( 'Portuguese (pt-BR)' ) );
		self::assertNull( SchemaParser::languageCode( 'English' ) );
	}

	public function test_fields_round_trip_through_array_for_schema_json(): void {
		foreach ( self::parseFixture( 'aGroupedFixture0000002' ) as $field ) {
			$copy = Field::fromArray( json_decode( (string) json_encode( $field->toArray() ), true ) );
			self::assertEquals( $field, $copy );
		}
	}

	public function test_fr12_nested_groups_and_nested_repeats_build_full_paths(): void {
		$fields = [];
		foreach ( ( new SchemaParser() )->parse(
			[
				'survey'       => [
					[
						'type' => 'begin_group',
						'name' => 'visit',
					],
					[
						'type' => 'begin_group',
						'name' => 'site',
					],
					[
						'type'  => 'text',
						'name'  => 'village',
						'label' => [ 'Village', 'Kauye' ],
					],
					[ 'type' => 'end_group' ],
					[
						'type' => 'begin_repeat',
						'name' => 'households',
					],
					[
						'type'  => 'integer',
						'name'  => 'size',
						'label' => [ 'Size', 'Yawa' ],
					],
					[
						'type' => 'begin_repeat',
						'name' => 'people',
					],
					[
						'type'  => 'integer',
						'name'  => 'age',
						'label' => [ 'Age', 'Shekaru' ],
					],
					[ 'type' => 'end_repeat' ],
					[ 'type' => 'end_repeat' ],
					[ 'type' => 'end_group' ],
					[
						'type'  => 'note',
						'name'  => 'done',
						'label' => [ 'Done', 'An gama' ],
					],
				],
				'translations' => [ 'English (en)', 'Hausa (ha)' ],
			]
		) as $field ) {
			$fields[ $field->path() ] = $field;
		}

		self::assertSame( [ 'visit/site/village', 'visit/households/size', 'visit/households/people/age', 'done' ], array_keys( $fields ) );
		self::assertNull( $fields['visit/site/village']->repeatPath(), 'Groups are not repeats' );
		self::assertSame( 'visit/households', $fields['visit/households/size']->repeatPath() );
		self::assertSame( 'visit/households/people', $fields['visit/households/people/age']->repeatPath(), 'Innermost repeat wins' );
		self::assertSame( 'Kauye', $fields['visit/site/village']->label( 'Hausa (ha)' ) );
		self::assertSame( 'Shekaru', $fields['visit/households/people/age']->label( 'Hausa (ha)' ) );
	}
}
