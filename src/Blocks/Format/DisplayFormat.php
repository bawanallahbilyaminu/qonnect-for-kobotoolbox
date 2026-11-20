<?php
/**
 * Field labels and answers as visitors read them.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Blocks\Format;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Forms\Field;
use Qonnect\Kobo\Forms\Form;
use Qonnect\Kobo\Store\DataQuery;

/**
 * A form's display settings applied to labels and answers (FR-15, FR-48):
 * labels in the label language (falling back to any label, then the
 * question name), choice names as their labels, dates and numbers in the
 * form's formats. Used for the server-rendered first page of a table and by
 * the REST routes' `display` mode, so the other pages and map popups look the
 * same. The result is plain text: callers escape it for HTML.
 */
final class DisplayFormat {

	/**
	 * Label language, or null for the form's default.
	 *
	 * @var string|null
	 */
	private ?string $language;

	/**
	 * Date format: site, Y-m-d, d/m/Y, m/d/Y or j F Y.
	 *
	 * @var string
	 */
	private string $dateFormat;

	/**
	 * Number format: site, plain, comma_dot, dot_comma or space_comma.
	 *
	 * @var string
	 */
	private string $numberFormat;

	/**
	 * Constructor.
	 *
	 * @param Form $form Form.
	 */
	public function __construct( Form $form ) {
		$settings           = $form->displaySettings()->toArray();
		$this->language     = $settings['label_language'];
		$this->dateFormat   = $settings['date_format'];
		$this->numberFormat = $settings['number_format'];
	}

	/**
	 * A column or popup label.
	 *
	 * @param Field|null $field Field, or null for the submission time.
	 */
	public function label( ?Field $field ): string {
		return null === $field ? __( 'Submitted', 'qonnect-for-kobotoolbox' ) : $field->label( $this->language );
	}

	/**
	 * An answer as text.
	 *
	 * @param Field|null $field Field, or null for the submission time.
	 * @param mixed      $value Value from Values::at(), or the stored submission time.
	 */
	public function value( ?Field $field, $value ): string {
		if ( null === $value || '' === $value || [] === $value ) {
			return '';
		}
		if ( is_array( $value ) ) {
			$parts = array_filter( array_map( fn( $one ): string => $this->value( $field, $one ), $value ), static fn( string $s ): bool => '' !== $s );
			return implode( ', ', $parts );
		}
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$text = (string) $value;
		if ( null === $field ) {
			return $this->dateTime( $text, true );
		}
		switch ( $field->type() ) {
			case 'select_one':
				return $this->choice( $field, $text );
			case 'select_multiple':
				return implode( ', ', array_map( fn( string $name ): string => $this->choice( $field, $name ), self::words( $text ) ) );
			case 'integer':
			case 'decimal':
				return is_numeric( $text ) ? self::number( $text, $this->numberFormat ) : $text;
			case 'date':
				return $this->date( $text );
			case 'datetime':
				return $this->dateTime( $text, false );
			case 'geopoint':
				$parts = self::words( $text );
				return count( $parts ) >= 2 && is_numeric( $parts[0] ) && is_numeric( $parts[1] ) ? $parts[0] . ', ' . $parts[1] : $text;
			default:
				return $text;
		}
	}

	/**
	 * Whether a column can be sorted: the submission time, or a shared field
	 * outside repeats.
	 *
	 * @param string     $path  Path.
	 * @param Field|null $field Shared field at the path.
	 */
	public static function sortable( string $path, ?Field $field ): bool {
		return DataQuery::SORT_TIME === $path || ( null !== $field && ! $field->inRepeat() );
	}

	/**
	 * A number in one of the FR-15 formats, keeping the digits after the
	 * decimal point that the answer has.
	 *
	 * @param string|int|float $value  Number.
	 * @param string           $format site, plain, comma_dot, dot_comma or space_comma.
	 */
	public static function number( $value, string $format ): string {
		$text     = trim( (string) $value );
		$dot      = strpos( $text, '.' );
		$decimals = false === $dot ? 0 : min( 6, strlen( $text ) - $dot - 1 );
		$number   = (float) $text;
		switch ( $format ) {
			case 'plain':
				return $text;
			case 'comma_dot':
				return number_format( $number, $decimals, '.', ',' );
			case 'dot_comma':
				return number_format( $number, $decimals, ',', '.' );
			case 'space_comma':
				return number_format( $number, $decimals, ',', "\u{00A0}" );
			default:
				return number_format_i18n( $number, $decimals );
		}
	}

	/**
	 * Space-separated parts of an answer.
	 *
	 * @param string $text Answer.
	 * @return string[]
	 */
	private static function words( string $text ): array {
		$parts = preg_split( '/\s+/', trim( $text ) );
		return false === $parts ? [] : $parts;
	}

	/**
	 * A choice's label, or the stored name when it is not in the snapshot.
	 *
	 * @param Field  $field Field.
	 * @param string $name  Choice name.
	 */
	private function choice( Field $field, string $name ): string {
		foreach ( $field->choices() as $choice ) {
			if ( $choice->name() === $name ) {
				return $choice->label( $this->language );
			}
		}
		return $name;
	}

	/**
	 * A date answer (Y-m-d) in the date format, read in UTC so the day does
	 * not move.
	 *
	 * @param string $value Answer.
	 */
	private function date( string $value ): string {
		if ( 1 !== preg_match( '/^(\d{4}-\d{2}-\d{2})/', $value, $m ) ) {
			return $value;
		}
		$time = strtotime( $m[1] . ' 00:00:00 UTC' );
		if ( false === $time ) {
			return $value;
		}
		$formatted = wp_date( $this->dateFormatString(), $time, new \DateTimeZone( 'UTC' ) );
		return false === $formatted ? $value : $formatted;
	}

	/**
	 * A date and time in the date format plus the site's time format, in
	 * the site's time zone.
	 *
	 * @param string $value  Answer (ISO 8601) or stored time.
	 * @param bool   $stored Whether it is a stored UTC "Y-m-d H:i:s" time.
	 */
	private function dateTime( string $value, bool $stored ): string {
		$time = strtotime( $stored ? $value . ' UTC' : $value );
		if ( false === $time ) {
			return $value;
		}
		$timeFormat = get_option( 'time_format' );
		$formatted  = wp_date( $this->dateFormatString() . ' ' . ( is_string( $timeFormat ) && '' !== $timeFormat ? $timeFormat : 'H:i' ), $time );
		return false === $formatted ? $value : $formatted;
	}

	/**
	 * The PHP date format to use.
	 */
	private function dateFormatString(): string {
		if ( 'site' !== $this->dateFormat ) {
			return $this->dateFormat;
		}
		$site = get_option( 'date_format' );
		return is_string( $site ) && '' !== $site ? $site : 'Y-m-d';
	}
}
