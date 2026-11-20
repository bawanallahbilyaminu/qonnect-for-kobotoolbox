<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Support;

use Brain\Monkey\Functions;

/**
 * get_transient/set_transient for unit tests. Each transient is also a row
 * of InMemoryWpdb's options table, so CacheVersion::clear() finds it and
 * InMemoryOptions' delete_transient removes it. Use with InMemoryOptions.
 */
trait InMemoryTransients {

	/**
	 * Transient values by key.
	 *
	 * @var array<string, mixed>
	 */
	protected array $transients = [];

	protected function stubTransients( InMemoryWpdb $wpdb ): void {
		Functions\when( 'get_transient' )->alias(
			function ( string $key ) use ( $wpdb ) {
				foreach ( $wpdb->rows[ $wpdb->options ] ?? [] as $row ) {
					if ( '_transient_' . $key === $row['option_name'] ) {
						return $this->transients[ $key ] ?? false;
					}
				}
				return false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			function ( string $key, $value ) use ( $wpdb ): bool {
				$exists = false;
				foreach ( $wpdb->rows[ $wpdb->options ] ?? [] as $row ) {
					$exists = $exists || '_transient_' . $key === $row['option_name'];
				}
				if ( ! $exists ) {
					$wpdb->insert(
						$wpdb->options,
						[
							'option_name'  => '_transient_' . $key,
							'option_value' => 'cached',
						]
					);
				}
				$this->transients[ $key ] = $value;
				return true;
			}
		);
	}
}
