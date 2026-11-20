<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Blocks;

use Brain\Monkey\Functions;
use Qonnect\Kobo\Blocks\Registrar;
use Qonnect\Kobo\Blocks\Renderers\CountRenderer;
use Qonnect\Kobo\Blocks\Renderers\FormRenderer;
use Qonnect\Kobo\Blocks\Renderers\MapRenderer;
use Qonnect\Kobo\Blocks\Renderers\TableRenderer;
use Qonnect\Kobo\Database\Transaction;
use Qonnect\Kobo\Forms\FieldPolicies;
use Qonnect\Kobo\Support\CacheVersion;
use Qonnect\Kobo\Support\ResponseCache;
use Qonnect\Kobo\Tests\Support\ArraySubmissionReader;
use Qonnect\Kobo\Tests\Support\BlockTypes;
use Qonnect\Kobo\Tests\Support\FixtureForms as F;

/**
 * [qonnect_form] and [qonnect_count] map to the same renderers as the
 * blocks.
 */
final class RegistrarTest extends BlockTestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'shortcode_atts' )->alias(
			static function ( array $defaults, array $atts ): array {
				$out = [];
				foreach ( $defaults as $key => $default ) {
					$out[ $key ] = array_key_exists( $key, $atts ) ? $atts[ $key ] : $default;
				}
				return $out;
			}
		);
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		BlockTypes::$types = [];
	}

	protected function tearDown(): void {
		BlockTypes::$types = [];
		parent::tearDown();
	}

	public function test_fr20_fr40_form_and_count_shortcodes_load_their_block_styles(): void {
		foreach ( [ 'form', 'count' ] as $block ) {
			BlockTypes::$types[ 'qonnect/' . $block ] = (object) [
				'view_script_handles' => [],
				'style_handles'       => [ 'qonnect-' . $block . '-style' ],
				'view_style_handles'  => [],
			];
		}
		$enqueued = [];
		Functions\when( 'wp_script_is' )->justReturn( false );
		Functions\when( 'wp_style_is' )->justReturn( true );
		Functions\when( 'wp_enqueue_style' )->alias(
			static function ( string $handle ) use ( &$enqueued ): void {
				$enqueued[] = $handle;
			}
		);
		$form = $this->publishedForm( F::GEO, [ 'site_name' ] );

		$this->registrar()->formShortcode( [ 'id' => (string) $form->id() ] );
		$this->registrar()->countShortcode( [ 'id' => (string) $form->id() ] );

		self::assertSame( [ 'qonnect-form-style', 'qonnect-count-style' ], $enqueued, 'Without the block stylesheet the iframe is 300px wide' );
	}

	private function registrar(): Registrar {
		$versions = new CacheVersion( $this->wpdb );
		$policies = new FieldPolicies( $this->policyRows, new Transaction( $this->wpdb ), $versions );
		return new Registrar(
			dirname( __DIR__, 4 ) . '/qonnect-for-kobotoolbox.php',
			new FormRenderer( $this->forms ),
			new CountRenderer( $this->forms, $policies, new ArraySubmissionReader( $this->submissions, $this->wpdb ), new ResponseCache( $versions ) ),
			new TableRenderer( $this->forms, $policies, new ArraySubmissionReader( $this->submissions, $this->wpdb ), new ResponseCache( $versions ) ),
			new MapRenderer( $this->forms, $policies, new ArraySubmissionReader( $this->submissions, $this->wpdb ), $this->states )
		);
	}

	public function test_qonnect_form_shortcode(): void {
		$form = $this->publishedForm( F::GROUPED, [ 'household/size' ] );
		$html = $this->registrar()->formShortcode(
			[
				'id'         => (string) $form->id(),
				'height'     => '500',
				'lang'       => 'Hausa (ha)',
				'return_url' => 'https://example.org/',
			]
		);
		self::assertStringStartsWith( '<div class="qonnect-form wp-block-qonnect-form">', $html );
		self::assertStringContainsString( 'height:500px', $html );
		self::assertStringNotContainsString( 'lang=', $html, 'Not a shortcode option' );
		self::assertStringNotContainsString( 'example.org', $html );
		self::assertSame( '', $this->registrar()->formShortcode( [ 'id' => '987654' ] ) );
		self::assertSame( '', $this->registrar()->formShortcode( '' ) );
	}

	public function test_qonnect_count_shortcode_with_filters(): void {
		$form = $this->publishedForm( F::GEO, [ 'status' ] );
		$html = $this->registrar()->countShortcode(
			[
				'id'      => (string) $form->id(),
				'filters' => 'status=broken',
				'suffix'  => 'broken',
			]
		);
		self::assertSame( '<div class="qonnect-count wp-block-qonnect-count"><p class="qonnect-count__value"><span class="qonnect-count__number">1</span> <span class="qonnect-count__suffix">broken</span></p></div>', $html );

		$this->forms->setPublished( $form->id(), false );
		self::assertSame( '', $this->registrar()->countShortcode( [ 'id' => (string) $form->id() ] ), 'FR-16: nothing public for an unpublished form' );
	}

	public function test_a_shortcode_filter_may_use_the_bare_question_name(): void {
		$form = $this->publishedForm( F::GROUPED, [ 'household/size' ] );
		$html = $this->registrar()->countShortcode(
			[
				'id'      => (string) $form->id(),
				'filters' => 'size=3',
			]
		);
		self::assertStringContainsString( '<span class="qonnect-count__number">1</span>', $html, 'size means household/size' );
	}

	public function test_an_invalid_shortcode_filter_shows_editors_why_and_visitors_nothing(): void {
		$form = $this->publishedForm( F::GEO, [ 'status' ] );
		$atts = [
			'id'      => (string) $form->id(),
			'filters' => 'caretaker_phone=+000 000 0001',
		];
		Functions\when( 'get_post' )->justReturn( new \WP_Post( (object) [ 'ID' => 42 ] ) );
		Functions\when( 'current_user_can' )->alias( static fn( string $cap, ...$args ): bool => 'edit_post' === $cap && [ 42 ] === $args );

		self::assertSame( '', $this->registrar()->countShortcode( $atts ), 'Visitors see nothing' );

		Functions\when( 'is_user_logged_in' )->justReturn( true );
		$html = $this->registrar()->countShortcode( $atts );
		self::assertStringContainsString( 'A filter is not valid or uses a field that is not shared', $html );
		self::assertStringContainsString( 'Only people who can edit this page see this notice.', $html );
		self::assertStringNotContainsString( '+000', $html, 'The notice never repeats the value' );

		Functions\when( 'current_user_can' )->justReturn( false );
		self::assertSame( '', $this->registrar()->countShortcode( $atts ), 'Logged in but not an editor of this page' );
	}

	public function test_shortcode_filters_parse_path_value_pairs(): void {
		self::assertSame(
			[
				'status'        => 'dry',
				'household/age' => 'a=b',
			],
			Registrar::shortcodeFilters( 'status=dry; household/age=a=b;;=x;novalue' )
		);
		self::assertSame( [], Registrar::shortcodeFilters( '' ) );
	}

	public function test_blocks_register_from_the_build_with_render_callbacks(): void {
		$registered = [];
		Functions\when( 'plugin_dir_path' )->alias( static fn( string $file ): string => dirname( $file ) . '/' );
		Functions\when( 'register_block_type' )->alias(
			static function ( string $path, array $args ) use ( &$registered ) {
				$registered[ basename( $path ) ] = $args['render_callback'];
				return false;
			}
		);
		$shortcodes = [];
		Functions\when( 'add_shortcode' )->alias(
			static function ( string $tag, $callback ) use ( &$shortcodes ): void {
				$shortcodes[ $tag ] = $callback[1];
			}
		);
		$registrar = $this->registrar();
		$registrar->register();

		$built = is_readable( dirname( __DIR__, 4 ) . '/build/blocks/form/block.json' );
		self::assertSame( $built ? [ 'form', 'count', 'table', 'map' ] : [], array_keys( $registered ), 'Blocks register only when built' );
		if ( $built ) {
			self::assertSame( [ $registrar, 'renderForm' ], $registered['form'] );
			self::assertSame( [ $registrar, 'renderCount' ], $registered['count'] );
			self::assertSame( [ $registrar, 'renderTable' ], $registered['table'] );
			self::assertSame( [ $registrar, 'renderMap' ], $registered['map'] );
		}
		self::assertSame(
			[
				'qonnect_form'  => 'formShortcode',
				'qonnect_count' => 'countShortcode',
				'qonnect_table' => 'tableShortcode',
				'qonnect_map'   => 'mapShortcode',
			],
			$shortcodes
		);
	}
}
