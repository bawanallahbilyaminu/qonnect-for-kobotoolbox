<?php
/**
 * Form question.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Forms;

defined( 'ABSPATH' ) || exit;

/**
 * One question of a form, as shown in the Field Selector (FR-12).
 */
final class Field {

	/**
	 * Language key for labels of forms without translations.
	 */
	public const DEFAULT_LANGUAGE = 'default';

	/**
	 * Display classes the schema parser maps Kobo question types to.
	 */
	public const TYPES = [ 'text', 'integer', 'decimal', 'select_one', 'select_multiple', 'date', 'datetime', 'geopoint', 'image', 'audio', 'video', 'file', 'calculate', 'note', 'other' ];

	/**
	 * Display types that trigger a privacy warning (FR-14).
	 */
	public const SENSITIVE_TYPES = [ 'text', 'geopoint', 'image', 'audio', 'video', 'file' ];

	/**
	 * Raw Kobo types that hold locations but map to "other" (geotrace, geoshape).
	 */
	public const LOCATION_KOBO_TYPES = [ 'geotrace', 'geoshape', 'start-geopoint' ];

	/**
	 * Question names that suggest direct identifiers (FR-14).
	 */
	public const SENSITIVE_NAME_PATTERN = '/(name|phone|email|address|id|passport|nin)/i';

	/**
	 * Question name.
	 *
	 * @var string
	 */
	private string $name;

	/**
	 * Path as used in submission JSON, e.g. household/members/member_age.
	 *
	 * @var string
	 */
	private string $path;

	/**
	 * Display type, one of TYPES.
	 *
	 * @var string
	 */
	private string $type;

	/**
	 * Raw Kobo/XLSForm type, e.g. dateTime, start, select_one.
	 *
	 * @var string
	 */
	private string $koboType;

	/**
	 * Labels keyed by language.
	 *
	 * @var array<string, string>
	 */
	private array $labels;

	/**
	 * Choices for select types.
	 *
	 * @var Choice[]
	 */
	private array $choices;

	/**
	 * Choice list name for select types.
	 *
	 * @var string|null
	 */
	private ?string $listName;

	/**
	 * Path of the innermost repeat containing this field, if any.
	 *
	 * @var string|null
	 */
	private ?string $repeatPath;

	/**
	 * Constructor.
	 *
	 * @param string                $name       Name.
	 * @param string                $path       Path.
	 * @param string                $type       Display type.
	 * @param string                $koboType   Raw type.
	 * @param array<string, string> $labels     Labels.
	 * @param Choice[]              $choices    Choices.
	 * @param string|null           $listName   List name.
	 * @param string|null           $repeatPath Enclosing repeat path.
	 */
	public function __construct( string $name, string $path, string $type, string $koboType, array $labels = [], array $choices = [], ?string $listName = null, ?string $repeatPath = null ) {
		$this->name       = $name;
		$this->path       = $path;
		$this->type       = in_array( $type, self::TYPES, true ) ? $type : 'other';
		$this->koboType   = $koboType;
		$this->labels     = $labels;
		$this->choices    = $choices;
		$this->listName   = $listName;
		$this->repeatPath = $repeatPath;
	}

	/**
	 * Question name.
	 */
	public function name(): string {
		return $this->name;
	}

	/**
	 * Submission JSON path.
	 */
	public function path(): string {
		return $this->path;
	}

	/**
	 * Display type.
	 */
	public function type(): string {
		return $this->type;
	}

	/**
	 * Raw Kobo type.
	 */
	public function koboType(): string {
		return $this->koboType;
	}

	/**
	 * Labels by language.
	 *
	 * @return array<string, string>
	 */
	public function labels(): array {
		return $this->labels;
	}

	/**
	 * Label in a language with fallback to any label, then the name (FR-48).
	 *
	 * @param string|null $language Language key.
	 */
	public function label( ?string $language = null ): string {
		return self::pickLabel( $this->labels, $language, $this->name );
	}

	/**
	 * Choices.
	 *
	 * @return Choice[]
	 */
	public function choices(): array {
		return $this->choices;
	}

	/**
	 * Choice list name.
	 */
	public function listName(): ?string {
		return $this->listName;
	}

