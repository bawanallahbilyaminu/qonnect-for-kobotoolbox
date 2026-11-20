<?php
/**
 * Registers the blocks and shortcodes.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Blocks;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Blocks\Renderers\CountRenderer;
use Qonnect\Kobo\Blocks\Renderers\FormRenderer;
use Qonnect\Kobo\Blocks\Renderers\MapRenderer;
use Qonnect\Kobo\Blocks\Renderers\TableRenderer;

/**
 * Dynamic blocks from build/blocks/{name}/block.json, rendered by PHP
 * renderers through render_callback (no render.php files, so the renderers
 * get their services from the plugin container), and the matching
 * shortcodes.
 */
final class Registrar {

	public const BLOCKS      = [ 'form', 'count', 'table', 'map' ];
	public const TEXT_DOMAIN = 'qonnect-for-kobotoolbox';

	/**
	 * Main plugin file.
	 *
	 * @var string
	 */
	private string $pluginFile;

	/**
	 * Form renderer.
	 *
	 * @var FormRenderer
	 */
	private FormRenderer $form;

	/**
	 * Count renderer.
	 *
	 * @var CountRenderer
	 */
	private CountRenderer $count;

	/**
	 * Table renderer.
	 *
	 * @var TableRenderer
	 */
	private TableRenderer $table;

	/**
	 * Map renderer.
	 *
	 * @var MapRenderer
	 */
	private MapRenderer $map;

	/**
	 * Whether the current REST request is the block editor's preview of one
	 * of these blocks (ServerSideRender, /wp/v2/block-renderer/qonnect/*).
	 *
	 * @var bool
	 */
	private bool $preview = false;

	/**
	 * Constructor.
	 *
	 * @param string        $pluginFile Main plugin file.
	 * @param FormRenderer  $form       Form renderer.
	 * @param CountRenderer $count      Count renderer.
	 * @param TableRenderer $table      Table renderer.
	 * @param MapRenderer   $map        Map renderer.
	 */
	public function __construct( string $pluginFile, FormRenderer $form, CountRenderer $count, TableRenderer $table, MapRenderer $map ) {
		$this->pluginFile = $pluginFile;
		$this->form       = $form;
		$this->count      = $count;
		$this->table      = $table;
		$this->map        = $map;
	}

	/**
	 * Registers blocks and shortcodes. Runs on init.
	 */
	public function register(): void {
		$build = plugin_dir_path( $this->pluginFile ) . 'build/blocks/';
		foreach ( self::BLOCKS as $name ) {
			if ( ! is_readable( $build . $name . '/block.json' ) ) {
				continue; // Not built (a development checkout without npm run build).
			}
			$type = register_block_type( $build . $name, [ 'render_callback' => [ $this, 'render' . ucfirst( $name ) ] ] );
			if ( $type instanceof \WP_Block_Type ) {
				foreach ( (array) $type->editor_script_handles as $handle ) {
					wp_set_script_translations( (string) $handle, self::TEXT_DOMAIN, plugin_dir_path( $this->pluginFile ) . 'languages' );
				}
			}
		}
		add_shortcode( 'qonnect_form', [ $this, 'formShortcode' ] );
		add_shortcode( 'qonnect_count', [ $this, 'countShortcode' ] );
		add_shortcode( 'qonnect_table', [ $this, 'tableShortcode' ] );
		add_shortcode( 'qonnect_map', [ $this, 'mapShortcode' ] );
		add_filter( 'rest_request_before_callbacks', [ $this, 'enterPreview' ], 10, 3 );
		add_filter( 'rest_request_after_callbacks', [ $this, 'leavePreview' ] );
	}

	/**
	 * Notes that the editor's block-renderer route is rendering one of these
	 * blocks. Runs on rest_request_before_callbacks.
	 *
	 * @param mixed $response Response so far (returned unchanged).
	 * @param mixed $handler  Route handler.
	 * @param mixed $request  Request.
	 * @return mixed
	 */
	public function enterPreview( $response, $handler, $request ) {
		if ( $request instanceof \WP_REST_Request && 0 === strpos( (string) $request->get_route(), '/wp/v2/block-renderer/qonnect/' ) ) {
			$this->preview = true;
		}
		return $response;
	}

