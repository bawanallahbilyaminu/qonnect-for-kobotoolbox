<?php
/**
 * Connection storage.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Connections;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Database\Schema;

/**
 * Reads and writes {prefix}qonnect_connections (FR-01, FR-03, FR-05).
 *
 * - Tokens are stored only as TokenCipher output and never returned in plain
 *   text, except by tokenForClient() for Kobo\Client (SEC-02).
 * - A token that no longer decrypts (salts or QONNECT_ENCRYPTION_KEY
 *   changed) marks the connection needs_reauth instead of throwing; it
 *   returns to active when the token is re-entered or decrypts again.
 * - Changing the server URL requires the token again (replaceCredentials()),
 *   so a token is never sent to a server it was not entered for.
 */
final class ConnectionRepository implements TokenSource {

	/**
	 * WordPress database handle.
	 *
	 * @var \wpdb
	 */
	private \wpdb $wpdb;

	/**
	 * Token cipher.
	 *
	 * @var TokenCipher
	 */
	private TokenCipher $cipher;

	/**
	 * Table name with prefix.
	 *
	 * @var string
	 */
	private string $table;

	/**
	 * Constructor.
	 *
	 * @param \wpdb       $wpdb   WordPress database handle.
	 * @param TokenCipher $cipher Token cipher.
	 */
	public function __construct( \wpdb $wpdb, TokenCipher $cipher ) {
		$this->wpdb   = $wpdb;
		$this->cipher = $cipher;
		$this->table  = ( new Schema( $wpdb ) )->table( 'connections' );
	}

	/**
	 * Saves a new connection with its token encrypted.
	 *
	 * @param string      $name         Display name.
	 * @param string      $serverUrl    Kobo server base URL.
	 * @param string      $token        Plain API token (encrypted before it is written).
	 * @param string|null $koboUsername Username confirmed by validation.
	 * @throws CipherException    When the token is empty or cannot be encrypted.
	 * @throws ConnectionNotSaved When the row cannot be written.
	 */
	public function create( string $name, string $serverUrl, #[\SensitiveParameter] string $token, ?string $koboUsername = null ): Connection {
		$cipher = $this->cipher->encrypt( $token );
		$now    = self::now();
		$wpdb   = $this->wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table owned by this repository.
		$written = $wpdb->insert(
			$this->table,
			[
				'name'          => $name,
				'server_url'    => $serverUrl,
				'token_cipher'  => $cipher,
				'kobo_username' => $koboUsername,
				'status'        => Connection::STATUS_ACTIVE,
				'created_at'    => $now,
				'updated_at'    => $now,
				'verified_at'   => null === $koboUsername ? null : $now,
			],
			[ '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ]
		);
		if ( false === $written || (int) $wpdb->insert_id < 1 ) {
			throw new ConnectionNotSaved( esc_html( 'The connection could not be saved.' ) );
		}
		return new Connection( (int) $wpdb->insert_id, $name, $serverUrl, $cipher, $koboUsername, Connection::STATUS_ACTIVE, $now, $now, null === $koboUsername ? null : $now );
	}

	/**
	 * One connection by id.
	 *
	 * @param int $id Connection id.
	 */
	public function find( int $id ): ?Connection {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, admin and cron paths only.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, name, server_url, token_cipher, kobo_username, status, created_at, updated_at, verified_at FROM %i WHERE id = %d', $this->table, $id ), ARRAY_A );
		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/**
	 * Every connection, oldest first.
	 *
	 * @return Connection[]
	 */
	public function all(): array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, admin and cron paths only.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name, server_url, token_cipher, kobo_username, status, created_at, updated_at, verified_at FROM %i ORDER BY id ASC', $this->table ), ARRAY_A );
		$out  = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			if ( is_array( $row ) ) {
				$out[] = self::hydrate( $row );
			}
		}
		return $out;
	}

	/**
	 * Renames a connection.
	 *
	 * @param int    $id   Connection id.
	 * @param string $name New display name.
	 * @return Connection|null The updated connection, or null when it does not exist.
	 * @throws ConnectionNotSaved When the row cannot be written.
	 */
	public function rename( int $id, string $name ): ?Connection {
		if ( null === $this->find( $id ) ) {
			return null;
		}
		$this->write( $id, [ 'name' => $name ] );
		return $this->find( $id );
	}

	/**
	 * Replaces the server and token together (re-entry after needs_reauth, or
	 * moving to another server) and sets the connection active.
	 *
	 * @param int         $id           Connection id.
	 * @param string      $serverUrl    Kobo server base URL.
	 * @param string      $token        Plain API token (encrypted before it is written).
	 * @param string|null $koboUsername Username confirmed by validation.
	 * @return Connection|null The updated connection, or null when it does not exist.
	 * @throws CipherException    When the token is empty or cannot be encrypted.
	 * @throws ConnectionNotSaved When the row cannot be written.
	 */
	public function replaceCredentials( int $id, string $serverUrl, #[\SensitiveParameter] string $token, ?string $koboUsername = null ): ?Connection {
		if ( null === $this->find( $id ) ) {
			return null;
		}
		$this->write(
			$id,
			[
				'server_url'    => $serverUrl,
				'token_cipher'  => $this->cipher->encrypt( $token ),
				'kobo_username' => $koboUsername,
				'status'        => Connection::STATUS_ACTIVE,
				'verified_at'   => null === $koboUsername ? null : gmdate( 'Y-m-d H:i:s' ),
			]
		);
		return $this->find( $id );
	}

