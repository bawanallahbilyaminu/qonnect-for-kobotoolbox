<?php
/**
 * What changed in a form between two imports.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Forms;

defined( 'ABSPATH' ) || exit;

/**
 * Compares the value fields of two snapshots by path. A field is "changed"
 * when its type, Kobo type, repeat, choice list, choices or labels differ;
 * "newly sensitive" when it gained a privacy warning.
 */
final class SchemaDiff {

	/**
	 * Added paths.
	 *
	 * @var string[]
	 */
	private array $added;

	/**
	 * Removed paths.
	 *
	 * @var string[]
	 */
	private array $removed;

	/**
	 * What changed, by path.
	 *
	 * @var array<string, string[]>
	 */
	private array $changed;

	/**
	 * Paths that gained a privacy warning.
	 *
	 * @var string[]
	 */
	private array $newlySensitive;

	/**
	 * Constructor.
	 *
	 * @param string[]                $added          Added paths.
	 * @param string[]                $removed        Removed paths.
	 * @param array<string, string[]> $changed        What changed, by path.
	 * @param string[]                $newlySensitive Paths that gained a warning.
	 */
	public function __construct( array $added, array $removed, array $changed, array $newlySensitive ) {
		$this->added          = $added;
		$this->removed        = $removed;
		$this->changed        = $changed;
		$this->newlySensitive = $newlySensitive;
	}

	/**
	 * Compares two field lists (notes are ignored: they carry no values).
	 *
	 * @param Field[] $before Fields of the previous snapshot (empty for a first import).
	 * @param Field[] $after  Fields of the new snapshot.
	 */
	public static function compare( array $before, array $after ): self {
		$old = self::byPath( $before );
		$new = self::byPath( $after );

		$changed   = [];
		$sensitive = [];
		foreach ( array_intersect_key( $new, $old ) as $path => $field ) {
			$what = self::differences( $old[ $path ], $field );
			if ( [] !== $what ) {
				$changed[ (string) $path ] = $what;
			}
			if ( [] !== array_diff( $field->privacyWarnings(), $old[ $path ]->privacyWarnings() ) ) {
				$sensitive[] = (string) $path;
			}
		}
		return new self(
			array_map( 'strval', array_keys( array_diff_key( $new, $old ) ) ),
			array_map( 'strval', array_keys( array_diff_key( $old, $new ) ) ),
			$changed,
			$sensitive
		);
	}

	/**
	 * Paths added by the new snapshot.
	 *
	 * @return string[]
	 */
	public function added(): array {
		return $this->added;
	}

	/**
	 * Paths no longer in the form.
	 *
	 * @return string[]
	 */
	public function removed(): array {
		return $this->removed;
	}

	/**
	 * What changed, by path.
	 *
	 * @return array<string, string[]>
	 */
	public function changed(): array {
		return $this->changed;
	}

	/**
	 * Paths that gained a privacy warning.
	 *
	 * @return string[]
	 */
	public function newlySensitive(): array {
		return $this->newlySensitive;
	}

	/**
	 * Value fields keyed by path.
	 *
	 * @param Field[] $fields Fields.
	 * @return array<string, Field>
	 */
	private static function byPath( array $fields ): array {
		$out = [];
		foreach ( $fields as $field ) {
			if ( $field->hasValue() ) {
				$out[ $field->path() ] = $field;
			}
		}
		return $out;
	}

	/**
	 * Aspects in which two versions of a field differ.
	 *
	 * @param Field $a Before.
	 * @param Field $b After.
	 * @return string[]
	 */
	private static function differences( Field $a, Field $b ): array {
		$what = [];
		if ( $a->type() !== $b->type() ) {
			$what[] = 'type';
		}
		if ( $a->koboType() !== $b->koboType() ) {
			$what[] = 'kobo_type';
		}
		if ( $a->repeatPath() !== $b->repeatPath() ) {
			$what[] = 'repeat';
		}
		if ( $a->listName() !== $b->listName() || self::choiceNames( $a ) !== self::choiceNames( $b ) ) {
			$what[] = 'choices';
		}
		if ( $a->labels() !== $b->labels() ) {
			$what[] = 'labels';
		}
		return $what;
	}

	/**
	 * Choice names of a field.
	 *
	 * @param Field $field Field.
	 * @return string[]
	 */
	private static function choiceNames( Field $field ): array {
		return array_map( static fn( Choice $c ): string => $c->name(), $field->choices() );
	}
}
