<?php
/**
 * Resolves a field name written by a person to a shared field's path.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Forms;

defined( 'ABSPATH' ) || exit;

/**
 * The one rule for every place a person types a field (shortcode attributes
 * such as [qonnect_table fields="…"],
 * [qonnect_map geo="…" popup="…"], [qonnect_count filters="…"], and the
 * matching REST parameters):
 *
 * - a full path (`respondent/resp_sex`) that is among the candidates is used
 *   as it is;
 * - a bare question name (`resp_sex`) is used when it is the last segment of
 *   exactly one candidate path;
 * - anything else (no match, two or more matches, a partial segment, a path
 *   that is not a candidate) resolves to nothing, and the caller shows its
 *   editor notice and renders nothing for visitors.
 *
 * Candidates are always shared fields, so a name can never reach a field
 * that is not shared.
 */
final class FieldName {

	/**
	 * The candidate path a name means, or null.
	 *
	 * @param string   $name       Full path or bare question name.
	 * @param string[] $candidates Shared paths allowed here.
	 */
	public static function resolve( string $name, array $candidates ): ?string {
		$name = trim( $name );
		if ( '' === $name ) {
			return null;
		}
		if ( in_array( $name, $candidates, true ) ) {
			return $name;
		}
		if ( false !== strpos( $name, '/' ) ) {
			return null;
		}
		$matches = array_values(
			array_filter(
				$candidates,
				static fn( string $path ): bool => substr( $path, (int) strrpos( '/' . $path, '/' ) ) === $name
			)
		);
		return 1 === count( $matches ) ? $matches[0] : null;
	}
}