	/**
	 * Deletes the connection row.
	 *
	 * Its forms, field policies, submissions and cache (FR-05) are removed by
	 * the service that owns those tables, before this is called.
	 *
	 * @param int $id Connection id.
	 * @return bool Whether a row was deleted.
	 */
	public function delete( int $id ): bool {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table owned by this repository.
		$deleted = $wpdb->delete( $this->table, [ 'id' => $id ], [ '%d' ] );
		return is_int( $deleted ) && $deleted > 0;
	}

	/**
	 * Checks that the stored token still decrypts and records the result,
	 * without returning the token. For admin screens and the Status page.
	 *
	 * @param Connection $connection Saved connection.
	 * @return Connection The connection with its current status.
	 * @throws CipherUnavailable When encryption cannot run on this site at all.
	 */
	public function verifyToken( Connection $connection ): Connection {
		$readable = null !== $this->decryptOrMark( $connection );
		$status   = $readable ? Connection::STATUS_ACTIVE : Connection::STATUS_NEEDS_REAUTH;
		return new Connection( $connection->id(), $connection->name(), $connection->serverUrl(), $connection->tokenCipher(), $connection->koboUsername(), $status, $connection->createdAt(), $connection->updatedAt(), $connection->verifiedAt() );
	}

	/**
	 * Marks a connection needs_reauth, e.g. when Kobo rejects its token.
	 *
	 * @param int $id Connection id.
	 * @throws ConnectionNotSaved When the row cannot be written.
	 */
	public function markNeedsReauth( int $id ): void {
		$this->write( $id, [ 'status' => Connection::STATUS_NEEDS_REAUTH ] );
	}

	/**
	 * Records the username Kobo confirmed for the stored token and sets the
	 * connection active.
	 *
	 * @param int    $id           Connection id.
	 * @param string $koboUsername Username from /me/.
	 * @return Connection|null The updated connection, or null when it does not exist.
	 * @throws ConnectionNotSaved When the row cannot be written.
	 */
	public function confirmUsername( int $id, string $koboUsername ): ?Connection {
		if ( null === $this->find( $id ) ) {
			return null;
		}
		$this->write(
			$id,
			[
				'kobo_username' => $koboUsername,
				'status'        => Connection::STATUS_ACTIVE,
				'verified_at'   => gmdate( 'Y-m-d H:i:s' ),
			]
		);
		return $this->find( $id );
	}

	/**
	 * The plain token, for Kobo\Client only (SEC-02).
	 *
	 * @param Connection $connection Saved connection.
	 * @return string|null The token, or null when it no longer decrypts (the
	 *                     connection is then marked needs_reauth).
	 * @throws CipherUnavailable When encryption cannot run on this site at all.
	 */
	public function tokenForClient( Connection $connection ): ?string {
		return $this->decryptOrMark( $connection );
	}

	/**
	 * Decrypts the token and keeps the stored status in step with the result.
	 *
	 * @param Connection $connection Connection.
	 * @throws CipherUnavailable Not a token problem: re-entering would not help, so nothing is marked.
	 */
	private function decryptOrMark( Connection $connection ): ?string {
		try {
			$token = $this->cipher->decrypt( $connection->tokenCipher() );
		} catch ( DecryptionFailed $e ) {
			$this->setStatus( $connection, Connection::STATUS_NEEDS_REAUTH );
			return null;
		}
		$this->setStatus( $connection, Connection::STATUS_ACTIVE );
		return $token;
	}

	/**
	 * Writes the status when it differs from what the connection last showed.
	 *
	 * @param Connection $connection Connection.
	 * @param string     $status     New status.
	 */
	private function setStatus( Connection $connection, string $status ): void {
		$id = $connection->id();
		if ( null === $id || $connection->status() === $status ) {
			return;
		}
		try {
			$this->write( $id, [ 'status' => $status ] );
		} catch ( ConnectionNotSaved $e ) {
			// The caller still gets the right answer; the status is retried next time.
			unset( $e );
		}
	}

	/**
	 * Updates columns of one row and its updated_at.
	 *
	 * @param int                       $id      Connection id.
	 * @param array<string, string|null> $columns Column values.
	 * @throws ConnectionNotSaved When the row cannot be written.
	 */
	private function write( int $id, array $columns ): void {
		$columns['updated_at'] = self::now();
		$wpdb                  = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table owned by this repository.
		$updated = $wpdb->update( $this->table, $columns, [ 'id' => $id ], array_fill( 0, count( $columns ), '%s' ), [ '%d' ] );
		if ( false === $updated ) {
			throw new ConnectionNotSaved( esc_html( 'The connection could not be updated.' ) );
		}
	}

	/**
	 * Row to entity.
	 *
	 * @param array<mixed> $row Database row.
	 */
	private static function hydrate( array $row ): Connection {
		return new Connection(
			(int) $row['id'],
			(string) $row['name'],
			(string) $row['server_url'],
			(string) $row['token_cipher'],
			isset( $row['kobo_username'] ) && '' !== $row['kobo_username'] ? (string) $row['kobo_username'] : null,
			isset( $row['status'] ) && '' !== $row['status'] ? (string) $row['status'] : Connection::STATUS_ACTIVE,
			isset( $row['created_at'] ) ? (string) $row['created_at'] : null,
			isset( $row['updated_at'] ) ? (string) $row['updated_at'] : null,
			isset( $row['verified_at'] ) && '' !== $row['verified_at'] ? (string) $row['verified_at'] : null
		);
	}

	/**
	 * Current UTC time for the timestamp columns.
	 */
	private static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}
}
