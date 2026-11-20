<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Blocks;

use Qonnect\Kobo\Blocks\MapTiles;
use Qonnect\Kobo\Blocks\Renderers\MapRenderer as R;
use Qonnect\Kobo\Database\Transaction;
use Qonnect\Kobo\Forms\FieldPolicies;
use Qonnect\Kobo\Rest\DataController;
use Qonnect\Kobo\Support\CacheVersion;
use Qonnect\Kobo\Tests\Support\ArraySubmissionReader;
use Qonnect\Kobo\Tests\Support\FixtureForms as F;

/**
 * Submissions Map block output (FR-42, FR-13, FR-16, FR-47).
 */
final class MapRendererTest extends BlockTestCase {

	private ArraySubmissionReader $reader;

	protected function setUp(): void {
		parent::setUp();
		$this->reader = new ArraySubmissionReader( $this->submissions, $this->wpdb );
	}

	private function renderer(): R {
		return new R( $this->forms, new FieldPolicies( $this->policyRows, new Transaction( $this->wpdb ), new CacheVersion( $this->wpdb ) ), $this->reader, $this->states );
	}

	/**
	 * @param array<string, mixed> $attributes
	 */
	private function render( array $attributes, bool $preview = false, bool $editor = false ): string {
		return $this->renderer()->render( $attributes, self::WRAPPER, $preview, $editor );
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function config( string $html ): array {
		self::assertSame( 1, preg_match( '/data-qonnect-map="([^"]*)"/', $html, $m ) );
		return (array) json_decode( html_entity_decode( $m[1], ENT_QUOTES ), true );
	}

	public function test_fr42_a_map_container_with_popup_fields_and_a_text_alternative(): void {
		$form = $this->publishedForm( F::GEO, [ 'site_name', 'location', 'status' ] );
		$html = $this->render(
			[
				'formId'      => $form->id(),
				'popupFields' => [ 'site_name', 'status' ],
				'height'      => 300,
				'tableUrl'    => '#water-points',
			]
		);

		self::assertStringContainsString( '<div class="qonnect-map__canvas" style="height:300px" role="region" aria-label="Map of ' . $form->name() . '"', $html );
		self::assertStringContainsString( '<p class="qonnect-map__summary">This map shows 2 locations from ' . $form->name() . '.</p>', $html, 'The third record has no location' );
		self::assertStringContainsString( '<a href="#water-points">View these submissions as a table</a>', $html );
		$config = self::config( $html );
		self::assertSame( 'https://site.test/wp-json/qonnect/v1/geo/' . $form->id(), $config['rest'] );
		self::assertSame( [ 'site_name', 'status' ], $config['fields'] );
		self::assertSame(
			[
				[
					'path'  => 'site_name',
					'label' => 'Site name',
				],
				[
					'path'  => 'status',
					'label' => 'Status',
				],
			],
			$config['labels']
		);
		self::assertSame( MapTiles::DEFAULT_URL, $config['tiles'], 'OpenStreetMap by default' );
		self::assertStringContainsString( 'openstreetmap.org/copyright', $config['attribution'] );
		self::assertStringNotContainsString( '10.1', $html, 'Points come from /geo, not the page' );
	}

	public function test_fr13_popup_fields_that_are_not_shared_never_appear(): void {
		$form = $this->publishedForm( F::GEO, [ 'site_name', 'location' ] );
		$attr = [
			'formId'      => $form->id(),
			'popupFields' => [ 'site_name', 'caretaker_phone', 'status' ],
		];
		$html = $this->render( $attr );
		self::assertSame( [ 'site_name' ], self::config( $html )['fields'] );
		self::assertStringNotContainsString( 'caretaker', $html );
		self::assertStringNotContainsString( 'Caretaker contact', $html );
		self::assertStringNotContainsString( 'qonnect-block-notice', $html );
		self::assertStringContainsString( '2 chosen popup fields are not shared and are not shown.', $this->render( $attr, false, true ) );
	}

	public function test_without_a_shared_location_or_with_a_changed_one_the_map_waits(): void {
		$none = $this->publishedForm( F::GEO, [ 'site_name' ] );
		self::assertSame( '', $this->render( [ 'formId' => $none->id() ] ) );
		self::assertStringContainsString( 'shares no location field', $this->render( [ 'formId' => $none->id() ], true ) );

		// Shared after the last sync: the stored coordinates are not from it yet.
		$this->share( $none, [ 'site_name', 'location' ] );
		self::assertSame( '', $this->render( [ 'formId' => $none->id() ] ) );
		self::assertStringContainsString( 'after the next sync', $this->render( [ 'formId' => $none->id() ], false, true ) );

		$geo = $this->publishedForm( F::GEO, [ 'location' ] );
		self::assertSame(
			'',
			$this->render(
				[
					'formId'   => $geo->id(),
					'geoField' => 'route',
				]
			),
			'A geo= that is not the shared geopoint'
		);
		self::assertStringContainsString(
			'qonnect-map__canvas',
			$this->render(
				[
					'formId'   => $geo->id(),
					'geoField' => 'location',
				]
			)
		);
	}

	public function test_fr16_an_unpublished_or_missing_form_renders_nothing_public(): void {
		$form = $this->publishedForm( F::GEO, [ 'location' ], false );
		self::assertSame( '', $this->render( [ 'formId' => $form->id() ] ) );
		self::assertSame( '', $this->render( [ 'formId' => 987654 ] ) );
		self::assertStringContainsString( 'not published', $this->render( [ 'formId' => $form->id() ], true ) );
	}

	public function test_the_2000_point_cap_is_stated(): void {
		$form = $this->publishedForm( F::GEO, [ 'location' ] );
		$row  = array_values( array_filter( $this->wpdb->rows['wp_qonnect_submissions'], static fn( array $r ): bool => null !== $r['lat'] ) )[0];
		for ( $i = 0; $i < DataController::MAX_POINTS; $i++ ) {
			$this->wpdb->insert(
				'wp_qonnect_submissions',
				[ 'kobo_id' => 900000 + $i ] + array_diff_key(
					$row,
					[
						'id'      => true,
						'kobo_id' => true,
					]
				)
			);
		}
		$html = $this->render( [ 'formId' => $form->id() ] );
		self::assertStringContainsString( 'The map shows the first 2,000 of 2,002 locations.', $html );
	}

	public function test_heights_and_links_are_clamped_and_cleaned(): void {
		$form = $this->publishedForm( F::GEO, [ 'location' ] );
		self::assertStringContainsString(
			'height:200px',
			$this->render(
				[
					'formId' => $form->id(),
					'height' => 5,
				]
			)
		);
		self::assertStringContainsString(
			'height:1200px',
			$this->render(
				[
					'formId' => $form->id(),
					'height' => 9000,
				]
			)
		);
		self::assertStringContainsString(
			'height:450px',
			$this->render(
				[
					'formId' => $form->id(),
					'height' => 'tall',
				]
			)
		);
		self::assertStringContainsString(
			'href="#bad"',
			$this->render(
				[
					'formId'   => $form->id(),
					'tableUrl' => '#"><bad',
				]
			)
		);
		self::assertStringNotContainsString(
			'javascript',
			$this->render(
				[
					'formId'   => $form->id(),
					'tableUrl' => 'javascript:alert(1)',
				]
			)
		);
	}

	public function test_tile_settings_are_validated(): void {
		self::assertSame( MapTiles::DEFAULT_URL, MapTiles::url( 'http://tiles.example/{z}/{x}/{y}.png' ), 'https only' );
		self::assertSame( MapTiles::DEFAULT_URL, MapTiles::url( 'https://tiles.example/tile.png' ), 'Needs {z}, {x}, {y}' );
		self::assertSame( MapTiles::DEFAULT_URL, MapTiles::url( 'https://tiles.example/{z}/{x}/{y}.png"onerror' ) );
		self::assertSame( 'https://tiles.example/{z}/{x}/{y}.png', MapTiles::url( 'https://tiles.example/{z}/{x}/{y}.png' ) );

		$this->options['qonnect_settings'] = [
			'map_tile_url'    => 'https://tiles.example/{z}/{x}/{y}.png',
			'map_attribution' => '&copy; Example',
		];
		self::assertSame(
			[
				'url'         => 'https://tiles.example/{z}/{x}/{y}.png',
				'attribution' => '&copy; Example',
			],
			MapTiles::current()
		);
		$this->options['qonnect_settings'] = [ 'map_attribution' => 'Mine' ];
		self::assertStringContainsString( 'OpenStreetMap', MapTiles::current()['attribution'], 'OSM tiles always keep OSM attribution' );
	}

	/**
	 * What the qonnect_map_tiles filter returns.
	 *
	 * @var mixed
	 */
	private $tiles = null;

	public function test_the_map_tiles_filter_chooses_the_provider_and_is_checked(): void {
		\Brain\Monkey\Functions\when( 'apply_filters' )->alias( fn( string $hook, $value ) => 'qonnect_map_tiles' === $hook ? $this->tiles : $value );

		$this->tiles = [
			'url'         => 'https://maps.example/{z}/{x}/{y}.png',
			'attribution' => '&copy; Example Maps',
		];
		self::assertSame( $this->tiles, MapTiles::current() );

		$this->tiles = [
			'url'         => 'http://insecure.example/{z}/{x}/{y}.png',
			'attribution' => 'Mine',
		];
		$current     = MapTiles::current();
		self::assertSame( MapTiles::DEFAULT_URL, $current['url'], 'An invalid URL falls back to OpenStreetMap' );
		self::assertStringContainsString( 'OpenStreetMap', $current['attribution'], 'with its own attribution' );

		$this->tiles = 'not an array';
		self::assertSame( MapTiles::DEFAULT_URL, MapTiles::current()['url'] );
	}
}
