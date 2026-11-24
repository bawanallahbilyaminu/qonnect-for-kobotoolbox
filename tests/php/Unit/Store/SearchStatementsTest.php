<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Store;

use Brain\Monkey\Functions;
use Qonnect\Kobo\Database\Transaction;
use Qonnect\Kobo\Privacy\Allowlist;
use Qonnect\Kobo\Privacy\Policy;
use Qonnect\Kobo\Store\DataQuery;
use Qonnect\Kobo\Store\SubmissionRepository;
use Qonnect\Kobo\Tests\Support\StatementWpdb;
use Qonnect\Kobo\Tests\Unit\TestCase;

/**
 * Which search statements a server gets (FR-40, FR-41): the
 * JSON_TABLE ones only on MySQL 8.0.4 and later and only with a search
 * term. Everything else gets the statements of 0.1.1, byte for byte.
 */
final class SearchStatementsTest extends TestCase {

	/** SHA-256 of the 0.1.1 statements, as handed to prepare(). */
	private const TIME_ASC   = '62db5ad018dd7632a4ddc90cb8e3667e8f62b77b4233bdebf991ad9f3cf4db11';
	private const TIME_DESC  = '070e05308715ebd598d1c95c612f7642f94db4dc64fccca402e63feecad4dd7c';
	private const VALUE_ASC  = 'c75f541c799fba3fad1e835c1050ab6cbd57fcd0c691f0c767d0247965f9f5f5';
	private const VALUE_DESC = '83e6824f70339eb34c627f71c093c5f05edc8a86097bc0f68ac9a98b04eded4a';
	private const COUNT      = '0d7d1cd47ad32c0d93943732bfab2c0aa929cad45e41cd1e31a4e2ef61b6d278';

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
	}

	/**
	 * @return StatementWpdb With the statements of a search and a count.
	 */
	private static function run_queries( string $server, ?string $term, string $path, string $dir ): StatementWpdb {
		$wpdb            = new StatementWpdb( $server );
		$repo            = new SubmissionRepository( $wpdb, new Policy(), new Transaction( $wpdb ) );
		$query           = new DataQuery();
		$query->search   = $term;
		$query->sortPath = $path;
		$query->sortDir  = $dir;
		$query->filters  = [ 'district' => 'north' ];
		$query->from     = '2026-01-01 00:00:00';
		$repo->search( 7, Allowlist::none(), $query );
		return $wpdb;
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function todaysServers(): array {
		return [
			'MariaDB 12'           => [ '12.3.3-MariaDB-ubu2404' ],
			'MariaDB 10.6'         => [ '10.6.28-MariaDB' ],
			'MariaDB, replication' => [ '5.5.5-10.11.6-MariaDB-log' ],
			'MySQL 5.7'            => [ '5.7.44-log' ],
			'MySQL 8.0.3'          => [ '8.0.3' ],
			'TiDB'                 => [ '8.0.11-TiDB-v8.5.0' ],
			'nothing'              => [ '' ],
			'not a version'        => [ 'unknown' ],
		];
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function newServers(): array {
		return [
			'MySQL 8.0.4'  => [ '8.0.4-rc-log' ],
			'MySQL 8.0.46' => [ '8.0.46' ],
			'MySQL 8.4'    => [ '8.4.13' ],
			'MySQL 9'      => [ '9.1.0' ],
			'MySQL 10'     => [ '10.0.0' ],
			'Percona'      => [ '8.0.36-28' ],
		];
	}

	/**
	 * @return array<int, array{0: string, 1: string, 2: string}> Path, direction, hash.
	 */
	private static function sorts(): array {
		return [
			[ DataQuery::SORT_TIME, 'asc', self::TIME_ASC ],
			[ DataQuery::SORT_TIME, 'desc', self::TIME_DESC ],
			[ 'district', 'asc', self::VALUE_ASC ],
			[ 'district', 'desc', self::VALUE_DESC ],
		];
	}

	/**
	 * @dataProvider todaysServers
	 */
	public function test_every_other_server_keeps_todays_statements( string $server ): void {
		foreach ( [ null, '', 'apple' ] as $term ) {
			foreach ( self::sorts() as [ $path, $dir, $hash ] ) {
				$wpdb = self::run_queries( $server, $term, $path, $dir );
				self::assertSame( [ $hash, self::COUNT ], array_map( static fn( string $sql ): string => hash( 'sha256', $sql ), $wpdb->statements ) );
			}
		}
	}

	/**
	 * @dataProvider newServers
	 */
	public function test_mysql_8_keeps_todays_statements_without_a_term( string $server ): void {
		foreach ( [ null, '' ] as $term ) {
			foreach ( self::sorts() as [ $path, $dir, $hash ] ) {
				$wpdb = self::run_queries( $server, $term, $path, $dir );
				self::assertSame( [ $hash, self::COUNT ], array_map( static fn( string $sql ): string => hash( 'sha256', $sql ), $wpdb->statements ) );
				self::assertSame( 0, $wpdb->asked, 'The server is asked only for a search.' );
			}
		}
	}

	/**
	 * The new statements are today's with one condition changed.
	 *
	 * @dataProvider newServers
	 */
	public function test_mysql_8_searches_with_json_table( string $server ): void {
		$new = "(CONVERT(s.data_json USING utf8mb4) COLLATE utf8mb4_unicode_520_ci LIKE CONVERT(%s USING utf8mb4) AND EXISTS (SELECT 1 FROM JSON_TABLE(s.data_json, '$**.*' COLUMNS (v LONGTEXT PATH '$' DEFAULT '\"\"' ON ERROR)) j WHERE CONVERT(COALESCE(j.v, 'null') USING utf8mb4) COLLATE utf8mb4_unicode_520_ci LIKE CONVERT(%s USING utf8mb4)))";
		foreach ( self::sorts() as [ $path, $dir, $hash ] ) {
			$wpdb = self::run_queries( $server, 'say "100%" \\', $path, $dir );
			self::assertCount( 2, $wpdb->statements );
			foreach ( [ $hash, self::COUNT ] as $i => $today ) {
				self::assertSame( 1, substr_count( $wpdb->statements[ $i ], $new ) );
				self::assertSame( $today, hash( 'sha256', str_replace( $new, "JSON_SEARCH(s.data_json, 'one', %s) IS NOT NULL", $wpdb->statements[ $i ] ) ) );
				self::assertStringNotContainsString( '/*', $wpdb->statements[ $i ] );
				// One value per placeholder.
				self::assertSame( preg_match_all( '/%[dsfi]/', $wpdb->statements[ $i ] ), count( $wpdb->values[ $i ] ) );
				// The term as it is written inside JSON, then as it is.
				self::assertSame( [ '%say \\\\"100\\%\\\\" \\\\\\\\%', '%say "100\\%" \\\\%' ], array_slice( $wpdb->values[ $i ], 7, 2 ) );
			}
		}
	}

	/**
	 * A count never searches.
	 */
	public function test_a_count_keeps_todays_statement(): void {
		$wpdb          = new StatementWpdb( '8.4.13' );
		$repo          = new SubmissionRepository( $wpdb, new Policy(), new Transaction( $wpdb ) );
		$query         = new DataQuery();
		$query->search = 'apple';
		$repo->countMatching( 7, $query );
		self::assertSame( [ self::COUNT ], array_map( static fn( string $sql ): string => hash( 'sha256', $sql ), $wpdb->statements ) );
		self::assertSame( 0, $wpdb->asked );
	}
}
