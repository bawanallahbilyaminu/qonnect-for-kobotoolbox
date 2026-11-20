<?php
/**
 * Fields chosen for a table or a map popup.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Blocks\Renderers;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Forms\FieldName;
use Qonnect\Kobo\Privacy\Allowlist;
use Qonnect\Kobo\Store\DataQuery;

/**
 * The fields a block asks for, checked against what is shared now: full
 * paths or bare question names that match exactly one shared field, plus
 * the submission time where allowed. Anything else is dropped and counted,
 * so the block shows only shared fields and can tell an editor what it left
 * out (FR-13).
 */
final class Columns {

	public const MAX = 20;

	/**
	 * Valid paths, in the order asked for.
	 *
	 * @var string[]
	 */
	public array $paths = [];

	/**
	 * How many requested fields were dropped.
	 *
	 * @var int
	 */
	public int $dropped = 0;

	/**
	 * Resolves requested fields.
	 *
	 * @param mixed     $value     Attribute: list of paths, or comma-separated.
	 * @param Allowlist $allowed   Shared fields now.
	 * @param bool      $allowTime Whether the submission time may be a column.
	 */
	public static function resolve( $value, Allowlist $allowed, bool $allowTime ): self {
		$out   = new self();
		$items = is_array( $value ) ? $value : ( is_string( $value ) ? explode( ',', $value ) : [] );
		$paths = $allowed->paths();
		foreach ( $items as $item ) {
			$key = is_string( $item ) ? trim( $item ) : '';
			if ( '' === $key ) {
				continue;
			}
			$path = $allowTime && DataQuery::SORT_TIME === $key ? $key : FieldName::resolve( $key, $paths );
			if ( null === $path || in_array( $path, $out->paths, true ) || count( $out->paths ) >= self::MAX ) {
				++$out->dropped;
				continue;
			}
			$out->paths[] = $path;
		}
		return $out;
	}
}
