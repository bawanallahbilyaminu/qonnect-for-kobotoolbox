<?php
/**
 * The fields of a form that may be stored.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Privacy;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Forms\Field;
use Qonnect\Kobo\Forms\FieldPolicies;
use Qonnect\Kobo\Forms\FieldPolicy;
use Qonnect\Kobo\Forms\Form;

/**
 * Shared (Allowed) value fields of one form, from its effective policies
 * (FR-13). Everything else is Blocked: fields without a policy,
 * Blocked fields, orphaned policies (their fields are no longer in the form)
 * and every Kobo key that is not a form field (`_geolocation`,
 * `_attachments`, `_submitted_by`, `meta/rootUuid`, ...).
 *
 * System values the sync needs (`_id`, `_uuid`, `_submission_time`) and the
 * validation status code are read separately into their own columns
 * (FR-32); they are never part of the stored answers.
 */
final class Allowlist {

	/**
	 * Field types the sync also copies into qonnect_submission_values, for
	 * filters and summary counts.
	 */
	public const INDEXED_TYPES = [ 'select_one', 'integer', 'decimal', 'date' ];

	/**
	 * Kobo keys requested with `fields` whatever is shared; the sync needs
	 * them (FR-32). Kobo adds `_uuid`, `meta/rootUuid` and
	 * `_validation_status` anyway; the filter drops what is not
	 * stored.
	 */
	public const SYSTEM_KEYS = [ '_id', '_uuid', '_submission_time', '_validation_status' ];

	/**
	 * Shared fields by path, in form order.
	 *
	 * @var array<string, Field>
	 */
	private array $fields;

	/**
	 * Constructor; use fromEffective().
	 *
	 * @param array<string, Field> $fields Shared fields by path.
	 */
	private function __construct( array $fields ) {
		$this->fields = $fields;
	}

	/**
	 * From a form and its effective policies (FieldPolicies::effective()).
	 * Only current value fields whose policy is Allowed are shared.
	 *
	 * @param Form                  $form      Form.
	 * @param array<string, string> $effective Effective policy by path.
	 */
	public static function fromEffective( Form $form, array $effective ): self {
		$shared = [];
		foreach ( FieldPolicies::valueFields( $form ) as $path => $field ) {
			if ( FieldPolicy::ALLOWED === ( $effective[ $path ] ?? FieldPolicy::BLOCKED ) ) {
				$shared[ $path ] = $field;
			}
		}
		return new self( $shared );
	}

	/**
	 * Nothing shared.
	 */
	public static function none(): self {
		return new self( [] );
	}

	/**
	 * Shared paths, sorted (a stable fingerprint of what is stored).
	 *
	 * @return string[]
	 */
	public function paths(): array {
		$paths = array_map( 'strval', array_keys( $this->fields ) );
		sort( $paths, SORT_STRING );
		return $paths;
	}

	/**
	 * Whether a path is shared.
	 *
	 * @param string $path Field path.
	 */
	public function allows( string $path ): bool {
		return isset( $this->fields[ $path ] );
	}

	/**
	 * The shared field at a path, or null when it is not shared.
	 *
	 * @param string $path Field path.
	 */
	public function field( string $path ): ?Field {
		return $this->fields[ $path ] ?? null;
	}

	/**
	 * Whether any shared field lies under this key (a group or repeat path).
	 *
	 * @param string $key Record key.
	 */
	public function allowsBelow( string $key ): bool {
		$prefix = $key . '/';
		foreach ( array_keys( $this->fields ) as $path ) {
			if ( 0 === strpos( (string) $path, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The `fields` to request from Kobo.
	 *
	 * Full paths work for questions outside repeats. A question
	 * inside a repeat cannot be requested by its own path, but the repeat
	 * can, by its path, and then comes back whole. Kobo nests a
	 * repeat inside its outer repeat, and a group path matches nothing, so
	 * every prefix of a shared field's repeat path is requested: the
	 * outermost repeat among them returns the data, the others are inert.
	 * The filter keeps only shared questions either way.
	 *
	 * @return string[]
	 */
	public function requestFields(): array {
		$plain     = [];
		$repeatTop = [];
		foreach ( $this->fields as $path => $field ) {
			$repeat = $field->repeatPath();
			if ( null === $repeat ) {
				$plain[] = (string) $path;
				continue;
			}
			$prefix = '';
			foreach ( explode( '/', $repeat ) as $segment ) {
				$prefix               = '' === $prefix ? $segment : $prefix . '/' . $segment;
				$repeatTop[ $prefix ] = true;
			}
		}
		$paths = array_merge( $plain, array_map( 'strval', array_keys( $repeatTop ) ) );
		sort( $paths, SORT_STRING );
		return array_values( array_merge( self::SYSTEM_KEYS, array_unique( $paths ) ) );
	}

	/**
	 * The first shared geopoint outside a repeat, whose own answer fills the
	 * lat/lng columns (never Kobo's `_geolocation`, which copies the form's
	 * first geopoint whether or not it is shared).
	 */
	public function geopointPath(): ?string {
		foreach ( $this->fields as $path => $field ) {
			if ( 'geopoint' === $field->type() && ! $field->inRepeat() ) {
				return (string) $path;
			}
		}
		return null;
	}

	/**
	 * Shared fields outside repeats whose answers are indexed.
	 *
	 * @return string[]
	 */
	public function indexedPaths(): array {
		$out = [];
		foreach ( $this->fields as $path => $field ) {
			if ( in_array( $field->type(), self::INDEXED_TYPES, true ) && ! $field->inRepeat() ) {
				$out[] = (string) $path;
			}
		}
		return $out;
	}
}
