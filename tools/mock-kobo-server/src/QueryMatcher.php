<?php
/**
 * Mongo-style query subset used by the Kobo data endpoint.
 *
 * @package Qonnect\Kobo\Tools
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Tools\MockKobo;

/**
 * Supports equality and $gt, $gte, $lt, $lte, $in, $eq on top-level keys.
 * Anything else is rejected so tests notice queries the mock cannot honour.
 */
final class QueryMatcher {

	private const OPERATORS = [ '$gt', '$gte', '$lt', '$lte', '$in', '$eq' ];

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $query Decoded query.
	 * @throws \InvalidArgumentException For unsupported operators.
	 */
	public function __construct( private array $query ) {
		foreach ( $query as $field => $condition ) {
			if ( str_starts_with( (string) $field, '$' ) ) {
				throw new \InvalidArgumentException( 'Unsupported top-level operator ' . $field );
			}
			if ( is_array( $condition ) && ! self::isList( $condition ) ) {
				foreach ( array_keys( $condition ) as $op ) {
					if ( ! in_array( $op, self::OPERATORS, true ) ) {
						throw new \InvalidArgumentException( 'Unsupported operator ' . $op );
					}
				}
			}
		}
	}

	/**
	 * Whether a record matches every condition.
	 *
	 * @param array<string, mixed> $record Record.
	 */
	public function matches( array $record ): bool {
		foreach ( $this->query as $field => $condition ) {
			$value = $record[ $field ] ?? null;
			if ( ! is_array( $condition ) || self::isList( $condition ) ) {
				if ( ! self::equals( $value, $condition ) ) {
					return false;
				}
				continue;
			}
			foreach ( $condition as $op => $operand ) {
				if ( ! self::apply( (string) $op, $value, $operand ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Applies one operator.
	 *
	 * @param string $op      Operator.
	 * @param mixed  $value   Record value.
	 * @param mixed  $operand Query operand.
	 */
	private static function apply( string $op, $value, $operand ): bool {
		if ( null === $value ) {
			return false;
		}
		switch ( $op ) {
			case '$eq':
				return self::equals( $value, $operand );
			case '$in':
				if ( ! is_array( $operand ) ) {
					return false;
				}
				foreach ( $operand as $candidate ) {
					if ( self::equals( $value, $candidate ) ) {
						return true;
					}
				}
				return false;
			default:
				$cmp = self::compare( $value, $operand );
				return match ( $op ) {
					'$gt'  => $cmp > 0,
					'$gte' => $cmp >= 0,
					'$lt'  => $cmp < 0,
					'$lte' => $cmp <= 0,
					default => false,
				};
		}
	}

	/**
	 * Loose equality across numeric strings and numbers.
	 *
	 * @param mixed $a A.
	 * @param mixed $b B.
	 */
	private static function equals( $a, $b ): bool {
		if ( is_numeric( $a ) && is_numeric( $b ) ) {
			return (float) $a === (float) $b;
		}
		return $a === $b;
	}

	/**
	 * Numeric comparison for numbers, string comparison otherwise (ISO dates sort lexically).
	 *
	 * @param mixed $a A.
	 * @param mixed $b B.
	 */
	private static function compare( $a, $b ): int {
		if ( is_numeric( $a ) && is_numeric( $b ) ) {
			return (float) $a <=> (float) $b;
		}
		return strcmp( (string) ( is_scalar( $a ) ? $a : '' ), (string) ( is_scalar( $b ) ? $b : '' ) );
	}

	/**
	 * List check (array_is_list is PHP 8.1+).
	 *
	 * @param array<mixed> $value Array.
	 */
	private static function isList( array $value ): bool {
		return [] === $value || array_keys( $value ) === range( 0, count( $value ) - 1 );
	}
}
