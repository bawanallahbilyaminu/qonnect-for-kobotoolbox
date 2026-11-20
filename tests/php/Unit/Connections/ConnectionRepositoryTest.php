<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Connections;

use Qonnect\Kobo\Connections\CipherException;
use Qonnect\Kobo\Connections\CipherUnavailable;
use Qonnect\Kobo\Connections\Connection;
use Qonnect\Kobo\Connections\ConnectionNotSaved;
use Qonnect\Kobo\Connections\ConnectionRepository;
use Qonnect\Kobo\Connections\EmptyToken;
use Qonnect\Kobo\Connections\TokenCipher;
use Qonnect\Kobo\Kobo\Client;
use Qonnect\Kobo\Kobo\Exceptions\TokenUnreadableException;
use Qonnect\Kobo\Tests\Support\InMemoryWpdb;
use Qonnect\Kobo\Tests\Support\InProcessTransport;
use Qonnect\Kobo\Tests\Support\RecordingLogger;
use Qonnect\Kobo\Tests\Unit\TestCase;

/**
 * ConnectionRepository: CRUD, encrypted storage and needs_reauth (FR-01,
 * FR-03, FR-05, SEC-01, SEC-02, R12).
 */
final class ConnectionRepositoryTest extends TestCase {

	private const TABLE  = 'wp_qonnect_connections';
	private const TOKEN  = 'synthetictoken0123456789abcdef0123456789';
	private const SERVER = 'http://mock-kobo.test';

	private InMemoryWpdb $wpdb;

