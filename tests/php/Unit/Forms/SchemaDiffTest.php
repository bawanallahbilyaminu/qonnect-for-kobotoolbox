<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Forms;

use PHPUnit\Framework\TestCase;
use Qonnect\Kobo\Forms\Choice;
use Qonnect\Kobo\Forms\Field;
use Qonnect\Kobo\Forms\SchemaDiff;

/**
 * Field changes between two imports of a form.
 */
final class SchemaDiffTest extends TestCase {

	public function test_first_import_reports_every_value_field_as_added(): void {
		$diff = SchemaDiff::compare(
			[],
			[
				new Field( 'a', 'a', 'integer', 'integer' ),
				new Field( 'note', 'note', 'note', 'note' ),
			]
		);

		self::assertSame( [ 'a' ], $diff->added(), 'Notes carry no value' );
		self::assertSame( [], $diff->removed() );
		self::assertSame( [], $diff->changed() );
	}

	public function test_added_removed_and_changed_fields(): void {
		$before = [
			new Field( 'size', 'hh/size', 'integer', 'integer', [ 'default' => 'Size' ] ),
			new Field( 'income', 'income', 'decimal', 'decimal' ),
			new Field( 'sex', 'sex', 'select_one', 'select_one', [], [ new Choice( 'f', [] ), new Choice( 'm', [] ) ], 'sex' ),
			new Field( 'age', 'people/age', 'integer', 'integer', [], [], null, null ),
			new Field( 'same', 'same', 'text', 'text', [ 'default' => 'Same' ] ),
		];
		$after  = [
			new Field( 'size', 'hh/size', 'decimal', 'decimal', [ 'default' => 'Household size' ] ),
			new Field( 'sex', 'sex', 'select_one', 'select_one', [], [ new Choice( 'f', [] ), new Choice( 'm', [] ), new Choice( 'x', [] ) ], 'sex' ),
			new Field( 'age', 'people/age', 'integer', 'integer', [], [], null, 'people' ),
			new Field( 'same', 'same', 'text', 'text', [ 'default' => 'Same' ] ),
			new Field( 'phone', 'phone', 'text', 'text' ),
		];

		$diff = SchemaDiff::compare( $before, $after );

		self::assertSame( [ 'phone' ], $diff->added() );
		self::assertSame( [ 'income' ], $diff->removed() );
		self::assertSame(
			[
				'hh/size'    => [ 'type', 'kobo_type', 'labels' ],
				'sex'        => [ 'choices' ],
				'people/age' => [ 'repeat' ],
			],
			$diff->changed()
		);
	}

	public function test_a_field_that_gains_a_privacy_warning_is_newly_sensitive(): void {
		$diff = SchemaDiff::compare(
			[
				new Field( 'where', 'where', 'select_one', 'select_one' ),
				new Field( 'notes', 'notes', 'text', 'text' ),
			],
			[
				new Field( 'where', 'where', 'geopoint', 'geopoint' ),
				new Field( 'notes', 'notes', 'text', 'text' ),
			]
		);

		self::assertSame( [ 'where' ], $diff->newlySensitive(), 'notes was already sensitive' );
	}
}
