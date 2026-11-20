<?php
/**
 * Per-form display settings.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Forms;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Sync\Scheduler;

/**
 * FR-15 display options stored in qonnect_forms.settings_json: label
 * language, date format and number format; and FR-51's minimum group size,
 * the k below which a group is merged into "Other" (default 5; it
 * protects every aggregate); FR-50's aggregate only; and FR-30's sync
 * interval (Scheduler::RECURRENCES, hourly by default). Other keys in
 * settings_json are kept untouched when these are saved.
 *
 * Formats are chosen from fixed lists rather than free strings, so blocks
 * can rely on them and no format string reaches output unchecked.
 */
final class FormSettings {

	/**
	 * "site" follows Settings → General.
	 */
	public const DATE_FORMATS = [ 'site', 'Y-m-d', 'd/m/Y', 'm/d/Y', 'j F Y' ];

	/**
	 * "site" follows the WordPress locale (number_format_i18n). The others
	 * name the thousands and decimal separators.
	 */
	public const NUMBER_FORMATS = [ 'site', 'plain', 'comma_dot', 'dot_comma', 'space_comma' ];

	public const KEYS = [ 'label_language', 'date_format', 'number_format', 'min_group_size', 'aggregate_only', 'sync_interval' ];

	/**
	 * FR-51 minimum group size: default and the range that can be stored (0
	 * is off). The privacy rules set the lowest value an administrator may
	 * choose (StrictRules: 5 unless a filter lowers it).
	 */
	public const MIN_GROUP_DEFAULT = 5;
	public const MIN_GROUP_LOWEST  = 0;
	public const MIN_GROUP_HIGHEST = 100;

	/**
	 * Label language key, or null for the form's default language.
	 *
	 * @var string|null
	 */
	private ?string $labelLanguage;

	/**
	 * One of DATE_FORMATS.
	 *
	 * @var string
	 */
	private string $dateFormat;

	/**
	 * One of NUMBER_FORMATS.
	 *
	 * @var string
	 */
	private string $numberFormat;

	/**
	 * Minimum group size (k), MIN_GROUP_LOWEST to MIN_GROUP_HIGHEST; 0 is off.
	 *
	 * @var int
	 */
	private int $minGroupSize;

	/**
	 * FR-50 aggregate only: the form's data leaves the site only as summary
	 * counts. Enforced from its stored value.
	 *
	 * @var bool
	 */
	private bool $aggregateOnly = false;

	/**
	 * FR-30: how often the form is synced, a Scheduler::RECURRENCES name.
	 *
	 * @var string
	 */
	private string $syncInterval = Scheduler::DEFAULT_RECURRENCE;

	/**
	 * Constructor.
	 *
	 * @param string|null $labelLanguage Label language key.
	 * @param string      $dateFormat    Date format key.
	 * @param string      $numberFormat  Number format key.
	 * @param int         $minGroupSize  Minimum group size.
	 */
	public function __construct( ?string $labelLanguage = null, string $dateFormat = 'site', string $numberFormat = 'site', int $minGroupSize = self::MIN_GROUP_DEFAULT ) {
		$this->labelLanguage = $labelLanguage;
		$this->dateFormat    = $dateFormat;
		$this->numberFormat  = $numberFormat;
		$this->minGroupSize  = self::validMinGroup( $minGroupSize ) ? $minGroupSize : self::MIN_GROUP_DEFAULT;
	}

	/**
	 * Whether a value is an allowed minimum group size.
	 *
	 * @param mixed $value Value.
	 */
	public static function validMinGroup( $value ): bool {
		if ( is_string( $value ) && 1 === preg_match( '/^\d{1,3}$/', $value ) ) {
			$value = (int) $value;
		}
		return is_int( $value ) && $value >= self::MIN_GROUP_LOWEST && $value <= self::MIN_GROUP_HIGHEST;
	}

	/**
	 * Minimum group size (k) for aggregates of this form.
	 */
	public function minGroupSize(): int {
		return $this->minGroupSize;
	}

	/**
	 * Whether the form is aggregate only (FR-50).
	 */
	public function aggregateOnly(): bool {
		return $this->aggregateOnly;
	}

	/**
	 * How often the form is synced (FR-30): a Scheduler::RECURRENCES name.
	 */
	public function syncInterval(): string {
		return $this->syncInterval;
	}

	/**
	 * Whether a value is a sync interval the scheduler knows.
	 *
	 * @param mixed $value Value.
	 */
	public static function validSyncInterval( $value ): bool {
		return is_string( $value ) && isset( Scheduler::RECURRENCES[ $value ] );
	}

