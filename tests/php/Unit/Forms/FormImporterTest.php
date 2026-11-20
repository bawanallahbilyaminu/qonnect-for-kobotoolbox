<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Forms;

use Qonnect\Kobo\Connections\Connection;
use Qonnect\Kobo\Connections\ConnectionRepository;
use Qonnect\Kobo\Connections\TokenCipher;
use Qonnect\Kobo\Database\Transaction;
use Qonnect\Kobo\Forms\EmbedAccess;
use Qonnect\Kobo\Forms\FieldPolicyRepository;
use Qonnect\Kobo\Forms\Field;
use Qonnect\Kobo\Forms\FormImporter;
use Qonnect\Kobo\Forms\FormNotImportable;
use Qonnect\Kobo\Forms\FormNotSaved;
use Qonnect\Kobo\Forms\FormRepository;
use Qonnect\Kobo\Kobo\Client;
use Qonnect\Kobo\Kobo\Exceptions\NotFoundException;
use Qonnect\Kobo\Kobo\SchemaParser;
use Qonnect\Kobo\Tests\Support\InMemoryWpdb;
use Qonnect\Kobo\Tests\Support\InProcessTransport;
use Qonnect\Kobo\Tests\Support\RecordingLogger;
use Qonnect\Kobo\Tests\Unit\TestCase;

/**
 * Form import: snapshot, fields, languages and embed access (FR-11, FR-12,
 * FR-14, FR-25), stored through FormRepository.
 */
final class FormImporterTest extends TestCase {

	private const SIMPLE  = 'aSimpleFixture00000001';
	private const GROUPED = 'aGroupedFixture0000002';
	private const GEO     = 'aGeoFixture00000000003';
	private const DRAFT   = 'aDraftFixture000000004';
	private const BLOCK   = 'aBlockFixture000000005';
	private const TABLE   = 'wp_qonnect_forms';

	private InMemoryWpdb $wpdb;
	private InProcessTransport $http;
	private Connection $connection;
	private Client $client;

