<?php
/**
 * Registered form storage.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Forms;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Database\Schema;

/**
 * Reads and writes {prefix}qonnect_forms (FR-11). One row per connection and
 * asset (uq_conn_asset); saving the same asset again refreshes its snapshot
 * and keeps the row id, so field policies and synced data stay attached.
 */
final class FormRepository {

	/**
	 * WordPress database handle.
	 *
	 * @var \wpdb
	 */
	private \wpdb $wpdb;

	/**
	 * Table name with prefix.
	 *
	 * @var string
	 */
	private string $table;

	/**
	 * Constructor.
	 *
	 * @param \wpdb $wpdb WordPress database handle.
	 */
	public function __construct( \wpdb $wpdb ) {
		$this->wpdb  = $wpdb;
		$this->table = ( new Schema( $wpdb ) )->table( 'forms' );
	}

	/**
	 * Inserts a form, or refreshes the snapshot of an already registered one.
	 *
	 * @param int                  $connectionId  Connection id.
	 * @param string               $assetUid      Asset uid.
	 * @param string               $xformIdString XForm id string.
	 * @param string               $name          Form name.
	 * @param string|null          $enketoUrl     Enketo URL.
	 * @param array<string, mixed> $schema        Schema snapshot.
	 * @param string|null          $schemaVersion Kobo version id.
	 * @return array{0: Form, 1: bool} The form and whether it was created.
	 * @throws FormNotSaved When the row cannot be written.
	 */
	public function save( int $connectionId, string $assetUid, string $xformIdString, string $name, ?string $enketoUrl, array $schema, ?string $schemaVersion ): array {
		$json = wp_json_encode( $schema );
		if ( ! is_string( $json ) ) {
			throw new FormNotSaved( esc_html( 'The form definition could not be encoded.' ) );
		}
		$now      = gmdate( 'Y-m-d H:i:s' );
		$existing = $this->findByAsset( $connectionId, $assetUid );
		$columns  = [
			'xform_id_string' => $xformIdString,
			'name'            => $name,
			'enketo_url'      => $enketoUrl,
			'schema_json'     => $json,
			'schema_version'  => $schemaVersion,
			'updated_at'      => $now,
		];
		$wpdb     = $this->wpdb;

		if ( null !== $existing ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table owned by this repository.
			$updated = $wpdb->update( $this->table, $columns, [ 'id' => $existing->id() ], array_fill( 0, count( $columns ), '%s' ), [ '%d' ] );
			if ( false === $updated ) {
				throw new FormNotSaved( esc_html( 'The form could not be updated.' ) );
			}
			return [ $this->find( $existing->id() ) ?? $existing, false ];
		}

		$row = [
			'connection_id' => $connectionId,
			'asset_uid'     => $assetUid,
			'settings_json' => '{}',
			'sync_status'   => 'idle',
			'created_at'    => $now,
		] + $columns;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table owned by this repository.
		$written = $wpdb->insert( $this->table, $row, array_merge( [ '%d' ], array_fill( 0, count( $row ) - 1, '%s' ) ) );
		if ( false === $written || (int) $wpdb->insert_id < 1 ) {
			throw new FormNotSaved( esc_html( 'The form could not be saved.' ) );
		}
		$form = $this->find( (int) $wpdb->insert_id );
		if ( null === $form ) {
			throw new FormNotSaved( esc_html( 'The form could not be read back.' ) );
		}
		return [ $form, true ];
	}

	/**
	 * One form by id.
	 *
	 * @param int $id Form id.
	 */
	public function find( int $id ): ?Form {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, admin paths only.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, connection_id, asset_uid, xform_id_string, name, enketo_url, schema_json, schema_version, settings_json, created_at, updated_at, published_at FROM %i WHERE id = %d', $this->table, $id ), ARRAY_A );
		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/**
	 * The form registered for an asset on a connection.
	 *
	 * @param int    $connectionId Connection id.
	 * @param string $assetUid     Asset uid.
	 */
	public function findByAsset( int $connectionId, string $assetUid ): ?Form {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, admin paths only.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, connection_id, asset_uid, xform_id_string, name, enketo_url, schema_json, schema_version, settings_json, created_at, updated_at, published_at FROM %i WHERE connection_id = %d AND asset_uid = %s', $this->table, $connectionId, $assetUid ), ARRAY_A );
		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/**
	 * Registered form ids of a connection, keyed by asset uid.
	 *
	 * @param int $connectionId Connection id.
	 * @return array<string, int>
	 */
	public function idsByAsset( int $connectionId ): array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, admin paths only.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, asset_uid FROM %i WHERE connection_id = %d ORDER BY id ASC', $this->table, $connectionId ), ARRAY_A );
		$out  = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			if ( is_array( $row ) ) {
				$out[ (string) $row['asset_uid'] ] = (int) $row['id'];
			}
		}
		return $out;
	}

	/**
	 * Saves settings_json; keys not in $settings are kept.
	 *
	 * @param int                  $id       Form id.
	 * @param array<string, mixed> $settings Keys to set.
	 * @return Form|null The updated form, or null when it does not exist.
	 * @throws FormNotSaved When the row cannot be written.
	 */
	public function saveSettings( int $id, array $settings ): ?Form {
		$form = $this->find( $id );
		if ( null === $form ) {
			return null;
		}
		$json = wp_json_encode( array_merge( $form->settings(), $settings ) );
		if ( ! is_string( $json ) ) {
			throw new FormNotSaved( esc_html( 'The form settings could not be encoded.' ) );
		}
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table owned by this repository.
		$ok = $wpdb->update(
			$this->table,
			[
				'settings_json' => $json,
				'updated_at'    => gmdate( 'Y-m-d H:i:s' ),
			],
			[ 'id' => $id ],
			[ '%s', '%s' ],
			[ '%d' ]
		);
		if ( false === $ok ) {
			throw new FormNotSaved( esc_html( 'The form settings could not be saved.' ) );
		}
		return $this->find( $id );
	}

