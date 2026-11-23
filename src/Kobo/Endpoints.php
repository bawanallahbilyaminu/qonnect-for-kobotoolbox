<?php
/**
 * Kobo API URL builders.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Kobo;

defined( 'ABSPATH' ) || exit;

/**
 * Builds KPI API v2 URLs for one server.
 */
final class Endpoints {

	/**
	 * Normalised server base URL without trailing slash.
	 *
	 * @var string
	 */
	private string $base;

	/**
	 * Constructor.
	 *
	 * @param string $serverUrl Server base URL, e.g. https://kf.kobotoolbox.org/.
	 * @throws \InvalidArgumentException When the URL is not absolute http(s).
	 */
	public function __construct( string $serverUrl ) {
		$serverUrl = rtrim( trim( $serverUrl ), '/' );
		$parts     = wp_parse_url( $serverUrl );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) || ! in_array( strtolower( $parts['scheme'] ), [ 'http', 'https' ], true ) ) {
			throw new \InvalidArgumentException( esc_html( 'The Kobo server URL must be an absolute http(s) URL.' ) );
		}
		if ( isset( $parts['query'] ) || isset( $parts['fragment'] ) || isset( $parts['user'] ) ) {
			throw new \InvalidArgumentException( esc_html( 'The Kobo server URL must not contain credentials, a query or a fragment.' ) );
		}
		$this->base = $serverUrl;
	}

	/**
	 * Normalised base URL.
	 */
	public function base(): string {
		return $this->base;
	}

	/**
	 * Current user: GET /me/.
	 */
	public function me(): string {
		return $this->base . '/me/';
	}

	/**
	 * Asset list page: GET /api/v2/assets/?limit=&offset=[&q=asset_type:x].
	 *
	 * @param int         $limit     Page size.
	 * @param int         $offset    Offset.
	 * @param string|null $assetType Only this asset type (e.g. survey).
	 * @throws \InvalidArgumentException For a malformed asset type.
	 */
	public function assets( int $limit, int $offset, ?string $assetType = null ): string {
		$params = [
			'format' => 'json',
			'limit'  => max( 1, $limit ),
			'offset' => max( 0, $offset ),
		];
		if ( null !== $assetType ) {
			if ( 1 !== preg_match( '/^[a-z_]{1,32}$/', $assetType ) ) {
				throw new \InvalidArgumentException( esc_html( 'Invalid asset type.' ) );
			}
			// q=asset_type:survey returns surveys only.
			$params['q'] = 'asset_type:' . $assetType;
		}
		return $this->base . '/api/v2/assets/?' . $this->query( $params );
	}

	/**
	 * Asset detail: GET /api/v2/assets/{uid}/.
	 *
	 * @param string $uid Asset uid.
	 */
	public function asset( string $uid ): string {
		return $this->base . '/api/v2/assets/' . self::uid( $uid ) . '/?format=json';
	}

	/**
	 * Submission page: GET /api/v2/assets/{uid}/data/.
	 *
	 * @param string               $uid    Asset uid.
	 * @param array<string, mixed> $query  Mongo-style filter, e.g. ['_submission_time' => ['$gt' => '...']].
	 * @param int                  $start  Offset.
	 * @param int                  $limit  Page size.
	 * @param string[]             $fields Field paths to return; empty for all.
	 * @param array<string, int>   $sort   e.g. ['_submission_time' => 1].
	 */
	public function data( string $uid, array $query = [], int $start = 0, int $limit = 500, array $fields = [], array $sort = [] ): string {
		$params = [
			'format' => 'json',
			'start'  => max( 0, $start ),
			'limit'  => max( 1, $limit ),
		];
		if ( [] !== $query ) {
			$params['query'] = (string) wp_json_encode( $query );
		}
		if ( [] !== $fields ) {
			$params['fields'] = (string) wp_json_encode( array_values( $fields ) );
		}
		if ( [] !== $sort ) {
			$params['sort'] = (string) wp_json_encode( $sort );
		}
		return $this->base . '/api/v2/assets/' . self::uid( $uid ) . '/data/?' . $this->query( $params );
	}

	/**
	 * Whether a URL (e.g. a `next` link) points at this server.
	 *
	 * @param string $url URL to check.
	 */
	public function isSameServer( string $url ): bool {
		return 0 === strpos( $url, $this->base . '/' );
	}

	/**
	 * Validates an asset uid so it cannot alter the URL path.
	 *
	 * @param string $uid Asset uid.
	 * @throws \InvalidArgumentException For anything but 1-64 letters and digits.
	 */
	public static function uid( string $uid ): string {
		if ( 1 !== preg_match( '/^[A-Za-z0-9]{1,64}$/', $uid ) ) {
			throw new \InvalidArgumentException( esc_html( 'Invalid Kobo asset uid.' ) );
		}
		return $uid;
	}

	/**
	 * RFC 3986 query string.
	 *
	 * @param array<string, scalar> $params Parameters.
	 */
	private function query( array $params ): string {
		return http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
	}
}
