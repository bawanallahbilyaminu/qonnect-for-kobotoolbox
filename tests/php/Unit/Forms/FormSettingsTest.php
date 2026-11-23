<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Forms;

use Qonnect\Kobo\Forms\FormRepository;
use Qonnect\Kobo\Forms\FormSettings;
use Qonnect\Kobo\Forms\SettingRejected;
use Qonnect\Kobo\Tests\Support\InMemoryWpdb;
use Qonnect\Kobo\Tests\Unit\TestCase;

/**
 * FR-15 per-form display settings.
 */
final class FormSettingsTest extends TestCase {

	private const LANGUAGES = [ 'English (en)', 'Hausa (ha)' ];

	public function test_fr15_defaults(): void {
		self::assertSame(
			[
				'label_language' => null,
				'date_format'    => 'site',
				'number_format'  => 'site',
				'min_group_size' => 5,
				'aggregate_only' => false,
				'sync_interval'  => 'hourly',
			],
			FormSettings::fromArray( [] )->toArray()
		);
	}

	public function test_fr51_minimum_group_size_is_kept_in_range(): void {
		self::assertSame( 8, FormSettings::fromArray( [] )->with( [ 'min_group_size' => '8' ], self::LANGUAGES )->minGroupSize() );
		self::assertSame( 2, FormSettings::fromArray( [ 'min_group_size' => 2 ] )->minGroupSize() );
		self::assertSame( 0, FormSettings::fromArray( [ 'min_group_size' => 0 ] )->minGroupSize(), '0 (off) can be stored; the privacy rules decide what is in force.' );
		self::assertSame( 5, FormSettings::fromArray( [ 'min_group_size' => -1 ] )->minGroupSize(), 'A stored value out of range falls back to 5.' );
		self::assertSame( 5, FormSettings::fromArray( [ 'min_group_size' => 'many' ] )->minGroupSize() );
	}

	public function test_fr15_valid_changes(): void {
		$settings = FormSettings::fromArray( [] )->with(
			[
				'label_language' => 'Hausa (ha)',
				'date_format'    => 'd/m/Y',
				'number_format'  => 'space_comma',
			],
			self::LANGUAGES
		);

		self::assertSame( 'Hausa (ha)', $settings->toArray()['label_language'] );
		self::assertSame( 'd/m/Y', $settings->toArray()['date_format'] );
		self::assertNull( $settings->with( [ 'label_language' => '' ], self::LANGUAGES )->toArray()['label_language'], 'Empty resets to the form default' );
	}

	/**
	 * @return array<string, array{0: array<string, mixed>, 1: string}>
	 */
	public static function invalid(): array {
		return [
			'language not in form' => [ [ 'label_language' => 'French (fr)' ], 'label_language' ],
			'free date format'     => [ [ 'date_format' => '<b>Y</b>' ], 'date_format' ],
			'unknown number style' => [ [ 'number_format' => 'roman' ], 'number_format' ],
			'unknown key'          => [ [ 'colour' => 'blue' ], 'colour' ],
			'unknown sync period'  => [ [ 'sync_interval' => 'every_second' ], 'sync_interval' ],
			'aggregate not a flag' => [ [ 'aggregate_only' => 'maybe' ], 'aggregate_only' ],
			'group size negative'  => [ [ 'min_group_size' => -1 ], 'min_group_size' ],
			'group size too large' => [ [ 'min_group_size' => 101 ], 'min_group_size' ],
			'group size not whole' => [ [ 'min_group_size' => 4.5 ], 'min_group_size' ],
		];
	}

	/**
	 * @dataProvider invalid
	 * @param array<string, mixed> $changes
	 */
	public function test_invalid_settings_are_rejected( array $changes, string $setting ): void {
		try {
			FormSettings::fromArray( [] )->with( $changes, self::LANGUAGES );
			self::fail( 'Expected SettingRejected.' );
		} catch ( SettingRejected $e ) {
			self::assertSame( $setting, $e->setting() );
			self::assertNotEmpty( $e->allowed() );
		}
	}

	public function test_fr30_the_sync_interval_is_a_setting_hourly_by_default(): void {
		self::assertSame( 'hourly', FormSettings::fromArray( [] )->syncInterval() );
		self::assertSame( 'hourly', FormSettings::fromArray( [ 'sync_interval' => 'every_second' ] )->syncInterval(), 'Stored garbage falls back' );
		foreach ( [ 'qonnect_15min', 'qonnect_30min', 'hourly', 'qonnect_6h', 'twicedaily', 'daily' ] as $interval ) {
			$settings = FormSettings::fromArray( [] )->with( [ 'sync_interval' => $interval ], self::LANGUAGES );
			self::assertSame( $interval, $settings->syncInterval() );
			self::assertSame( $interval, $settings->toArray()['sync_interval'] );
			self::assertSame( $interval, FormSettings::fromArray( $settings->toArray() )->syncInterval(), 'Read back as saved' );
		}
	}

	public function test_stored_garbage_falls_back_to_defaults(): void {
		self::assertSame( 'site', FormSettings::fromArray( [ 'date_format' => 'Y-m-d H:i:s<script>' ] )->toArray()['date_format'] );
	}

	public function test_saving_display_settings_keeps_other_keys(): void {
		$wpdb                              = new InMemoryWpdb();
		$wpdb->rows['wp_qonnect_forms'][3] = [
			'id'              => 3,
			'connection_id'   => 1,
			'asset_uid'       => 'aX',
			'xform_id_string' => 'x',
			'name'            => 'X',
			'enketo_url'      => null,
			'schema_json'     => '{}',
			'schema_version'  => null,
			'settings_json'   => '{"aggregate_only":true,"date_format":"site"}',
			'created_at'      => '2026-11-10 10:00:00',
			'updated_at'      => '2026-11-10 10:00:00',
		];
		$repo                              = new FormRepository( $wpdb );

		$form = $repo->saveSettings( 3, [ 'date_format' => 'Y-m-d' ] );

		self::assertNotNull( $form );
		self::assertSame(
			[
				'aggregate_only' => true,
				'date_format'    => 'Y-m-d',
			],
			$form->settings()
		);
		self::assertNull( $repo->saveSettings( 99, [] ) );
	}
}