	/**
	 * Publishes a form's shared fields to visitors, or withdraws them (FR-16).
	 * Publishing again keeps the first publication time.
	 *
	 * @param int  $id        Form id.
	 * @param bool $published Whether visitors may see the shared fields.
	 * @return Form|null The updated form, or null when it does not exist.
	 * @throws FormNotSaved When the row cannot be written.
	 */
	public function setPublished( int $id, bool $published ): ?Form {
		$form = $this->find( $id );
		if ( null === $form ) {
			return null;
		}
		if ( $form->published() === $published ) {
			return $form;
		}
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table owned by this repository.
		$ok = $wpdb->update(
			$this->table,
			[
				'published_at' => $published ? gmdate( 'Y-m-d H:i:s' ) : null,
				'updated_at'   => gmdate( 'Y-m-d H:i:s' ),
			],
			[ 'id' => $id ],
			[ '%s', '%s' ],
			[ '%d' ]
		);
		if ( false === $ok ) {
			throw new FormNotSaved( esc_html( 'The form could not be published or unpublished.' ) );
		}
		return $this->find( $id );
	}

	/**
	 * Every published form, in name order.
	 *
	 * @return Form[]
	 */
	public function published(): array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table owned by this repository.
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT id FROM %i WHERE published_at IS NOT NULL ORDER BY id ASC', $this->table ), ARRAY_A );
		$forms = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$form = is_array( $row ) && isset( $row['id'] ) ? $this->find( (int) $row['id'] ) : null;
			if ( null !== $form ) {
				$forms[] = $form;
			}
		}
		usort( $forms, [ self::class, 'byName' ] );
		return $forms;
	}

	/**
	 * Sort order of forms: by name, then id.
	 *
	 * @param Form $a Form.
	 * @param Form $b Form.
	 */
	public static function byName( Form $a, Form $b ): int {
		$cmp = strcasecmp( $a->name(), $b->name() );
		return 0 !== $cmp ? $cmp : $a->id() <=> $b->id();
	}

	/**
	 * Ids of every registered form, in id order.
	 *
	 * @return int[]
	 */
	public function allIds(): array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table owned by this repository.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id FROM %i ORDER BY id ASC', $this->table ), ARRAY_A );
		$ids  = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) ) {
				$ids[] = (int) $row['id'];
			}
		}
		return $ids;
	}

	/**
	 * Every form of a connection, in id order.
	 *
	 * @param int $connectionId Connection id.
	 * @return Form[]
	 */
	public function forConnection( int $connectionId ): array {
		$ids = $this->idsForConnection( $connectionId );
		sort( $ids );
		$forms = [];
		foreach ( $ids as $id ) {
			$form = $this->find( $id );
			if ( null !== $form ) {
				$forms[] = $form;
			}
		}
		return $forms;
	}

	/**
	 * Ids of every form of a connection.
	 *
	 * @param int $connectionId Connection id.
	 * @return int[]
	 */
	public function idsForConnection( int $connectionId ): array {
		return array_values( $this->idsByAsset( $connectionId ) );
	}

	/**
	 * Deletes every form of a connection (FR-05 cascade).
	 *
	 * @param int $connectionId Connection id.
	 * @return int Rows deleted.
	 * @throws FormNotSaved When the delete fails.
	 */
	public function deleteForConnection( int $connectionId ): int {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table owned by this repository.
		$count = $wpdb->delete( $this->table, [ 'connection_id' => $connectionId ], [ '%d' ] );
		if ( false === $count ) {
			throw new FormNotSaved( esc_html( 'The forms could not be deleted.' ) );
		}
		return (int) $count;
	}

	/**
	 * Row to entity.
	 *
	 * @param array<mixed> $row Database row.
	 */
	private static function hydrate( array $row ): Form {
		return new Form(
			(int) $row['id'],
			(int) $row['connection_id'],
			(string) $row['asset_uid'],
			(string) $row['xform_id_string'],
			(string) $row['name'],
			isset( $row['enketo_url'] ) && '' !== $row['enketo_url'] ? (string) $row['enketo_url'] : null,
			self::decode( $row['schema_json'] ?? '' ),
			isset( $row['schema_version'] ) && '' !== $row['schema_version'] ? (string) $row['schema_version'] : null,
			isset( $row['created_at'] ) ? (string) $row['created_at'] : null,
			isset( $row['updated_at'] ) ? (string) $row['updated_at'] : null,
			self::decode( $row['settings_json'] ?? '' ),
			isset( $row['published_at'] ) && '' !== $row['published_at'] ? (string) $row['published_at'] : null
		);
	}

	/**
	 * JSON object column to a string-keyed array ([] when absent or invalid).
	 *
	 * @param mixed $json Column value.
	 * @return array<string, mixed>
	 */
	private static function decode( $json ): array {
		$data  = json_decode( (string) $json, true );
		$clean = [];
		foreach ( is_array( $data ) ? $data : [] as $key => $value ) {
			$clean[ (string) $key ] = $value;
		}
		return $clean;
	}
}