	/**
	 * Whether the field sits inside a repeat group.
	 */
	public function inRepeat(): bool {
		return null !== $this->repeatPath;
	}

	/**
	 * Path of the innermost enclosing repeat.
	 */
	public function repeatPath(): ?string {
		return $this->repeatPath;
	}

	/**
	 * 'one', 'multiple' or null.
	 */
	public function selectType(): ?string {
		if ( 'select_one' === $this->type ) {
			return 'one';
		}
		return 'select_multiple' === $this->type ? 'multiple' : null;
	}

	/**
	 * Whether the question stores no answer (notes).
	 */
	public function hasValue(): bool {
		return 'note' !== $this->type;
	}

	/**
	 * Privacy warning codes for the Field Selector (FR-14):
	 * free_text, location, media, identifier_name.
	 *
	 * @return string[]
	 */
	public function privacyWarnings(): array {
		$warnings = [];
		if ( 'text' === $this->type ) {
			$warnings[] = 'free_text';
		}
		if ( 'geopoint' === $this->type || in_array( $this->koboType, self::LOCATION_KOBO_TYPES, true ) ) {
			$warnings[] = 'location';
		}
		if ( in_array( $this->type, [ 'image', 'audio', 'video', 'file' ], true ) ) {
			$warnings[] = 'media';
		}
		if ( 1 === preg_match( self::SENSITIVE_NAME_PATTERN, $this->name ) ) {
			$warnings[] = 'identifier_name';
		}
		return $warnings;
	}

	/**
	 * Whether any privacy warning applies.
	 */
	public function isSensitive(): bool {
		return [] !== $this->privacyWarnings();
	}

	/**
	 * Serialisable form, stored in qonnect_forms.schema_json.
	 *
	 * @return array<string, mixed>
	 */
	public function toArray(): array {
		return [
			'name'        => $this->name,
			'path'        => $this->path,
			'type'        => $this->type,
			'kobo_type'   => $this->koboType,
			'labels'      => $this->labels,
			'choices'     => array_map( static fn( Choice $c ): array => $c->toArray(), $this->choices ),
			'list_name'   => $this->listName,
			'repeat_path' => $this->repeatPath,
		];
	}

	/**
	 * Rebuilds from toArray() output.
	 *
	 * @param array<mixed> $data Data.
	 */
	public static function fromArray( array $data ): self {
		$choices = [];
		foreach ( is_array( $data['choices'] ?? null ) ? $data['choices'] : [] as $choice ) {
			if ( is_array( $choice ) ) {
				$choices[] = Choice::fromArray( $choice );
			}
		}
		return new self(
			(string) ( $data['name'] ?? '' ),
			(string) ( $data['path'] ?? '' ),
			(string) ( $data['type'] ?? 'other' ),
			(string) ( $data['kobo_type'] ?? '' ),
			self::stringMap( $data['labels'] ?? [] ),
			$choices,
			isset( $data['list_name'] ) ? (string) $data['list_name'] : null,
			isset( $data['repeat_path'] ) ? (string) $data['repeat_path'] : null
		);
	}

	/**
	 * Label lookup with fallback: language, default language, first label, fallback.
	 *
	 * @param array<string, string> $labels   Labels by language.
	 * @param string|null           $language Requested language.
	 * @param string                $fallback Used when no label exists.
	 */
	public static function pickLabel( array $labels, ?string $language, string $fallback ): string {
		foreach ( [ $language, self::DEFAULT_LANGUAGE ] as $key ) {
			if ( null !== $key && isset( $labels[ $key ] ) && '' !== $labels[ $key ] ) {
				return $labels[ $key ];
			}
		}
		foreach ( $labels as $label ) {
			if ( '' !== $label ) {
				return $label;
			}
		}
		return $fallback;
	}

	/**
	 * Keeps string => string pairs.
	 *
	 * @param mixed $data Data.
	 * @return array<string, string>
	 */
	public static function stringMap( $data ): array {
		$out = [];
		if ( is_array( $data ) ) {
			foreach ( $data as $k => $v ) {
				if ( is_string( $v ) ) {
					$out[ (string) $k ] = $v;
				}
			}
		}
		return $out;
	}
}
