<?php
/**
 * Cached public responses.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Support;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Privacy\Allowlist;

/**
 * Public route responses, cached in transients by (route, arguments, the
 * form's cache version, the shared fields) for qonnect_settings.cache_ttl
 * seconds (default 300), then the `qonnect_cache_ttl` filter. A sync that changes rows bumps the version, and a
 * change of shared fields gives a different key, so neither old data nor a
 * field that stopped being shared is ever served from the cache; saving
 * policies also deletes the form's cached transients (FR-13).
 */
final class ResponseCache {

	public const DEFAULT_TTL = 300;

	/**
	 * Cache versions.
	 *
	 * @var CacheVersion
	 */
	private CacheVersion $versions;

	/**
	 * Constructor.
	 *
	 * @param CacheVersion $versions Cache versions.
	 */
	public function __construct( CacheVersion $versions ) {
		$this->versions = $versions;
	}

	/**
	 * A cached response body, or null.
	 *
	 * @param int                  $formId  Form id.
	 * @param string               $route   Route name.
	 * @param array<string, mixed> $args    Normalised arguments.
	 * @param Allowlist            $allowed Shared fields now.
	 * @return array<string, mixed>|null
	 */
	public function get( int $formId, string $route, array $args, Allowlist $allowed ): ?array {
		$value = get_transient( $this->key( $formId, $route, $args, $allowed ) );
		return is_array( $value ) ? $value : null;
	}

	/**
	 * Caches a response body.
	 *
	 * @param int                  $formId  Form id.
	 * @param string               $route   Route name.
	 * @param array<string, mixed> $args    Normalised arguments.
	 * @param Allowlist            $allowed Shared fields now.
	 * @param array<string, mixed> $body    Response body.
	 */
	public function set( int $formId, string $route, array $args, Allowlist $allowed, array $body ): void {
		set_transient( $this->key( $formId, $route, $args, $allowed ), $body, self::ttl() );
	}

	/**
	 * Seconds a response stays cached.
	 */
	public static function ttl(): int {
		$settings = get_option( 'qonnect_settings', [] );
		$ttl      = is_array( $settings ) && isset( $settings['cache_ttl'] ) && is_numeric( $settings['cache_ttl'] ) ? (int) $settings['cache_ttl'] : self::DEFAULT_TTL;

		/**
		 * Seconds a public data response stays cached (30 to 86400;
		 * default 300).
		 *
		 * @param int $ttl Seconds.
		 */
		$filtered = apply_filters( 'qonnect_cache_ttl', $ttl );
		$ttl      = is_numeric( $filtered ) ? (int) $filtered : $ttl;
		return max( 30, min( 86400, $ttl ) );
	}

	/**
	 * Transient key.
	 *
	 * @param int                  $formId  Form id.
	 * @param string               $route   Route name.
	 * @param array<string, mixed> $args    Normalised arguments.
	 * @param Allowlist            $allowed Shared fields now.
	 */
	private function key( int $formId, string $route, array $args, Allowlist $allowed ): string {
		ksort( $args );
		$hash = hash( 'sha256', (string) wp_json_encode( [ $route, $args, $this->versions->current( $formId ), $allowed->paths() ] ) );
		return CacheVersion::transientPrefix( $formId ) . substr( $hash, 0, 40 );
	}
}