	/**
	 * Ends the preview. Runs on rest_request_after_callbacks.
	 *
	 * @param mixed $response Response (returned unchanged).
	 * @return mixed
	 */
	public function leavePreview( $response ) {
		$this->preview = false;
		return $response;
	}

	/**
	 * Kobo Form block.
	 *
	 * @param array<string, mixed> $attributes Attributes.
	 */
	public function renderForm( $attributes ): string {
		return $this->form->render( is_array( $attributes ) ? $attributes : [], get_block_wrapper_attributes( [ 'class' => 'qonnect-form' ] ), $this->isEditorPreview() );
	}

	/**
	 * Submission Count block.
	 *
	 * @param array<string, mixed> $attributes Attributes.
	 */
	public function renderCount( $attributes ): string {
		return $this->count->render( is_array( $attributes ) ? $attributes : [], get_block_wrapper_attributes( [ 'class' => 'qonnect-count' ] ), $this->isEditorPreview(), self::canEditPage() );
	}

	/**
	 * Data Table block.
	 *
	 * @param array<string, mixed> $attributes Attributes.
	 */
	public function renderTable( $attributes ): string {
		return $this->table->render( is_array( $attributes ) ? $attributes : [], get_block_wrapper_attributes( [ 'class' => 'qonnect-table' ] ), $this->isEditorPreview(), self::canEditPage() );
	}

	/**
	 * Map block.
	 *
	 * @param array<string, mixed> $attributes Attributes.
	 */
	public function renderMap( $attributes ): string {
		return $this->map->render( is_array( $attributes ) ? $attributes : [], get_block_wrapper_attributes( [ 'class' => 'qonnect-map' ] ), $this->isEditorPreview(), self::canEditPage() );
	}

	/**
	 * [qonnect_table id="12" fields="district,status" per_page="20"
	 * search="yes" sort="yes" caption="…"]. Fields may be bare question
	 * names; _submission_time adds the submission time.
	 *
	 * @param array<string, string>|string $atts Shortcode attributes.
	 */
	public function tableShortcode( $atts ): string {
		$atts = shortcode_atts(
			[
				'id'       => '0',
				'fields'   => '',
				'per_page' => (string) TableRenderer::PER_PAGE_DEFAULT,
				'search'   => 'no',
				'sort'     => 'yes',
				'caption'  => '',
			],
			is_array( $atts ) ? $atts : [],
			'qonnect_table'
		);
		self::enqueueView( 'qonnect/table' );
		return $this->table->render(
			[
				'formId'     => $atts['id'],
				'fields'     => $atts['fields'],
				'perPage'    => $atts['per_page'],
				'searchable' => self::yes( $atts['search'] ),
				'sortable'   => self::yes( $atts['sort'] ),
				'caption'    => $atts['caption'],
			],
			'class="qonnect-table wp-block-qonnect-table"',
			false,
			self::canEditPage()
		);
	}

	/**
	 * [qonnect_map id="12" geo="location" popup="district,status"
	 * height="450" table_url="#data"].
	 *
	 * @param array<string, string>|string $atts Shortcode attributes.
	 */
	public function mapShortcode( $atts ): string {
		$atts = shortcode_atts(
			[
				'id'        => '0',
				'geo'       => '',
				'popup'     => '',
				'height'    => (string) MapRenderer::HEIGHT_DEFAULT,
				'table_url' => '',
			],
			is_array( $atts ) ? $atts : [],
			'qonnect_map'
		);
		self::enqueueView( 'qonnect/map' );
		return $this->map->render(
			[
				'formId'      => $atts['id'],
				'geoField'    => $atts['geo'],
				'popupFields' => $atts['popup'],
				'height'      => $atts['height'],
				'tableUrl'    => $atts['table_url'],
			],
			'class="qonnect-map wp-block-qonnect-map"',
			false,
			self::canEditPage()
		);
	}

