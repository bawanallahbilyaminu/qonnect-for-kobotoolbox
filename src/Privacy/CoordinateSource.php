<?php
/**
 * Whether stored coordinates belong to the geopoint shared now.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Privacy;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Forms\FieldPolicy;
use Qonnect\Kobo\Forms\Form;

/**
 * Stored rows carry the coordinates of the first shared geopoint at the time
 * they were written. After a change of shared fields, until the next sync
 * rewrites them, they may come from a geopoint that is no longer the shared
 * one, so maps wait (the REST route answers 409, the block shows nothing).
 */
final class CoordinateSource {

	/**
	 * Whether the stored coordinates come from the geopoint shared now.
	 *
	 * @param Form          $form    Form.
	 * @param Allowlist     $allowed Shared fields now.
	 * @param string[]|null $synced  Paths the stored rows were written with (null: never synced).
	 */
	public static function current( Form $form, Allowlist $allowed, ?array $synced ): bool {
		if ( null === $synced ) {
			return true;
		}
		$then = Allowlist::fromEffective( $form, array_fill_keys( $synced, FieldPolicy::ALLOWED ) );
		return $then->geopointPath() === $allowed->geopointPath();
	}
}
