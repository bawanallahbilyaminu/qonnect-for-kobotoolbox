<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Forms;

use Qonnect\Kobo\Connections\Connection;
use Qonnect\Kobo\Connections\ConnectionRepository;
use Qonnect\Kobo\Connections\TokenCipher;
use Qonnect\Kobo\Database\Transaction;
use Qonnect\Kobo\Forms\FieldPolicies;
use Qonnect\Kobo\Forms\FieldPolicy;
use Qonnect\Kobo\Forms\FieldPolicyRepository;
use Qonnect\Kobo\Forms\FormImporter;
use Qonnect\Kobo\Forms\FormRepository;
use Qonnect\Kobo\Kobo\Client;
use Qonnect\Kobo\Kobo\SchemaParser;
use Qonnect\Kobo\Tests\Support\InMemoryWpdb;
use Qonnect\Kobo\Tests\Support\InProcessTransport;
use Qonnect\Kobo\Tests\Support\RecordingLogger;
use Qonnect\Kobo\Tests\Unit\TestCase;
use Qonnect\Kobo\Tools\MockKobo\MockKoboServer;

/**
 * Re-importing a form whose definition changed in Kobo (FR-12): new fields
 * start Blocked, removed fields keep their policy marked orphaned, changes
 * are reported, and a shared field that becomes sensitive is re-blocked.
 */
final class FormReimportTest extends TestCase {

	private const UID = 'aGroupedFixture0000002';

	private string $fixtures;
	private InMemoryWpdb $wpdb;
	private Connection $connection;
	private Client $client;
	private FieldPolicies $policies;

	protected function setUp(): void {
		parent::setUp();
		if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
			self::markTestSkipped( 'sodium is not available in this PHP build.' );
		}
		$this->fixtures = sys_get_temp_dir() . '/qonnect-fixtures-' . bin2hex( random_bytes( 6 ) );
		self::copyTree( MockKoboServer::defaultFixtureDir(), $this->fixtures );