	/**
	 * Loads a block's front-end script and styles for its shortcode (a block
	 * gets them from block.json when it is on the page).
	 *
	 * @param string $name Block name.
	 */
	public static function enqueueView( string $name ): void {
		$type = \WP_Block_Type_Registry::get_instance()->get_registered( $name );
		if ( null === $type ) {
			return;
		}
		foreach ( array_merge( (array) $type->view_script_handles, (array) $type->style_handles, (array) $type->view_style_handles ) as $handle ) {
			if ( wp_script_is( (string) $handle, 'registered' ) ) {
				wp_enqueue_script( (string) $handle );
			}
			if ( wp_style_is( (string) $handle, 'registered' ) ) {
				wp_enqueue_style( (string) $handle );
			}
		}
	}

	/**
	 * A yes/no shortcode attribute.
	 *
	 * @param string $value Attribute.
	 */
	public static function yes( string $value ): bool {
		return in_array( strtolower( trim( $value ) ), [ '1', 'yes', 'true', 'on' ], true );
	}

	/**
	 * [qonnect_form id="12" height="800" width="100%" loading_text="…"
	 * unavailable_message="…"].
	 *
	 * @param array<string, string>|string $atts Shortcode attributes.
	 */
	public function formShortcode( $atts ): string {
		$atts = shortcode_atts(
			[
				'id'                  => '0',
				'height'              => (string) FormRenderer::HEIGHT_DEFAULT,
				'width'               => FormRenderer::WIDTH_DEFAULT,
				'loading_text'        => '',
				'unavailable_message' => '',
			],
			is_array( $atts ) ? $atts : [],
			'qonnect_form'
		);
		self::enqueueView( 'qonnect/form' ); // The frame's styles (full width, height).
		return $this->form->render(
			[
				'formId'             => $atts['id'],
				'height'             => $atts['height'],
				'width'              => $atts['width'],
				'loadingText'        => $atts['loading_text'],
				'unavailableMessage' => $atts['unavailable_message'],
			],
			'class="qonnect-form wp-block-qonnect-form"',
			false
		);
	}

	/**
	 * [qonnect_count id="12" filters="status=dry;district=north" label="…"
	 * prefix="…" suffix="…"].
	 *
	 * @param array<string, string>|string $atts Shortcode attributes.
	 */
	public function countShortcode( $atts ): string {
		$atts = shortcode_atts(
			[
				'id'      => '0',
				'filters' => '',
				'label'   => '',
				'prefix'  => '',
				'suffix'  => '',
			],
			is_array( $atts ) ? $atts : [],
			'qonnect_count'
		);
		self::enqueueView( 'qonnect/count' );
		return $this->count->render(
			[
				'formId'  => $atts['id'],
				'filters' => self::shortcodeFilters( $atts['filters'] ),
				'label'   => $atts['label'],
				'prefix'  => $atts['prefix'],
				'suffix'  => $atts['suffix'],
			],
			'class="qonnect-count wp-block-qonnect-count"',
			false,
			self::canEditPage()
		);
	}

	/**
	 * "path=value;path=value" to an array (the value may contain "=").
	 *
	 * @param string $value Shortcode attribute.
	 * @return array<string, string>
	 */
	public static function shortcodeFilters( string $value ): array {
		$out = [];
		foreach ( explode( ';', $value ) as $pair ) {
			$parts = explode( '=', $pair, 2 );
			if ( 2 === count( $parts ) && '' !== trim( $parts[0] ) ) {
				$out[ trim( $parts[0] ) ] = trim( $parts[1] );
			}
		}
		return $out;
	}

	/**
	 * Whether a block is being rendered for the block editor's preview, for
	 * someone who may edit posts (the route checks that too).
	 */
	public function isEditorPreview(): bool {
		return $this->preview && current_user_can( 'edit_posts' );
	}

	/**
	 * Whether the viewer of the live page is logged in and may edit the post
	 * being shown, so a block can say why it shows nothing.
	 */
	public static function canEditPage(): bool {
		if ( ! is_user_logged_in() ) {
			return false;
		}
		$post = get_post();
		return $post instanceof \WP_Post && current_user_can( 'edit_post', $post->ID );
	}
}
