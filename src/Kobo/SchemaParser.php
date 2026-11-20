<?php
/**
 * Kobo form content parser.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Kobo;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Forms\Choice;
use Qonnect\Kobo\Forms\Field;

/**
 * Turns an asset's `content` (survey, choices, translations) into Field[].
 *
 * Walks `content.survey`, tracking begin_/end_ group and repeat rows to build
 * the path each answer has in submission JSON (e.g. household/members/member_age).
 * Labels are arrays aligned with `content.translations`; a null translation is
 * the form's untranslated language and is keyed Field::DEFAULT_LANGUAGE.
 */
final class SchemaParser {

	/**
	 * Raw Kobo/XLSForm type => display type.
	 */
	private const TYPE_MAP = [
		'text'                      => 'text',
		'barcode'                   => 'text',
		'username'                  => 'text',
		'email'                     => 'text',
		'phonenumber'               => 'text',
		'deviceid'                  => 'text',
		'simserial'                 => 'text',
		'subscriberid'              => 'text',
		'integer'                   => 'integer',
		'decimal'                   => 'decimal',
		'range'                     => 'decimal',
		'select_one'                => 'select_one',
		'select_one_from_file'      => 'select_one',
		'select_multiple'           => 'select_multiple',
		'select_multiple_from_file' => 'select_multiple',
		'date'                      => 'date',
		'today'                     => 'date',
		'datetime'                  => 'datetime',
		'start'                     => 'datetime',
		'end'                       => 'datetime',
		'geopoint'                  => 'geopoint',
		'start-geopoint'            => 'geopoint',
		'image'                     => 'image',
		'audio'                     => 'audio',
		'background-audio'          => 'audio',
		'video'                     => 'video',
		'file'                      => 'file',
		'audit'                     => 'file',
		'calculate'                 => 'calculate',
		'hidden'                    => 'calculate',
		'note'                      => 'note',
	];

	/**
	 * Rows that carry no answer and are not shown in the Field Selector.
	 */
	private const SKIPPED_TYPES = [ 'xml-external', 'csv-external' ];

	/**
	 * Parses form content.
	 *
	 * @param array<mixed> $content Asset `content`.
	 * @return Field[]
	 */
	public function parse( array $content ): array {
		$languages = $this->languages( $content );
		$choices   = $this->choiceLists( $content, $languages );
		$survey    = isset( $content['survey'] ) && is_array( $content['survey'] ) ? $content['survey'] : [];

		/**
		 * Open groups and repeats, outermost first.
		 *
		 * @var array<int, array{name: string, repeat: bool}> $stack
		 */
		$stack  = [];
		$fields = [];

		foreach ( $survey as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['type'] ) || ! is_string( $row['type'] ) ) {
				continue;
			}
			[ $type, $inlineList ] = self::splitType( $row['type'] );

			if ( str_starts_with( $type, 'begin_' ) ) {
				$stack[] = [
					'name'   => self::rowName( $row ),
					'repeat' => 'begin_repeat' === $type,
				];
				continue;
			}
			if ( str_starts_with( $type, 'end_' ) ) {
				array_pop( $stack );
				continue;
			}
			if ( in_array( $type, self::SKIPPED_TYPES, true ) ) {
				continue;
			}

			$name = self::rowName( $row );
			if ( '' === $name ) {
				continue;
			}

			$segments   = array_values( array_filter( array_column( $stack, 'name' ), static fn( string $n ): bool => '' !== $n ) );
			$repeatPath = null;
			$walked     = [];
			foreach ( $stack as $level ) {
				if ( '' !== $level['name'] ) {
					$walked[] = $level['name'];
				}
				if ( $level['repeat'] ) {
					$repeatPath = implode( '/', $walked );
				}
			}

			$display  = self::TYPE_MAP[ $type ] ?? 'other';
			$listName = null;
			if ( 'select_one' === $display || 'select_multiple' === $display ) {
				$listName = isset( $row['select_from_list_name'] ) && is_string( $row['select_from_list_name'] ) ? $row['select_from_list_name'] : $inlineList;
			}

