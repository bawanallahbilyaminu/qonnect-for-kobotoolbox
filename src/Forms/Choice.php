<?php
/**
 * Select choice.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Forms;

defined( 'ABSPATH' ) || exit;

/**
 * One option of a select_one / select_multiple list.
 */
final class Choice {

	/**
	 * Value stored in submissions.
	 *
	 * @var string
	 */
	private string $name;

	/**
	 * Labels keyed by language (see Field::DEFAULT_LANGUAGE).
	 *
	 * @var array<string, string>
	 */
	private array $labels;

	/**
	 * Constructor.
	 *
	 * @param string                $name   Value.
	 * @param array<string, string> $labels Labels by language.
	 */
	public function __construct( string $name, array $labels ) {
		$this->name   = $name;
		$this->labels = $labels;
	}

	/**
	 * Value stored in submissions.
	 */
	public function name(): string {
		return $this->name;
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
	 * Label in a language, falling back to any label, then the value (FR-48).
	 *
	 * @param string|null $language Language key.
	 */
	public function label( ?string $language = null ): string {
		return Field::pickLabel( $this->labels, $language, $this->name );
	}

	/**
	 * Serialisable form.
	 *
	 * @return array{name: string, labels: array<string, string>}
	 */
	public function toArray(): array {
		return [
			'name'   => $this->name,
			'labels' => $this->labels,
		];
	}

	/**
	 * Rebuilds from toArray() output.
	 *
	 * @param array<mixed> $data Data.
	 */
	public static function fromArray( array $data ): self {
		return new self( (string) ( $data['name'] ?? '' ), Field::stringMap( $data['labels'] ?? [] ) );
	}
}