	protected function setUp(): void {
		parent::setUp();
		if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
			self::markTestSkipped( 'sodium is not available in this PHP build.' );
		}
		$this->wpdb = new InMemoryWpdb();
	}

	private static function cipher( string $salt = 'synthetic-secure-auth-salt-one-0123456789abcdefghij' ): TokenCipher {
		return TokenCipher::fromSalts( 'synthetic-auth-key-0123456789abcdefghijklmnopqrstuvwxyz', $salt );
	}

	private function repo( ?TokenCipher $cipher = null ): ConnectionRepository {
		return new ConnectionRepository( $this->wpdb, $cipher ?? self::cipher() );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function row( int $id ): array {
		return $this->wpdb->rows[ self::TABLE ][ $id ];
	}

	public function test_fr03_create_stores_only_the_encrypted_token(): void {
		$connection = $this->repo()->create( 'Sandbox', self::SERVER, self::TOKEN, 'synthetic_user' );
		$row        = $this->row( (int) $connection->id() );

		self::assertSame( 1, $connection->id() );
		self::assertStringStartsWith( TokenCipher::VERSION_PREFIX, (string) $row['token_cipher'] );
		self::assertStringNotContainsString( self::TOKEN, (string) json_encode( $this->wpdb->rows ) );
		self::assertSame( self::TOKEN, self::cipher()->decrypt( (string) $row['token_cipher'] ) );
		self::assertSame( Connection::STATUS_ACTIVE, $row['status'] );
		self::assertArrayNotHasKey( 'webhook_secret', $row, 'The plugin keeps no webhook secret (schema 9)' );
		self::assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', (string) $row['created_at'] );
		self::assertSame( $row['created_at'], $row['updated_at'] );
	}

	public function test_fr01_find_and_all_read_saved_connections(): void {
		$repo = $this->repo();
		$repo->create( 'First', self::SERVER, self::TOKEN, 'user_one' );
		$repo->create( 'Second', 'https://eu.mock-kobo.test', self::TOKEN . 'b' );

		$first = $repo->find( 1 );

		self::assertNotNull( $first );
		self::assertSame( 'First', $first->name() );
		self::assertSame( self::SERVER, $first->serverUrl() );
		self::assertSame( 'user_one', $first->koboUsername() );
		self::assertFalse( $first->needsReauth() );
		self::assertSame( [ 'First', 'Second' ], array_map( static fn( Connection $c ): string => $c->name(), $repo->all() ) );
		self::assertNull( $repo->all()[1]->koboUsername() );
		self::assertNull( $repo->find( 99 ) );
	}

	public function test_reads_never_select_the_webhook_secret(): void {
		$repo = $this->repo();
		$repo->create( 'Sandbox', self::SERVER, self::TOKEN );
		$repo->find( 1 );
		$repo->all();

		foreach ( $this->wpdb->prepared as $sql ) {
			self::assertStringNotContainsString( 'webhook_secret', $sql );
		}
	}

	public function test_rename_changes_only_the_name(): void {
		$repo   = $this->repo();
		$before = $this->row( (int) $repo->create( 'Old', self::SERVER, self::TOKEN )->id() );

		$renamed = $repo->rename( 1, 'New' );

		self::assertNotNull( $renamed );
		self::assertSame( 'New', $renamed->name() );
		self::assertSame( $before['token_cipher'], $this->row( 1 )['token_cipher'] );
		self::assertSame( self::SERVER, $this->row( 1 )['server_url'] );
		self::assertNull( $repo->rename( 99, 'Nobody' ) );
	}

	public function test_replace_credentials_re_encrypts_and_sets_server_and_username(): void {
		$repo   = $this->repo();
		$before = $this->row( (int) $repo->create( 'Sandbox', self::SERVER, self::TOKEN, 'user_one' )->id() );

		$updated = $repo->replaceCredentials( 1, 'https://eu.mock-kobo.test', 'newsynthetictoken9876543210', 'user_two' );

		self::assertNotNull( $updated );
		self::assertSame( 'https://eu.mock-kobo.test', $updated->serverUrl() );
		self::assertSame( 'user_two', $updated->koboUsername() );
		self::assertNotSame( $before['token_cipher'], $this->row( 1 )['token_cipher'] );
		self::assertSame( 'newsynthetictoken9876543210', $repo->tokenForClient( $updated ) );
		self::assertNull( $repo->replaceCredentials( 99, self::SERVER, self::TOKEN ) );
	}

	public function test_verified_at_records_the_last_kobo_confirmation(): void {
		$repo      = $this->repo();
		$checked   = $repo->create( 'Checked', self::SERVER, self::TOKEN, 'user_one' );
		$unchecked = $repo->create( 'Unchecked', self::SERVER, self::TOKEN );

		self::assertNotNull( $checked->verifiedAt(), 'A username means Kobo confirmed the token' );
		self::assertNull( $unchecked->verifiedAt() );

		$this->wpdb->rows[ self::TABLE ][1]['verified_at'] = '2026-01-01 00:00:00';
		$repo->markNeedsReauth( 1 );
		self::assertSame( '2026-01-01 00:00:00', ( $repo->find( 1 ) ?? self::fail( 'missing' ) )->verifiedAt(), 'Marking needs_reauth keeps the last confirmation' );

		$confirmed = $repo->confirmUsername( 2, 'user_two' );
		self::assertNotNull( $confirmed );
		self::assertNotNull( $confirmed->verifiedAt() );
		self::assertNotSame( '2026-01-01 00:00:00', ( $repo->replaceCredentials( 1, self::SERVER, self::TOKEN, 'user_one' ) ?? self::fail( 'missing' ) )->verifiedAt() );
	}

	public function test_fr05_delete_removes_the_row(): void {
		$repo = $this->repo();
		$repo->create( 'Sandbox', self::SERVER, self::TOKEN );

		self::assertTrue( $repo->delete( 1 ) );
		self::assertNull( $repo->find( 1 ) );
		self::assertFalse( $repo->delete( 1 ), 'Deleting twice reports nothing deleted' );
	}

	public function test_sec02_token_for_client_is_the_only_way_to_the_plain_token(): void {
		$repo       = $this->repo();
		$connection = $repo->create( 'Sandbox', self::SERVER, self::TOKEN );

		self::assertSame( self::TOKEN, $repo->tokenForClient( $connection ) );
		self::assertNotSame( self::TOKEN, $connection->tokenCipher() );
		foreach ( get_class_methods( ConnectionRepository::class ) as $method ) {
			if ( 'tokenForClient' !== $method && '__construct' !== $method ) {
				self::assertStringNotContainsStringIgnoringCase( 'token', (string) ( new \ReflectionMethod( ConnectionRepository::class, $method ) )->getReturnType(), $method );
			}
		}
	}

	public function test_r12_rotated_key_marks_needs_reauth_instead_of_throwing(): void {
		$this->repo()->create( 'Sandbox', self::SERVER, self::TOKEN );
		$rotated    = $this->repo( self::cipher( 'synthetic-secure-auth-salt-ROTATED-0123456789' ) );
		$connection = $rotated->find( 1 );
		self::assertNotNull( $connection );

		self::assertNull( $rotated->tokenForClient( $connection ) );
		self::assertSame( Connection::STATUS_NEEDS_REAUTH, $this->row( 1 )['status'] );
		self::assertTrue( ( $rotated->find( 1 ) ?? $connection )->needsReauth() );
	}

	public function test_r12_verify_token_reports_and_records_status_without_returning_it(): void {
		$this->repo()->create( 'Sandbox', self::SERVER, self::TOKEN );
		$rotated = $this->repo( self::cipher( 'synthetic-secure-auth-salt-ROTATED-0123456789' ) );

		$checked = $rotated->verifyToken( $rotated->find( 1 ) ?? self::fail( 'missing' ) );

		self::assertTrue( $checked->needsReauth() );
		self::assertSame( Connection::STATUS_NEEDS_REAUTH, $this->row( 1 )['status'] );
	}

	public function test_r12_status_recovers_when_the_original_key_returns(): void {
		$this->repo()->create( 'Sandbox', self::SERVER, self::TOKEN );
		$rotated = $this->repo( self::cipher( 'synthetic-secure-auth-salt-ROTATED-0123456789' ) );
		$rotated->verifyToken( $rotated->find( 1 ) ?? self::fail( 'missing' ) );

		$original = $this->repo();
		$restored = $original->verifyToken( $original->find( 1 ) ?? self::fail( 'missing' ) );

		self::assertFalse( $restored->needsReauth() );
		self::assertSame( Connection::STATUS_ACTIVE, $this->row( 1 )['status'] );
	}

	public function test_r12_re_entering_the_token_clears_needs_reauth(): void {
		$this->repo()->create( 'Sandbox', self::SERVER, self::TOKEN );
		$rotated = $this->repo( self::cipher( 'synthetic-secure-auth-salt-ROTATED-0123456789' ) );
		$rotated->tokenForClient( $rotated->find( 1 ) ?? self::fail( 'missing' ) );

		$updated = $rotated->replaceCredentials( 1, self::SERVER, self::TOKEN );

		self::assertNotNull( $updated );
		self::assertFalse( $updated->needsReauth() );
		self::assertSame( self::TOKEN, $rotated->tokenForClient( $updated ) );
	}

	public function test_r12_client_reports_unreadable_token_and_connection_is_marked(): void {
		$this->repo()->create( 'Sandbox', self::SERVER, self::TOKEN );
		$rotated = $this->repo( self::cipher( 'synthetic-secure-auth-salt-ROTATED-0123456789' ) );
		$http    = new InProcessTransport();
		$client  = new Client( $rotated->find( 1 ) ?? self::fail( 'missing' ), $http, $rotated, new RecordingLogger() );

		try {
			$client->whoAmI();
			self::fail( 'Expected TokenUnreadableException.' );
		} catch ( TokenUnreadableException $e ) {
			self::assertSame( 'token_unreadable', $e->errorCode() );
		}
		self::assertSame( [], $http->requests, 'Nothing is sent to Kobo' );
		self::assertSame( Connection::STATUS_NEEDS_REAUTH, $this->row( 1 )['status'] );
	}

	public function test_client_uses_the_repository_token_against_the_mock_server(): void {
		$repo   = $this->repo();
		$http   = new InProcessTransport();
		$client = new Client( $repo->create( 'Sandbox', self::SERVER, self::TOKEN ), $http, $repo, new RecordingLogger() );

		self::assertSame( 'synthetic_user', $client->whoAmI() );
		self::assertSame( 'Token ' . self::TOKEN, $http->requests[0]['headers']['Authorization'] );
	}

	public function test_cipher_unavailable_is_raised_and_nothing_is_marked(): void {
		$this->repo()->create( 'Sandbox', self::SERVER, self::TOKEN );
		$broken = $this->repo( TokenCipher::fromSalts( 'synthetic-auth-key', 'synthetic-salt', false ) );

		try {
			$broken->tokenForClient( $broken->find( 1 ) ?? self::fail( 'missing' ) );
			self::fail( 'Expected CipherUnavailable.' );
		} catch ( CipherUnavailable $e ) {
			self::assertSame( Connection::STATUS_ACTIVE, $this->row( 1 )['status'], 'A site problem is not a token problem' );
		}
	}

	public function test_empty_token_is_refused_and_nothing_is_written(): void {
		try {
			$this->repo()->create( 'Sandbox', self::SERVER, '  ' );
			self::fail( 'Expected EmptyToken.' );
		} catch ( EmptyToken $e ) {
			self::assertSame( [], $this->wpdb->rows );
		}
	}

	public function test_database_failure_raises_connection_not_saved(): void {
		$this->wpdb->failWrites = true;

		$this->expectException( ConnectionNotSaved::class );
		$this->repo()->create( 'Sandbox', self::SERVER, self::TOKEN );
	}

	public function test_sec02_token_never_appears_in_exceptions_or_debug_output(): void {
		$repo       = $this->repo();
		$connection = $repo->create( 'Sandbox', self::SERVER, self::TOKEN );
		$failing    = new InMemoryWpdb();

		$failing->failWrites = true;
		$scenarios           = [
			'insert fails'   => static fn() => ( new ConnectionRepository( $failing, self::cipher() ) )->create( 'Sandbox', self::SERVER, self::TOKEN ),
			'update fails'   => function () use ( $failing ): void {
				$failing->rows[ self::TABLE ][1] = $this->row( 1 );
				( new ConnectionRepository( $failing, self::cipher() ) )->replaceCredentials( 1, self::SERVER, self::TOKEN );
			},
			'cipher missing' => static fn() => ( new ConnectionRepository( $failing, TokenCipher::fromSalts( 'a-key', 'a-salt', false ) ) )->create( 'Sandbox', self::SERVER, self::TOKEN ),
			'keys unset'     => static fn() => ( new ConnectionRepository( $failing, TokenCipher::fromSalts( '', '' ) ) )->create( 'Sandbox', self::SERVER, self::TOKEN ),
		];
		$prefix              = substr( self::TOKEN, 0, 15 );

		foreach ( $scenarios as $name => $call ) {
			try {
				$call();
				self::fail( "Expected an exception for {$name}." );
			} catch ( ConnectionNotSaved | CipherException $e ) {
				self::assertStringNotContainsString( self::TOKEN, $e->getMessage(), $name );
				if ( PHP_VERSION_ID >= 80200 ) {
					self::assertStringNotContainsString( $prefix, $e->getTraceAsString(), "{$name}: token in trace" );
				}
			}
		}

		$dump = print_r( $connection, true ) . print_r( $repo, true ) . var_export( $connection->__debugInfo(), true );
		self::assertStringNotContainsString( self::TOKEN, $dump );
		self::assertStringNotContainsString( $connection->tokenCipher(), print_r( $connection, true ) );
	}
}