			$fields[] = new Field(
				$name,
				implode( '/', array_merge( $segments, [ $name ] ) ),
				$display,
				$type,
				$this->labels( $row['label'] ?? null, $languages ),
				null !== $listName ? ( $choices[ $listName ] ?? [] ) : [],
				$listName,
				$repeatPath
			);
		}

		return $fields;
	}

	/**
	 * Language keys aligned with label arrays.
	 *
	 * @param array<mixed> $content Content.
	 * @return array<int, string>
	 */
	public function languages( array $content ): array {
		$translations = isset( $content['translations'] ) && is_array( $content['translations'] ) && [] !== $content['translations']
			? array_values( $content['translations'] )
			: [ null ];

		$keys = [];
		foreach ( $translations as $translation ) {
			$keys[] = is_string( $translation ) && '' !== $translation ? $translation : Field::DEFAULT_LANGUAGE;
		}
		return $keys;
	}

	/**
	 * ISO code from a Kobo translation name, e.g. "Hausa (ha)" => "ha".
	 *
	 * @param string $translation Translation name.
	 */
	public static function languageCode( string $translation ): ?string {
		return 1 === preg_match( '/\(([A-Za-z]{2,3}(?:-[A-Za-z0-9]+)?)\)\s*$/', $translation, $m ) ? strtolower( $m[1] ) : null;
	}

	/**
	 * Choices grouped by list name.
	 *
	 * @param array<mixed>       $content   Content.
	 * @param array<int, string> $languages Language keys.
	 * @return array<string, Choice[]>
	 */
	private function choiceLists( array $content, array $languages ): array {
		$lists = [];
		$rows  = isset( $content['choices'] ) && is_array( $content['choices'] ) ? $content['choices'] : [];
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['list_name'], $row['name'] ) || ! is_string( $row['list_name'] ) || ! is_scalar( $row['name'] ) ) {
				continue;
			}
			$lists[ $row['list_name'] ][] = new Choice( (string) $row['name'], $this->labels( $row['label'] ?? null, $languages ) );
		}
		return $lists;
	}

	/**
	 * Maps a label (string or translation-aligned array) to language => text.
	 *
	 * @param mixed              $label     Raw label.
	 * @param array<int, string> $languages Language keys.
	 * @return array<string, string>
	 */
	private function labels( $label, array $languages ): array {
		if ( is_string( $label ) ) {
			return '' === $label ? [] : [ $languages[0] => $label ];
		}
		$out = [];
		if ( is_array( $label ) ) {
			foreach ( array_values( $label ) as $i => $text ) {
				if ( is_string( $text ) && '' !== $text && isset( $languages[ $i ] ) ) {
					$out[ $languages[ $i ] ] = $text;
				}
			}
		}
		return $out;
	}

	/**
	 * Normalises a type and extracts an inline list ("select_one yes_no").
	 *
	 * @param string $raw Raw type.
	 * @return array{0: string, 1: string|null}
	 */
	private static function splitType( string $raw ): array {
		$parts = preg_split( '/\s+/', trim( $raw ) );
		$parts = false === $parts ? [ trim( $raw ) ] : $parts;
		$type  = strtolower( $parts[0] );

		// XLSForm allows "begin group" / "end repeat".
		if ( in_array( $type, [ 'begin', 'end' ], true ) && isset( $parts[1] ) ) {
			return [ $type . '_' . strtolower( $parts[1] ), null ];
		}
		return [ $type, $parts[1] ?? null ];
	}

	/**
	 * Row name, falling back to Kobo's $autoname.
	 *
	 * @param array<mixed> $row Survey row.
	 */
	private static function rowName( array $row ): string {
		foreach ( [ 'name', '$autoname' ] as $key ) {
			if ( isset( $row[ $key ] ) && is_string( $row[ $key ] ) && '' !== $row[ $key ] ) {
				return $row[ $key ];
			}
		}
		return '';
	}
}
