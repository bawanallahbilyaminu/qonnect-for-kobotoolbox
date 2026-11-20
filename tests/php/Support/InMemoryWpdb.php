<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Support;

/**
 * In-memory stand-in for the few wpdb calls repositories make: insert,
 * update and delete by id, and prepared SELECTs by id or ordered by id. It
 * honours the selected column list, so tests see exactly what a query reads.
 * Real SQL is covered by the wp-env integration tests.
 */
final class InMemoryWpdb extends \wpdb {

	/**
	 * Rows by table, keyed by id.
	 *
	 * @var array<string, array<int, array<string, mixed>>>
	 */
	public array $rows = [];

	/**
	 * Last id given out per table.
	 *
	 * @var array<string, int>
	 */
	private array $autoIncrement = [];

	/**
	 * When true, insert/update/delete fail as wpdb does (return false).
	 */
	public bool $failWrites = false;

	/**
	 * Prepared queries, in order.
	 *
	 * @var string[]
	 */
	public array $prepared = [];

	/**
	 * Deliberately skips wpdb's constructor, which connects to MySQL.
	 */
	public function __construct() {
		$this->prefix    = 'wp_';
		$this->insert_id = 0;
	}

	/**
	 * @param string $query   Query with %i, %d and %s placeholders.
	 * @param mixed  ...$args Values.
	 * @return string
	 */
	public function prepare( $query, ...$args ) {
		// Like wpdb::prepare(), a single array holds all the values.
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = array_values( $args[0] );
		}
		$i = 0;
		return (string) preg_replace_callback(
			'/%[ids]/',
			static function ( array $m ) use ( &$i, $args ): string {
				$value = $args[ $i++ ] ?? '';
				if ( '%i' === $m[0] ) {
					return '`' . str_replace( '`', '``', (string) $value ) . '`';
				}
				return '%d' === $m[0] ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'";
			},
			$query
		);
	}

	/**
	 * @param string            $table  Table.
	 * @param array<string, mixed> $data   Row.
	 * @param string[]|string|null $format Formats.
	 * @return int|false
	 */
	public function insert( $table, $data, $format = null ) {
		if ( $this->failWrites ) {
			return false;
		}
		// AUTO_INCREMENT: ids are never reused, even after deletes.
		$id                            = 1 + max( $this->autoIncrement[ $table ] ?? 0, (int) max( [ 0, ...array_keys( $this->rows[ $table ] ?? [] ) ] ) );
		$this->autoIncrement[ $table ] = $id;
		$this->rows[ $table ][ $id ]   = [ 'id' => $id ] + $data;
		$this->insert_id               = $id;
		return 1;
	}

	/**
	 * @param string               $table        Table.
	 * @param array<string, mixed> $data         Columns.
	 * @param array<string, mixed> $where        Must be [ 'id' => n ].
	 * @param string[]|string|null $format       Formats.
	 * @param string[]|string|null $where_format Formats.
	 * @return int|false
	 */
	public function update( $table, $data, $where, $format = null, $where_format = null ) {
		if ( $this->failWrites ) {
			return false;
		}
		$id = (int) $where['id'];
		if ( ! isset( $this->rows[ $table ][ $id ] ) ) {
			return 0;
		}
		$this->rows[ $table ][ $id ] = array_merge( $this->rows[ $table ][ $id ], $data );
		return 1;
	}

	/**
	 * Deletes rows matching every column of $where.
	 *
	 * @param string               $table        Table.
	 * @param array<string, mixed> $where        Column equalities.
	 * @param string[]|string|null $where_format Formats.
	 * @return int|false
	 */
	public function delete( $table, $where, $where_format = null ) {
		if ( $this->failWrites || ( null !== $this->failDeleteOn && $table === $this->failDeleteOn ) ) {
			return false;
		}
		$deleted = 0;
		foreach ( $this->rows[ $table ] ?? [] as $id => $row ) {
			foreach ( $where as $column => $value ) {
				if ( (string) ( $row[ $column ] ?? '' ) !== (string) $value ) {
					continue 2;
				}
			}
			unset( $this->rows[ $table ][ $id ] );
			++$deleted;
		}
		return $deleted;
	}

	/**
	 * When set, deletes on this table fail (to test rollback).
	 */
	public ?string $failDeleteOn = null;

	/**
	 * Transaction statements seen, in order.
	 *
	 * @var string[]
	 */
	public array $transactions = [];

	/**
	 * Rows as they were at START TRANSACTION, restored by ROLLBACK.
	 *
	 * @var array<string, array<int, array<string, mixed>>>|null
	 */
	private ?array $snapshot = null;

	/**
	 * Handles START TRANSACTION, COMMIT and ROLLBACK.
	 *
	 * @param string $query Query.
	 * @return int|bool
	 */
	public function query( $query ) {
		$statement = strtoupper( trim( (string) $query ) );
		if ( in_array( $statement, [ 'START TRANSACTION', 'COMMIT', 'ROLLBACK' ], true ) ) {
			$this->transactions[] = $statement;
			if ( 'START TRANSACTION' === $statement ) {
				$this->snapshot = $this->rows;
			} elseif ( 'ROLLBACK' === $statement && null !== $this->snapshot ) {
				$this->rows     = $this->snapshot;
				$this->snapshot = null;
			} else {
				$this->snapshot = null;
			}
			return true;
		}
		if ( 1 === preg_match( '/^UPDATE `([^`]+)` SET (.+?) WHERE (.+)$/s', trim( (string) $query ), $m ) ) {
			return $this->runUpdate( $m[1], $m[2], $m[3] );
		}
		if ( 1 === preg_match( '/^DELETE FROM `([^`]+)` WHERE (.+)$/s', trim( (string) $query ), $m ) ) {
			if ( $this->failWrites ) {
				return false;
			}
			$tests   = array_map( [ self::class, 'condition' ], explode( ' AND ', $m[2] ) );
			$deleted = 0;
			foreach ( $this->rows[ $m[1] ] ?? [] as $id => $row ) {
				foreach ( $tests as $test ) {
					if ( ! $test( $row ) ) {
						continue 2;
					}
				}
				unset( $this->rows[ $m[1] ][ $id ] );
				++$deleted;
			}
			return $deleted;
		}
		throw new \LogicException( 'InMemoryWpdb cannot run: ' . $query );
	}

	/**
	 * Conditional UPDATE (compare-and-set): `SET a = 'x', b = NULL WHERE
	 * id = n AND (c IS NULL OR c < 'v') AND d = 'w'`. Returns rows changed,
	 * as MySQL does.
	 *
	 * @param string $table Table.
	 * @param string $set   SET list.
	 * @param string $where WHERE conditions.
	 */
	private function runUpdate( string $table, string $set, string $where ): int {
		if ( $this->failWrites ) {
			return 0;
		}
		$values = [];
		foreach ( (array) preg_split( '/, (?=\\w+ = )/', $set ) as $pair ) {
			if ( 1 !== preg_match( "/^(\\w+) = (NULL|\\d+|'(?:[^'\\\\]|\\\\.)*')$/", (string) $pair, $p ) ) {
				throw new \LogicException( 'InMemoryWpdb cannot set: ' . $pair );
			}
			$values[ $p[1] ] = 'NULL' === $p[2] ? null : self::literal( $p[2] );
		}
		$tests = [];
		foreach ( explode( ' AND ', $where ) as $condition ) {
			if ( 1 === preg_match( "/^\\((\\w+) IS NULL OR (\\w+) < '((?:[^'\\\\]|\\\\.)*)'\\)$/", $condition, $c ) && $c[1] === $c[2] ) {
				$tests[] = static fn( array $row ): bool => null === ( $row[ $c[1] ] ?? null ) || strcmp( (string) $row[ $c[1] ], stripslashes( $c[3] ) ) < 0;
			} elseif ( 1 === preg_match( "/^(\\w+) < '((?:[^'\\\\]|\\\\.)*)'$/", $condition, $c ) ) {
				$tests[] = static fn( array $row ): bool => null !== ( $row[ $c[1] ] ?? null ) && strcmp( (string) $row[ $c[1] ], stripslashes( $c[2] ) ) < 0;
			} else {
				$tests[] = self::condition( $condition );
			}
		}
		$changed = 0;
		foreach ( $this->rows[ $table ] ?? [] as $id => $row ) {
			foreach ( $tests as $test ) {
				if ( ! $test( $row ) ) {
					continue 2;
				}
			}
			$this->rows[ $table ][ $id ] = array_merge( $row, $values );
			++$changed;
		}
		return $changed;
	}

	/**
	 * @param string|null $query  Prepared SELECT cols FROM `t` [WHERE col = v [AND ...]].
	 * @param string      $output ARRAY_A only.
	 * @param int         $y      Row offset (unused).
	 * @return array<string, mixed>|null
	 */
	public function get_row( $query = null, $output = OBJECT, $y = 0 ) {
		$rows = $this->runSelect( (string) $query );
		return $rows[0] ?? null;
	}

	/**
	 * @param string|null $query  Prepared SELECT cols FROM `t` [WHERE ...] [ORDER BY id ASC].
	 * @param string      $output ARRAY_A only.
	 * @return array<int, array<string, mixed>>
	 */
	public function get_results( $query = null, $output = OBJECT ) {
		return $this->runSelect( (string) $query );
	}

	/**
	 * @param string|null $query Prepared SELECT; COUNT(*) or one column.
	 * @param int         $x     Column offset (unused).
	 * @param int         $y     Row offset (unused).
	 * @return string|null
	 */
	public function get_var( $query = null, $x = 0, $y = 0 ) {
		$rows = $this->runSelect( (string) $query );
		if ( 1 === preg_match( '/^SELECT COUNT\(\*\) /', (string) $query ) ) {
			return (string) count( $rows );
		}
		$first = $rows[0] ?? null;
		return null === $first ? null : ( null === reset( $first ) ? null : (string) reset( $first ) );
	}

	/**
	 * @param string|null $query Prepared SELECT of one column.
	 * @param int         $x     Column offset (unused).
	 * @return array<int, mixed>
	 */
	public function get_col( $query = null, $x = 0 ) {
		return array_map( static fn( array $row ) => reset( $row ), $this->runSelect( (string) $query ) );
	}

	/**
	 * Runs the SELECT shapes repositories use: conditions joined by AND
	 * (`col = v`, `col > n`, `col IN (v, ...)`, `col LIKE 'p%'`), rows in id
	 * order, an optional LIMIT.
	 *
	 * @param string $query Prepared query.
	 * @return array<int, array<string, mixed>>
	 * @throws \LogicException For any other query shape.
	 */
	private function runSelect( string $query ): array {
		$this->prepared[] = $query;
		if ( 1 !== preg_match( '/^SELECT (.+?) FROM `([^`]+)`(?: WHERE (.+?))?(?: ORDER BY id (ASC|DESC))?(?: LIMIT (\d+))?$/s', $query, $m ) ) {
			throw new \LogicException( 'InMemoryWpdb cannot run: ' . $query );
		}
		$descending = 'DESC' === ( $m[4] ?? '' );
		$limit      = isset( $m[5] ) ? (int) $m[5] : null;
		$tests      = [];
		if ( isset( $m[3] ) && '' !== $m[3] ) {
			foreach ( explode( ' AND ', $m[3] ) as $condition ) {
				$tests[] = self::condition( $condition );
			}
		}
		$rows = $this->rows[ $m[2] ] ?? [];
		if ( $descending ) {
			krsort( $rows );
		} else {
			ksort( $rows );
		}
		$out = [];
		foreach ( $rows as $row ) {
			foreach ( $tests as $test ) {
				if ( ! $test( $row ) ) {
					continue 2;
				}
			}
			$out[] = 'COUNT(*)' === $m[1] ? $row : self::pickColumns( $row, $m[1] );
		}
		return null !== $limit ? array_slice( $out, 0, $limit ) : $out;
	}

	/**
	 * One WHERE condition as a row test.
	 *
	 * @param string $condition Condition.
	 * @return callable(array<string, mixed>): bool
	 * @throws \LogicException For an unsupported condition.
	 */
	private static function condition( string $condition ): callable {
		$literal = "(\\d+|'(?:[^'\\\\]|\\\\.)*')";
		if ( 1 === preg_match( "/^(\\w+) = {$literal}$/", $condition, $c ) ) {
			$value = self::literal( $c[2] );
			return static fn( array $row ): bool => (string) ( $row[ $c[1] ] ?? '' ) === $value;
		}
		if ( 1 === preg_match( '/^(\w+) (>=|<=|>|<) (\d+)$/', $condition, $c ) ) {
			return static function ( array $row ) use ( $c ): bool {
				$a = (int) ( $row[ $c[1] ] ?? 0 );
				$b = (int) $c[3];
				return [
					'>'  => $a > $b,
					'>=' => $a >= $b,
					'<'  => $a < $b,
					'<=' => $a <= $b,
				][ $c[2] ];
			};
		}
		if ( 1 === preg_match( "/^(\\w+) (>=|<=|>|<) '((?:[^'\\\\]|\\\\.)*)'$/", $condition, $c ) ) {
			return static function ( array $row ) use ( $c ): bool {
				if ( null === ( $row[ $c[1] ] ?? null ) ) {
					return false;
				}
				$cmp = strcmp( (string) $row[ $c[1] ], stripslashes( $c[3] ) );
				return [
					'>'  => $cmp > 0,
					'>=' => $cmp >= 0,
					'<'  => $cmp < 0,
					'<=' => $cmp <= 0,
				][ $c[2] ];
			};
		}
		if ( 1 === preg_match( '/^(\w+) IS (NOT )?NULL$/', $condition, $c ) ) {
			$not = str_contains( $condition, ' IS NOT ' );
			return static fn( array $row ): bool => $not ? null !== ( $row[ $c[1] ] ?? null ) : null === ( $row[ $c[1] ] ?? null );
		}
		if ( 1 === preg_match( '/^(\w+) IN \((.*)\)$/', $condition, $c ) ) {
			preg_match_all( "/{$literal}/", $c[2], $items );
			$values = array_map( [ self::class, 'literal' ], $items[1] );
			return static fn( array $row ): bool => in_array( (string) ( $row[ $c[1] ] ?? '' ), $values, true );
		}
		if ( 1 === preg_match( "/^(\\w+) LIKE '((?:[^'\\\\]|\\\\.)*)'$/", $condition, $c ) ) {
			// Prefix patterns only: 'escaped\_prefix%'.
			$prefix = str_replace( [ '\\\\', '\\_', '\\%' ], [ '\\', '_', '%' ], (string) preg_replace( '/%$/', '', stripslashes( $c[2] ) ) );
			return static fn( array $row ): bool => 0 === strpos( (string) ( $row[ $c[1] ] ?? '' ), $prefix );
		}
		throw new \LogicException( 'InMemoryWpdb cannot filter on: ' . $condition );
	}

	/**
	 * SQL literal from prepare() to its string value.
	 *
	 * @param string $literal Quoted string or digits.
	 */
	private static function literal( string $literal ): string {
		return "'" === $literal[0] ? stripslashes( substr( $literal, 1, -1 ) ) : $literal;
	}

	/**
	 * Keeps the selected columns, as MySQL would.
	 *
	 * @param array<string, mixed> $row     Row.
	 * @param string               $columns Column list.
	 * @return array<string, mixed>
	 */
	private static function pickColumns( array $row, string $columns ): array {
		$out = [];
		foreach ( array_map( 'trim', explode( ',', $columns ) ) as $column ) {
			$out[ $column ] = $row[ $column ] ?? null;
		}
		return $out;
	}
}
