<?php
/**
 * Map tile provider settings.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Blocks;

defined( 'ABSPATH' ) || exit;

/**
 * Where the Map block loads its tiles from (FR-42): OpenStreetMap by
 * default, with its required attribution, or the provider in
 * `qonnect_settings.map_tile_url` and `map_attribution`, and then the
 * `qonnect_map_tiles` filter. Tiles are the only third-party request a
 * Qonnect page makes (NFR-07); heavy-traffic sites should use their own
 * provider.
 */
final class MapTiles {

	public const DEFAULT_URL = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';

	/**
	 * The tile URL template and attribution HTML, both safe to hand to
	 * Leaflet.
	 *
	 * @return array{url: string, attribution: string}
	 */
	public static function current(): array {
		$settings    = get_option( 'qonnect_settings', [] );
		$settings    = is_array( $settings ) ? $settings : [];
		$url         = self::url( $settings['map_tile_url'] ?? null );
		$attribution = isset( $settings['map_attribution'] ) && is_string( $settings['map_attribution'] ) && '' !== trim( $settings['map_attribution'] ) && self::DEFAULT_URL !== $url
			? $settings['map_attribution']
			: self::defaultAttribution();

		/**
		 * The map's tile provider: an HTTPS URL template with {z}, {x} and
		 * {y}, and the provider's attribution (HTML; links allowed). An
		 * invalid URL falls back to OpenStreetMap, which always keeps its
		 * own attribution.
		 *
		 * @param array{url: string, attribution: string} $tiles Tile provider.
		 */
		$tiles = apply_filters(
			'qonnect_map_tiles',
			[
				'url'         => $url,
				'attribution' => $attribution,
			]
		);
		if ( is_array( $tiles ) ) {
			$url         = self::url( $tiles['url'] ?? null );
			$attribution = isset( $tiles['attribution'] ) && is_string( $tiles['attribution'] ) && '' !== trim( $tiles['attribution'] ) && self::DEFAULT_URL !== $url
				? $tiles['attribution']
				: self::defaultAttribution();
		}
		return [
			'url'         => $url,
			'attribution' => wp_kses(
				$attribution,
				[
					'a' => [
						'href'   => true,
						'target' => true,
						'rel'    => true,
					],
				]
			),
		];
	}

	/**
	 * A valid https template with {z}, {x} and {y}, else the default.
	 *
	 * @param mixed $value Setting.
	 */
	public static function url( $value ): string {
		if ( ! is_string( $value ) ) {
			return self::DEFAULT_URL;
		}
		$value = trim( $value );
		$ok    = 0 === strpos( $value, 'https://' ) && false !== strpos( $value, '{z}' ) && false !== strpos( $value, '{x}' ) && false !== strpos( $value, '{y}' ) && 1 !== preg_match( '/[\s"\'<>]/', $value );
		return $ok ? $value : self::DEFAULT_URL;
	}

	/**
	 * OpenStreetMap's required attribution.
	 */
	private static function defaultAttribution(): string {
		return '&copy; <a href="https://www.openstreetmap.org/copyright">' . esc_html__( 'OpenStreetMap contributors', 'qonnect-for-kobotoolbox' ) . '</a>';
	}
}
