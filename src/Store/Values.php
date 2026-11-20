<?php
/**
 * Reading one path from filtered answers.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Store;

defined( 'ABSPATH' ) || exit;

/**
 * A path's value in (possibly nested) answers that were already filtered by
 * the allowlist: a question inside a repeat gives the list of its answers
 * across the items. Shared by the REST routes and the block renderers.
 */
final class Values {

	/**
	 * The value at a path, a list for a question inside a repeat, or null.
	 *
	 * @param array<string, mixed> $data Filtered answers.
	 * @param string               $path Path.
	 * @return mixed
	 */
	public static function at( array $data, string $path ) {
		if ( array_key_exists( $path, $data ) && ! is_array( $data[ $path ] ) ) {
			return $data[ $path ];
		}
		foreach ( $data as $key => $value ) {
			if ( is_array( $value ) && 0 === strpos( $path, $key . '/' ) ) {
				$list = [];
				foreach ( $value as $item ) {
					if ( is_array( $item ) ) {
						$found = self::at( $item, $path );
						foreach ( is_array( $found ) ? $found : [ $found ] as $one ) {
							if ( null !== $one ) {
								$list[] = $one;
							}
						}
					}
				}
				return $list;
			}
		}
		return null;
	}
}