	/**
	 * A stored or sent yes/no value, or null when it is neither.
	 *
	 * @param mixed $value Value.
	 */
	private static function flag( $value ): ?bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( in_array( $value, [ 1, '1', 'true' ], true ) ) {
			return true;
		}
		if ( in_array( $value, [ 0, '0', 'false', '' ], true ) ) {
			return false;
		}
		return null;
	}

	/**
	 * From stored settings; unknown or invalid values fall back to defaults.
	 *
	 * @param array<string, mixed> $stored settings_json.
	 */
	public static function fromArray( array $stored ): self {
		$language                = isset( $stored['label_language'] ) && is_string( $stored['label_language'] ) && '' !== $stored['label_language'] ? $stored['label_language'] : null;
		$date                    = isset( $stored['date_format'] ) && in_array( $stored['date_format'], self::DATE_FORMATS, true ) ? (string) $stored['date_format'] : 'site';
		$number                  = isset( $stored['number_format'] ) && in_array( $stored['number_format'], self::NUMBER_FORMATS, true ) ? (string) $stored['number_format'] : 'site';
		$k                       = isset( $stored['min_group_size'] ) && self::validMinGroup( $stored['min_group_size'] ) ? (int) $stored['min_group_size'] : self::MIN_GROUP_DEFAULT;
		$settings                = new self( $language, $date, $number, $k );
		$settings->aggregateOnly = true === self::flag( $stored['aggregate_only'] ?? false );
		$settings->syncInterval  = self::validSyncInterval( $stored['sync_interval'] ?? null ) ? (string) $stored['sync_interval'] : Scheduler::DEFAULT_RECURRENCE;
		return $settings;
	}

	/**
	 * Applies changes for a form, validating each key.
	 *
	 * @param array<string, mixed> $changes Changed keys (others unchanged).
	 * @param string[]             $languages The form's language keys.
	 * @throws SettingRejected For an unknown key or an invalid value.
	 */
	public function with( array $changes, array $languages ): self {
		$copy = clone $this;
		foreach ( $changes as $key => $value ) {
			switch ( $key ) {
				case 'label_language':
					if ( null === $value || '' === $value ) {
						$copy->labelLanguage = null;
					} elseif ( is_string( $value ) && in_array( $value, $languages, true ) ) {
						$copy->labelLanguage = $value;
					} else {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a setting key and its allowed values for the REST layer, not output.
						throw new SettingRejected( 'label_language', $languages );
					}
					break;
				case 'date_format':
					if ( ! is_string( $value ) || ! in_array( $value, self::DATE_FORMATS, true ) ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a setting key and its allowed values for the REST layer, not output.
						throw new SettingRejected( 'date_format', self::DATE_FORMATS );
					}
					$copy->dateFormat = $value;
					break;
				case 'number_format':
					if ( ! is_string( $value ) || ! in_array( $value, self::NUMBER_FORMATS, true ) ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a setting key and its allowed values for the REST layer, not output.
						throw new SettingRejected( 'number_format', self::NUMBER_FORMATS );
					}
					$copy->numberFormat = $value;
					break;
				case 'min_group_size':
					if ( ! self::validMinGroup( $value ) ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a setting key and its allowed range for the REST layer, not output.
						throw new SettingRejected( 'min_group_size', [ (string) self::MIN_GROUP_LOWEST, (string) self::MIN_GROUP_HIGHEST ] );
					}
					$copy->minGroupSize = (int) $value;
					break;
				case 'aggregate_only':
					$flag = self::flag( $value );
					if ( null === $flag ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a setting key and its allowed values for the REST layer, not output.
						throw new SettingRejected( 'aggregate_only', [ 'true', 'false' ] );
					}
					$copy->aggregateOnly = $flag;
					break;
				case 'sync_interval':
					if ( ! self::validSyncInterval( $value ) ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a setting key and its allowed values for the REST layer, not output.
						throw new SettingRejected( 'sync_interval', array_keys( Scheduler::RECURRENCES ) );
					}
					$copy->syncInterval = (string) $value;
					break;
				default:
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a setting key and its allowed values for the REST layer, not output.
					throw new SettingRejected( (string) $key, self::KEYS );
			}
		}
		return $copy;
	}

	/**
	 * Stored and REST shape.
	 *
	 * @return array{label_language: string|null, date_format: string, number_format: string, min_group_size: int, aggregate_only: bool, sync_interval: string}
	 */
	public function toArray(): array {
		return [
			'label_language' => $this->labelLanguage,
			'date_format'    => $this->dateFormat,
			'number_format'  => $this->numberFormat,
			'min_group_size' => $this->minGroupSize,
			'aggregate_only' => $this->aggregateOnly,
			'sync_interval'  => $this->syncInterval,
		];
	}
}
