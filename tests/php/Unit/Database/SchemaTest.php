<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Database;

use Brain\Monkey\Functions;
use Mockery;
use Mockery\MockInterface;
use Qonnect\Kobo\Database\Schema;
use Qonnect\Kobo\Tests\Unit\TestCase;

final class SchemaTest extends TestCase {

	/** @var \wpdb&MockInterface */
	private $wpdb;

	protected function setUp(): void {
		parent::setUp();
		/** @var \wpdb&MockInterface $wpdb */
		$wpdb         = Mockery::mock( \wpdb::class )->makePartial();
		$wpdb->prefix = 'wp_3_';
		$this->wpdb   = $wpdb;
	}

	public function test_creates_all_six_tables_with_site_prefix(): void {
		$statements = ( new Schema( $this->wpdb ) )->createStatements();

		self::assertSame( Schema::TABLES, array_keys( $statements ) );
		foreach ( Schema::TABLES as $table ) {
			self::assertStringStartsWith( "CREATE TABLE wp_3_qonnect_{$table} (", $statements[ $table ] );
			self::assertStringContainsString( 'utf8mb4', $statements[ $table ] );
		}
	}

	public function test_statements_follow_dbdelta_format(): void {
		foreach ( ( new Schema( $this->wpdb ) )->createStatements() as $sql ) {
			// dbDelta needs two spaces after PRIMARY KEY, no backticks, KEY not INDEX.
			self::assertMatchesRegularExpression( '/PRIMARY KEY  \(/', $sql );
			self::assertStringNotContainsString( '`', $sql );
			self::assertStringNotContainsString( 'INDEX', $sql );
		}
	}

	public function test_fr32_submissions_table_has_system_columns_and_unique_uuid(): void {
		$sql = ( new Schema( $this->wpdb ) )->createStatements()['submissions'];

		foreach ( [ 'kobo_id', 'uuid char(36)', 'submitted_at', 'validation_status', 'lat decimal(10,7)', 'lng decimal(10,7)', 'data_json' ] as $column ) {
			self::assertStringContainsString( $column, $sql );
		}
		self::assertStringContainsString( 'UNIQUE KEY uq_form_uuid (form_id,uuid)', $sql );
	}

	public function test_fr12_field_policies_default_to_blocked(): void {
		$sql = ( new Schema( $this->wpdb ) )->createStatements()['field_policies'];

		self::assertStringContainsString( "policy enum('blocked','allowed') NOT NULL DEFAULT 'blocked'", $sql );
	}

	public function test_install_runs_dbdelta_and_records_version(): void {
		$this->migrationDouble( false, false );
		Functions\expect( 'dbDelta' )->once()->with( Mockery::on( static fn( $q ) => is_array( $q ) && 6 === count( $q ) ) );
		Functions\expect( 'update_option' )->once()->with( 'qonnect_db_version', Schema::VERSION );

		( new Schema( $this->wpdb ) )->install();

		self::assertSame( [], $this->queries, 'A fresh install migrates nothing' );
	}

	public function test_schemas_8_and_9_block_unknown_policies_then_drop_retired_columns(): void {
		$this->migrationDouble( true, true );
		$order = [];
		Functions\expect( 'dbDelta' )->once()->andReturnUsing(
			function () use ( &$order ): array {
				$order[] = count( $this->queries );
				return [];
			}
		);
		Functions\expect( 'update_option' )->once()->with( 'qonnect_db_version', '9' );

		( new Schema( $this->wpdb ) )->install();

		self::assertSame(
			[
				"UPDATE `wp_3_qonnect_field_policies` SET policy = 'blocked' WHERE policy NOT IN ('blocked', 'allowed')",
				'ALTER TABLE `wp_3_qonnect_field_policies` DROP COLUMN `mask_mode`',
				'ALTER TABLE `wp_3_qonnect_connections` DROP COLUMN `webhook_secret`',
			],
			$this->queries
		);
		self::assertSame( [ 1 ], $order, 'Masked rows become blocked before dbDelta narrows the enum' );
	}

	/** @var string[] */
	private array $queries = [];

	private function migrationDouble( bool $tableExists, bool $maskColumn ): void {
		$this->wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			static fn( string $q, ...$a ): string => vsprintf(
				strtr(
					$q,
					[
						'%i' => '`%s`',
						'%s' => "'%s'",
					]
				),
				$a
			)
		);
		$this->wpdb->shouldReceive( 'esc_like' )->andReturnUsing( static fn( string $s ): string => $s );
		$this->wpdb->shouldReceive( 'get_var' )->andReturnUsing(
			static function ( string $q ) use ( $tableExists, $maskColumn ) {
				if ( 0 === strpos( $q, 'SHOW TABLES' ) ) {
					return $tableExists ? 'wp_3_qonnect_field_policies' : null;
				}
				return $maskColumn ? 'mask_mode' : null;
			}
		);
		$this->wpdb->shouldReceive( 'query' )->andReturnUsing(
			function ( string $q ): int {
				$this->queries[] = $q;
				return 1;
			}
		);
	}

	public function test_is_current_compares_stored_version(): void {
		Functions\when( 'get_option' )->justReturn( Schema::VERSION );
		self::assertTrue( ( new Schema( $this->wpdb ) )->isCurrent() );

		Functions\when( 'get_option' )->justReturn( false );
		self::assertFalse( ( new Schema( $this->wpdb ) )->isCurrent() );
	}

	public function test_drop_all_drops_each_table_by_identifier(): void {
		$this->wpdb->shouldReceive( 'prepare' )
			->times( 6 )
			->with( 'DROP TABLE IF EXISTS %i', Mockery::pattern( '/^wp_3_qonnect_[a-z_]+$/' ) )
			->andReturnUsing( static fn( $q, $t ) => "DROP TABLE IF EXISTS `{$t}`" );
		$this->wpdb->shouldReceive( 'query' )->times( 6 );

		( new Schema( $this->wpdb ) )->dropAll();
	}

	public function test_unknown_table_is_rejected(): void {
		$this->expectException( \InvalidArgumentException::class );
		( new Schema( $this->wpdb ) )->table( 'users' );
	}
}
