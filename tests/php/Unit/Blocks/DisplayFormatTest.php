<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Blocks;

use Qonnect\Kobo\Blocks\Format\DisplayFormat;
use Qonnect\Kobo\Forms\Field;
use Qonnect\Kobo\Forms\Form;
use Qonnect\Kobo\Store\Values;
use Qonnect\Kobo\Tests\Support\FixtureForms as F;

/**
 * How labels and answers read on the page (FR-15, FR-48).
 */
final class DisplayFormatTest extends BlockTestCase {

	private function format( Form $form ): DisplayFormat {
		$found = $this->forms->find( $form->id() );
		self::assertNotNull( $found );
		return new DisplayFormat( $found );
	}

	private static function field( Form $form, string $path ): Field {
		foreach ( $form->fields() as $field ) {
			if ( $field->path() === $path ) {
				return $field;
			}
		}
		self::fail( 'No field ' . $path );
	}

	public function test_values_by_type(): void {
		$form   = $this->publishedForm( F::GEO, [ 'status' ] );
		$format = $this->format( $form );
		self::assertSame( 'Dry', $format->value( self::field( $form, 'status' ), 'dry' ) );
		self::assertSame( 'unknown_choice', $format->value( self::field( $form, 'status' ), 'unknown_choice' ) );
		self::assertSame( '10.1, 20.1', $format->value( self::field( $form, 'location' ), '10.1 20.1 0 5' ) );
		self::assertSame( '2 March 2026 06:55', $format->value( self::field( $form, 'visit_time' ), '2026-03-02T06:55:00.000+00:00' ) );
		self::assertSame( '2 March 2026 07:00', $format->value( null, '2026-03-02 07:00:00' ), 'Stored submission time' );
		self::assertSame( '', $format->value( self::field( $form, 'status' ), null ) );
		self::assertSame( '', $format->value( self::field( $form, 'status' ), new \stdClass() ) );
		self::assertSame( 'Dry, Broken', $format->value( self::field( $form, 'status' ), [ 'dry', [ 'broken' ] ] ), 'Nested lists flatten' );
	}

	public function test_numbers_and_dates_follow_the_form_settings(): void {
		$form = $this->publishedForm( F::GROUPED, [ 'household/size' ] );
		$this->forms->saveSettings(
			$form->id(),
			[
				'number_format' => 'space_comma',
				'date_format'   => 'd/m/Y',
			]
		);
		$format = $this->format( $form );
		self::assertSame( "1\u{00A0}234,50", $format->value( self::field( $form, 'monthly_income' ), '1234.50' ) );
		self::assertSame( "12\u{00A0}000", $format->value( self::field( $form, 'household/size' ), '12000' ) );
		self::assertSame( 'many', $format->value( self::field( $form, 'household/size' ), 'many' ) );
		self::assertSame( '02/02/2026 09:50', $format->value( self::field( $form, 'start' ), '2026-02-02T09:50:00.000+00:00' ) );
		self::assertSame( '1234.5', DisplayFormat::number( '1234.5', 'plain' ) );
		self::assertSame( '1,234.5', DisplayFormat::number( '1234.5', 'comma_dot' ) );
		self::assertSame( '1.234,5', DisplayFormat::number( '1234.5', 'dot_comma' ) );
	}

	public function test_repeats_and_multiple_choices_read_as_lists(): void {
		$form   = $this->publishedForm( F::GROUPED, [ 'household/members/member_age', 'household/members/member_sex', 'services' ] );
		$format = $this->format( $form );
		$data   = [
			'household/members' => [
				[
					'household/members/member_age' => '41',
					'household/members/member_sex' => 'female',
				],
				[ 'household/members/member_age' => '12' ],
			],
		];
		self::assertSame( [ '41', '12' ], Values::at( $data, 'household/members/member_age' ) );
		self::assertSame( '41, 12', $format->value( self::field( $form, 'household/members/member_age' ), Values::at( $data, 'household/members/member_age' ) ) );
		self::assertSame( 'Female', $format->value( self::field( $form, 'household/members/member_sex' ), Values::at( $data, 'household/members/member_sex' ) ) );
		self::assertSame( 'Water point, School', $format->value( self::field( $form, 'services' ), 'water school' ) );
	}

	public function test_labels_use_the_label_language_then_fall_back(): void {
		$form = $this->publishedForm( F::GROUPED, [ 'household/size' ] );
		$this->forms->saveSettings( $form->id(), [ 'label_language' => 'Hausa (ha)' ] );
		$format = $this->format( $form );
		self::assertSame( 'Yawan iyali', $format->label( self::field( $form, 'household/size' ) ) );
		self::assertSame( 'Services used', $format->label( self::field( $form, 'services' ) ) );
		self::assertSame( 'Submitted', $format->label( null ) );
		self::assertSame( 'Namiji', $format->value( self::field( $form, 'household/members/member_sex' ), 'male' ) );
	}
}