	protected function setUp(): void {
		parent::setUp();
		if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
			self::markTestSkipped( 'sodium is not available in this PHP build.' );
		}
		$this->wpdb       = new InMemoryWpdb();
		$this->http       = new InProcessTransport();
		$connections      = new ConnectionRepository( $this->wpdb, TokenCipher::fromSalts( 'synthetic-auth-key-forms-0123456789abcdef', 'synthetic-salt-forms-0123456789abcdef' ) );
		$this->connection = $connections->create( 'Sandbox', 'https://mock-kobo.test', 'synthetic-forms-token-0123' );
		$this->client     = new Client( $this->connection, $this->http, $connections, new RecordingLogger() );
	}

	private function importer(): FormImporter {
		return new FormImporter( new SchemaParser(), new FormRepository( $this->wpdb ), new FieldPolicyRepository( $this->wpdb ), new Transaction( $this->wpdb ) );
	}

	public function test_fr11_import_saves_a_snapshot_with_fields_languages_and_version(): void {
		$result  = $this->importer()->import( $this->connection, $this->client, self::GROUPED );
		$form    = $result->form();
		$created = $result->created();

		self::assertTrue( $created );
		self::assertSame( self::GROUPED, $form->assetUid() );
		self::assertSame( 'household_survey_synthetic', $form->xformIdString() );
		self::assertSame( 'Household survey (synthetic)', $form->name() );
		self::assertSame( 'vSynthGrouped000000002', $form->schemaVersion() );
		self::assertSame( 'https://ee.mock-kobo.test/i/synth002', $form->enketoUrl() );
		self::assertSame( 'https://ee.mock-kobo.test/synth002', $form->formUrl(), 'The full-page form, for the new-tab link' );
		self::assertSame( [ 'English (en)', 'Hausa (ha)' ], $form->languages() );
		self::assertTrue( $form->deployed() );

		$byPath = [];
		foreach ( $form->fields() as $field ) {
			$byPath[ $field->path() ] = $field;
		}
		self::assertArrayHasKey( 'household/members/member_age', $byPath, 'Repeat children get full paths' );
		self::assertSame( 'household/members', $byPath['household/members/member_age']->repeatPath() );
		self::assertSame( 'Shekaru', $byPath['household/members/member_age']->label( 'Hausa (ha)' ) );
		self::assertContains( 'identifier_name', $byPath['household/head_name']->privacyWarnings() );
		self::assertContains( 'free_text', $byPath['household/head_name']->privacyWarnings() );
	}

	public function test_fr14_privacy_warnings_survive_the_snapshot(): void {
		$form = $this->importer()->import( $this->connection, $this->client, self::GEO )->form();

		$warnings = [];
		foreach ( $form->fields() as $field ) {
			$warnings[ $field->path() ] = $field->privacyWarnings();
		}
		self::assertContains( 'location', $warnings['location'] );
		self::assertContains( 'media', $warnings['photo'] );
		self::assertContains( 'identifier_name', $warnings['caretaker_phone'] );
	}

	/**
	 * @return array<string, array{0: string, 1: bool|null, 2: string}>
	 */
	public static function embedCases(): array {
		return [
			'anonymous submissions on'     => [ self::GROUPED, true, EmbedAccess::WARNING_NONE ],
			'no anonymous grant'           => [ self::SIMPLE, false, EmbedAccess::WARNING_REQUIRED ],
			'anonymous may only view form' => [ self::GEO, false, EmbedAccess::WARNING_REQUIRED ],
		];
	}

	/**
	 * The fixture account has require_auth true, as real accounts often do.
	 *
	 * @dataProvider embedCases
	 */
	public function test_fr25_embed_access_is_recorded_per_form( string $uid, ?bool $anonymous, string $warning ): void {
		$form = $this->importer()->import( $this->connection, $this->client, $uid )->form();

		self::assertSame( $anonymous, $form->embedAccess()->anonymousSubmissions() );
		self::assertTrue( $form->embedAccess()->accountRequiresLogin() );
		self::assertSame( $warning, $form->embedAccess()->loginWarning() );
	}

	public function test_import_calls_only_the_asset_detail_and_me(): void {
		$this->importer()->import( $this->connection, $this->client, self::SIMPLE );

		self::assertSame(
			[ 'https://mock-kobo.test/api/v2/assets/' . self::SIMPLE . '/', 'https://mock-kobo.test/me/' ],
			array_map( static fn( array $r ): string => (string) strtok( $r['url'], '?' ), $this->http->requests ),
			'No submission data is fetched at import'
		);
	}

	public function test_stored_snapshot_keeps_the_raw_definition_and_versions(): void {
		$form   = $this->importer()->import( $this->connection, $this->client, self::GROUPED )->form();
		$stored = json_decode( (string) $this->wpdb->rows[ self::TABLE ][ $form->id() ]['schema_json'], true );

		self::assertIsArray( $stored );
		self::assertSame( FormImporter::SNAPSHOT_VERSION, $stored['snapshot_version'] );
		self::assertSame( 'vSynthGrouped000000002', $stored['deployed_version_id'] );
		self::assertSame( 'English (en)', $stored['default_language'] );
		self::assertSame( 'deployed', $stored['deployment_status'] );
		self::assertArrayHasKey( 'survey', $stored['content'] );
		self::assertSame( '{}', $this->wpdb->rows[ self::TABLE ][ $form->id() ]['settings_json'] );
	}

	public function test_reimport_refreshes_the_snapshot_and_keeps_the_id(): void {
		$first = $this->importer()->import( $this->connection, $this->client, self::GROUPED )->form();
		$this->wpdb->rows[ self::TABLE ][ $first->id() ]['name'] = 'Stale name';

		$result  = $this->importer()->import( $this->connection, $this->client, self::GROUPED );
		$again   = $result->form();
		$created = $result->created();

		self::assertFalse( $created );
		self::assertSame( $first->id(), $again->id() );
		self::assertSame( 'Household survey (synthetic)', $again->name() );
		self::assertCount( 1, $this->wpdb->rows[ self::TABLE ] );
	}

	public function test_fr25_undeployed_survey_is_refused(): void {
		try {
			$this->importer()->import( $this->connection, $this->client, self::DRAFT );
			self::fail( 'Expected FormNotImportable.' );
		} catch ( FormNotImportable $e ) {
			self::assertSame( FormNotImportable::REASON_NOT_DEPLOYED, $e->reason() );
		}
		self::assertArrayNotHasKey( self::TABLE, $this->wpdb->rows );
	}

	public function test_fr10_library_item_is_refused(): void {
		try {
			$this->importer()->import( $this->connection, $this->client, self::BLOCK );
			self::fail( 'Expected FormNotImportable.' );
		} catch ( FormNotImportable $e ) {
			self::assertSame( FormNotImportable::REASON_NOT_A_SURVEY, $e->reason() );
		}
	}

	public function test_unknown_asset_raises_not_found(): void {
		$this->expectException( NotFoundException::class );
		$this->importer()->import( $this->connection, $this->client, 'aNoSuchAsset' );
	}

	public function test_unsaved_connection_cannot_import(): void {
		$this->expectException( \InvalidArgumentException::class );
		$this->importer()->import( new Connection( null, 'Unsaved', 'https://mock-kobo.test', '' ), $this->client, self::SIMPLE );
	}

	public function test_database_failure_raises_form_not_saved(): void {
		$this->wpdb->failWrites = true;

		$this->expectException( FormNotSaved::class );
		$this->importer()->import( $this->connection, $this->client, self::SIMPLE );
	}

	public function test_repository_lists_registered_ids_by_asset(): void {
		$a = $this->importer()->import( $this->connection, $this->client, self::SIMPLE )->form();
		$b = $this->importer()->import( $this->connection, $this->client, self::GEO )->form();

		$repo = new FormRepository( $this->wpdb );
		self::assertSame(
			[
				self::SIMPLE => $a->id(),
				self::GEO    => $b->id(),
			],
			$repo->idsByAsset( (int) $this->connection->id() )
		);
		self::assertSame( [], $repo->idsByAsset( 999 ) );
		self::assertSame( $b->id(), ( $repo->findByAsset( (int) $this->connection->id(), self::GEO ) ?? self::fail( 'missing' ) )->id() );
		self::assertNull( $repo->findByAsset( 999, self::GEO ) );
	}

	public function test_fields_round_trip_through_storage(): void {
		$form     = $this->importer()->import( $this->connection, $this->client, self::GROUPED )->form();
		$reloaded = ( new FormRepository( $this->wpdb ) )->find( $form->id() );

		self::assertNotNull( $reloaded );
		self::assertSame(
			array_map( static fn( Field $f ): array => $f->toArray(), $form->fields() ),
			array_map( static fn( Field $f ): array => $f->toArray(), $reloaded->fields() )
		);
	}
}
