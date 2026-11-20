<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Support;

use Qonnect\Kobo\Forms\Field;
use Qonnect\Kobo\Forms\FieldPolicy;
use Qonnect\Kobo\Forms\Form;
use Qonnect\Kobo\Kobo\SchemaParser;
use Qonnect\Kobo\Privacy\Allowlist;

/**
 * Forms and records from tests/fixtures/kobo (synthetic data only).
 */
final class FixtureForms {

	public const GROUPED = 'aGroupedFixture0000002';
	public const GEO     = 'aGeoFixture00000000003';

	/**
	 * Decoded fixture.
	 *
	 * @return array<mixed>
	 */
	public static function json( string $relative ): array {
		$data = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/kobo/' . $relative ), true, 512, JSON_THROW_ON_ERROR );
		return is_array( $data ) ? $data : [];
	}

	/**
	 * A Form built from an asset fixture, as the importer would store it.
	 */
	public static function form( string $uid, int $id = 7, int $connectionId = 1 ): Form {
		$asset  = self::json( 'assets/' . $uid . '.json' );
		$fields = ( new SchemaParser() )->parse( (array) $asset['content'] );
		return new Form( $id, $connectionId, $uid, $uid, (string) $asset['name'], null, [ 'fields' => array_map( static fn( Field $f ): array => $f->toArray(), $fields ) ], 'v1' );
	}

	/**
	 * Data records of an asset fixture.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function records( string $uid ): array {
		return array_values( self::json( 'data/' . $uid . '.json' ) );
	}

	/**
	 * Allowlist sharing exactly these paths.
	 *
	 * @param string[] $paths Shared paths.
	 */
	public static function sharing( Form $form, array $paths ): Allowlist {
		return Allowlist::fromEffective( $form, array_fill_keys( $paths, FieldPolicy::ALLOWED ) );
	}
}