		$this->wpdb       = new InMemoryWpdb();
		$connections      = new ConnectionRepository( $this->wpdb, TokenCipher::fromSalts( 'synthetic-auth-key-reimport-0123456789', 'synthetic-salt-reimport-0123456789' ) );
		$this->connection = $connections->create( 'Sandbox', 'https://mock-kobo.test', 'synthetic-reimport-token' );
		$this->client     = new Client( $this->connection, new InProcessTransport( new MockKoboServer( $this->fixtures ) ), $connections, new RecordingLogger() );
		$this->policies   = new FieldPolicies( new FieldPolicyRepository( $this->wpdb ), new Transaction( $this->wpdb ) );
	}

	protected function tearDown(): void {
		self::removeTree( $this->fixtures );
		parent::tearDown();
	}

	private function importer(): FormImporter {
		return new FormImporter( new SchemaParser(), new FormRepository( $this->wpdb ), new FieldPolicyRepository( $this->wpdb ), new Transaction( $this->wpdb ) );
	}

	/**
	 * Edits the grouped form in the temporary fixtures, as if changed in Kobo.
	 */
	private function changeFormInKobo(): void {
		$file  = $this->fixtures . '/assets/' . self::UID . '.json';
		$asset = json_decode( (string) file_get_contents( $file ), true );
		self::assertIsArray( $asset );
		$survey = [];
		foreach ( $asset['content']['survey'] as $row ) {
			$name = $row['name'] ?? null;
			if ( 'monthly_income' === $name ) {
				continue; // Removed.
			}
			if ( 'size' === $name ) {
				$row['type'] = 'decimal'; // Changed type.
			}
			if ( 'total_people' === $name ) {
				$row['type'] = 'geopoint'; // Gains a location warning.
			}
			$survey[] = $row;
			if ( 'services' === $name ) {
				$survey[] = [
					'$kuid' => 'g99',
					'name'  => 'water_source',
					'type'  => 'integer',
					'label' => [ 'Water source', 'Tushen ruwa' ],
				]; // Added.
			}
		}
		$asset['content']['survey']   = $survey;
		$asset['deployed_version_id'] = 'vSynthGrouped000000003';
		file_put_contents( $file, (string) json_encode( $asset ) );
	}

	public function test_fr12_reimport_reports_changes_and_reconciles_policies(): void {
		$first = $this->importer()->import( $this->connection, $this->client, self::UID );
		self::assertTrue( $first->created() );
		$this->policies->save(
			$first->form(),
			[
				'monthly_income' => FieldPolicy::ALLOWED,
				'total_people'   => FieldPolicy::ALLOWED,
				'household/size' => FieldPolicy::ALLOWED,
			],
			[]
		);
		$this->changeFormInKobo();

		$again   = $this->importer()->import( $this->connection, $this->client, self::UID );
		$changes = $again->changes();

		self::assertFalse( $again->created() );
		self::assertSame( $first->form()->id(), $again->form()->id() );
		self::assertSame( 'vSynthGrouped000000003', $again->form()->schemaVersion() );
		self::assertSame( [ 'water_source' ], $changes['added'] );
		self::assertSame( [ 'monthly_income' ], $changes['removed'] );
		$changed = array_column( $changes['changed'], 'what', 'path' );
		self::assertSame( [ 'type', 'kobo_type' ], $changed['household/size'] );
		self::assertContains( 'type', $changed['total_people'] );
		self::assertSame( [ 'monthly_income' ], $changes['orphaned_policies'] );
		self::assertSame( [ 'total_people' ], $changes['reblocked'] );

		$effective = $this->policies->effective( $again->form() );
		self::assertSame( FieldPolicy::BLOCKED, $effective['water_source'], 'New fields start Blocked' );
		self::assertSame( FieldPolicy::ALLOWED, $effective['household/size'], 'A type change alone keeps the decision' );
		self::assertSame( FieldPolicy::BLOCKED, $effective['total_people'], 'Became sensitive: re-blocked' );

		$orphans = $this->policies->orphaned( $again->form() );
		self::assertSame( [ 'monthly_income' ], array_map( static fn( FieldPolicy $p ): string => $p->path(), $orphans ) );
		self::assertSame( FieldPolicy::ALLOWED, $orphans[0]->policy(), 'Kept, not deleted' );
		self::assertSame( [ 'START TRANSACTION', 'COMMIT', 'START TRANSACTION', 'COMMIT' ], array_slice( $this->wpdb->transactions, -4 ), 'Policy save, then import in one transaction' );
	}

	public function test_first_import_reports_all_fields_as_added_and_writes_no_policies(): void {
		$result = $this->importer()->import( $this->connection, $this->client, self::UID );

		self::assertContains( 'household/members/member_age', $result->changes()['added'] );
		self::assertSame( [], $result->changes()['removed'] );
		self::assertSame( [], $result->changes()['orphaned_policies'] );
		self::assertArrayNotHasKey( 'wp_qonnect_field_policies', $this->wpdb->rows, 'Default deny needs no rows' );
	}

	public function test_unchanged_reimport_reports_nothing(): void {
		$this->importer()->import( $this->connection, $this->client, self::UID );

		$again = $this->importer()->import( $this->connection, $this->client, self::UID )->changes();

		self::assertSame( [], $again['added'] );
		self::assertSame( [], $again['removed'] );
		self::assertSame( [], $again['changed'] );
		self::assertSame( [], $again['reblocked'] );
	}

	private static function copyTree( string $from, string $to ): void {
		mkdir( $to, 0700, true );
		foreach ( (array) scandir( $from ) as $item ) {
			if ( ! is_string( $item ) || '.' === $item || '..' === $item ) {
				continue;
			}
			is_dir( "$from/$item" ) ? self::copyTree( "$from/$item", "$to/$item" ) : copy( "$from/$item", "$to/$item" );
		}
	}

	private static function removeTree( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( (array) scandir( $dir ) as $item ) {
			if ( ! is_string( $item ) || '.' === $item || '..' === $item ) {
				continue;
			}
			is_dir( "$dir/$item" ) ? self::removeTree( "$dir/$item" ) : unlink( "$dir/$item" );
		}
		rmdir( $dir );
	}
}
