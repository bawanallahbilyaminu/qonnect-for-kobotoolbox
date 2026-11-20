<?php
/**
 * Kobo Form block and [qonnect_form] output.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Blocks\Renderers;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Forms\Form;
use Qonnect\Kobo\Forms\FormRepository;

/**
 * Embeds a registered form's Enketo page (FR-20, FR-21, FR-22, FR-25).
 *
 * - A fixed height set by the administrator, with the iframe's own
 *   scrollbar for longer forms, and an "Open the form in a new tab" link to
 *   Kobo's normal form address (the iframe address when none is stored).
 * - The block has no language or return-page setting. Nothing listens for
 *   messages from the iframe (Enketo sends none), so there is no front-end
 *   script.
 * - Reads the stored form only: no Kobo request on a page view (FR-47).
 * - A missing or unpublished form renders nothing for visitors (FR-16); in
 *   the editor preview a short notice says why.
 * - A form that is not deployed shows the configurable unavailable message.
 * - The FR-25 login warning is for the editor only (the block's edit UI).
 * - Extra query arguments for the form's address come from the
 *   `qonnect_form_embed_args` filter (none by default). They are
 *   percent-encoded and added to the iframe and to the new-tab link, and
 *   left out of the block editor's preview.
 */
final class FormRenderer {

	public const HEIGHT_DEFAULT = 800;
	public const HEIGHT_MIN     = 200;
	public const HEIGHT_MAX     = 3000;
	public const WIDTH_DEFAULT  = '100%';

	/**
	 * Form storage.
	 *
	 * @var FormRepository
	 */
	private FormRepository $forms;

	/**
	 * Constructor.
	 *
	 * @param FormRepository $forms Form storage.
	 */
	public function __construct( FormRepository $forms ) {
		$this->forms = $forms;
	}

	/**
	 * HTML for these attributes.
	 *
	 * @param array<string, mixed> $attributes Block attributes (formId, height, width, loadingText, unavailableMessage).
	 * @param string               $wrapper    Wrapper attributes, already escaped (get_block_wrapper_attributes()).
	 * @param bool                 $preview    Whether this is the block editor's preview.
	 */
	public function render( array $attributes, string $wrapper, bool $preview ): string {
		$form = $this->forms->find( self::int( $attributes['formId'] ?? 0 ) );
		if ( null === $form ) {
			return $preview ? Notice::html( __( 'This form is no longer registered on this site. Choose another form.', 'qonnect-for-kobotoolbox' ), $wrapper ) : '';
		}
		if ( ! $form->published() ) {
			return $preview ? Notice::html( __( 'This form is not published, so visitors see nothing here. Publish it under Qonnect, Forms.', 'qonnect-for-kobotoolbox' ), $wrapper ) : '';
		}
		$url = $form->enketoUrl();
		if ( ! $form->deployed() || null === $url || ! self::isHttpUrl( $url ) ) {
			$message = self::text( $attributes['unavailableMessage'] ?? '' );
			return sprintf(
				'<div %s><p class="qonnect-form__unavailable">%s</p></div>',
				$wrapper,
				esc_html( '' !== $message ? $message : __( 'This form is not available right now.', 'qonnect-for-kobotoolbox' ) )
			);
		}

		$height  = self::height( $attributes['height'] ?? null );
		$width   = self::width( $attributes['width'] ?? null );
		$link    = $form->formUrl();
		$link    = null !== $link && self::isHttpUrl( $link ) ? $link : $url;
		$params  = $preview ? [] : self::embedArgs( $form );
		$url     = self::withQuery( $url, $params );
		$link    = self::withQuery( $link, $params );
		$loading = self::text( $attributes['loadingText'] ?? '' );
		$allow   = self::allow( $form );

		return sprintf(
			'<div %1$s><div class="qonnect-form__frame" style="%2$s"><p class="qonnect-form__loading" aria-hidden="true">%3$s</p><iframe class="qonnect-form__iframe" src="%4$s" title="%5$s" style="height:%6$dpx" loading="lazy" referrerpolicy="strict-origin-when-cross-origin"%7$s></iframe></div><p class="qonnect-form__open"><a href="%10$s" target="_blank" rel="noopener noreferrer">%8$s<span class="screen-reader-text"> %9$s</span></a></p></div>',
			$wrapper,
			esc_attr( sprintf( 'height:%dpx;max-width:%s', $height, $width ) ),
			esc_html( '' !== $loading ? $loading : __( 'Loading the form…', 'qonnect-for-kobotoolbox' ) ),
			esc_url( $url, [ 'http', 'https' ] ),
			/* translators: %s: form name. */
			esc_attr( sprintf( __( 'Form: %s', 'qonnect-for-kobotoolbox' ), $form->name() ) ),
			$height,
			'' === $allow ? '' : ' allow="' . esc_attr( $allow ) . '"',
			esc_html__( 'Open the form in a new tab', 'qonnect-for-kobotoolbox' ),
			esc_html__( '(opens in a new tab)', 'qonnect-for-kobotoolbox' ),
			esc_url( $link, [ 'http', 'https' ] )
		);
	}

