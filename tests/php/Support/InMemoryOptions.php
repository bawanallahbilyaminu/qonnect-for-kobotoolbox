<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Support;

use Brain\Monkey\Functions;

/**
 * Options and transients for unit tests: get_option/update_option against an
 * array, and transients as rows of InMemoryWpdb's options table so that
 * LIKE lookups (CacheVersion::clear) see them.
 */
trait InMemoryOptions {

	/**
	 * Options by name.
	 *
	 * @var array<string, mixed>
	 */
	protected array $options = [];

	protected function stubOptions( InMemoryWpdb $wpdb ): void {
		Functions\when( 'get_option' )->alias( fn( string $name, $fallback = false ) => array_key_exists( $name, $this->options ) ? $this->options[ $name ] : $fallback );
		Functions\when( 'update_option' )->alias(
			function ( string $name, $value ): bool {
				$this->options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			static function ( string $key ) use ( $wpdb ): bool {
				$found = false;
				foreach ( [ '_transient_' . $key, '_transient_timeout_' . $key ] as $name ) {
					foreach ( $wpdb->rows[ $wpdb->options ] ?? [] as $id => $row ) {
						if ( $name === $row['option_name'] ) {
							unset( $wpdb->rows[ $wpdb->options ][ $id ] );
							$found = true;
						}
					}
				}
				return $found;
			}
		);
	}

	protected function seedTransient( InMemoryWpdb $wpdb, string $key ): void {
		$wpdb->insert(
			$wpdb->options,
			[
				'option_name'  => '_transient_' . $key,
				'option_value' => 'cached',
			]
		);
	}

	/**
	 * Transient keys present in the options table.
	 *
	 * @return string[]
	 */
	protected function transientKeys( InMemoryWpdb $wpdb ): array {
		$keys = [];
		foreach ( $wpdb->rows[ $wpdb->options ] ?? [] as $row ) {
			if ( 0 === strpos( (string) $row['option_name'], '_transient_' ) ) {
				$keys[] = substr( (string) $row['option_name'], strlen( '_transient_' ) );
			}
		}
		sort( $keys );
		return $keys;
	}
}