	/**
	 * Extra query arguments for the embedded form's address: the
	 * `qonnect_form_embed_args` filter, keeping string keys and scalar
	 * values only.
	 *
	 * @param Form $form Form.
	 * @return array<string, string>
	 */
	public static function embedArgs( Form $form ): array {
		/**
		 * Extra query arguments for the embedded form's address (the iframe
		 * and the new-tab link), for example Enketo `d[/root/question]`
		 * values. Keys and values are percent-encoded when added.
		 *
		 * @param array<string, string> $args Arguments (none by default).
		 * @param Form                  $form The form.
		 */
		$args = apply_filters( 'qonnect_form_embed_args', [], $form );
		$out  = [];
		foreach ( is_array( $args ) ? $args : [] as $key => $value ) {
			if ( is_string( $key ) && '' !== $key && is_scalar( $value ) ) {
				$out[ $key ] = (string) $value;
			}
		}
		return $out;
	}

	/**
	 * A URL with query parameters added, each key and value percent-encoded
	 * (so a value cannot add a parameter or break out of the attribute),
	 * before any `#fragment`.
	 *
	 * @param string                $url    URL.
	 * @param array<string, string> $params Unencoded parameters.
	 */
	public static function withQuery( string $url, array $params ): string {
		if ( [] === $params ) {
			return $url;
		}
		$pairs = [];
		foreach ( $params as $key => $value ) {
			$pairs[] = rawurlencode( (string) $key ) . '=' . rawurlencode( $value );
		}
		$hash     = strpos( $url, '#' );
		$fragment = false === $hash ? '' : substr( $url, $hash );
		$base     = false === $hash ? $url : substr( $url, 0, $hash );
		return $base . ( false === strpos( $base, '?' ) ? '?' : '&' ) . implode( '&', $pairs ) . $fragment;
	}

	/**
	 * Height in pixels, clamped; the default when missing or not a number.
	 *
	 * @param mixed $value Attribute value.
	 */
	public static function height( $value ): int {
		return is_numeric( $value ) ? max( self::HEIGHT_MIN, min( self::HEIGHT_MAX, (int) $value ) ) : self::HEIGHT_DEFAULT;
	}

	/**
	 * Width as "NNNpx" or "NN%"; 100% otherwise.
	 *
	 * @param mixed $value Attribute value.
	 */
	public static function width( $value ): string {
		$value = is_string( $value ) ? trim( $value ) : '';
		if ( 1 === preg_match( '/^(\d{1,4})px$/', $value, $m ) && (int) $m[1] >= 200 ) {
			return $value;
		}
		if ( 1 === preg_match( '/^(\d{1,3})%$/', $value, $m ) && (int) $m[1] >= 10 && (int) $m[1] <= 100 ) {
			return $value;
		}
		return self::WIDTH_DEFAULT;
	}

	/**
	 * Permissions the form's questions need inside the iframe (the browser
	 * still asks the visitor): location for geopoint, geotrace and geoshape,
	 * camera and microphone for media questions.
	 *
	 * @param Form $form Form.
	 */
	private static function allow( Form $form ): string {
		$types = array_map( static fn( $f ): string => $f->type(), $form->fields() );
		$allow = [];
		if ( [] !== array_intersect( $types, [ 'geopoint', 'geotrace', 'geoshape' ] ) ) {
			$allow[] = 'geolocation';
		}
		if ( [] !== array_intersect( $types, [ 'image', 'video' ] ) ) {
			$allow[] = 'camera';
		}
		if ( [] !== array_intersect( $types, [ 'audio', 'video' ] ) ) {
			$allow[] = 'microphone';
		}
		return implode( '; ', $allow );
	}

	/**
	 * Whether a URL is http(s).
	 *
	 * @param string $url URL.
	 */
	private static function isHttpUrl( string $url ): bool {
		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		return is_string( $scheme ) && in_array( strtolower( $scheme ), [ 'http', 'https' ], true );
	}

	/**
	 * A string attribute, trimmed.
	 *
	 * @param mixed $value Attribute value.
	 */
	private static function text( $value ): string {
		return is_string( $value ) ? trim( $value ) : '';
	}

	/**
	 * An integer attribute.
	 *
	 * @param mixed $value Attribute value.
	 */
	private static function int( $value ): int {
		return is_numeric( $value ) ? (int) $value : 0;
	}
}
