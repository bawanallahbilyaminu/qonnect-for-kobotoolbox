<?php
/**
 * Field policy storage.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Forms;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Database\Schema;

/**
 * Reads and writes {prefix}qonnect_field_policies (FR-12, FR-13). One row per
 * form and path (uq_form_path). Absence of a row means Blocked.
 */
final class FieldPolicyRepository {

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
		$this->table = ( new Schema( $wpdb ) )->table( 'field_policies' );
	}

	/**
	 * Every stored policy of a form, keyed by path.
	 *
	 * @param int $formId Form id.
	 * @return array<string, FieldPolicy>
	 */
	public function forForm( int $formId ): array {
		$out = [];
		foreach ( $this->rows( $formId ) as $row ) {
			$out[ (string) $row['path'] ] = new FieldPolicy(
				(string) $row['path'],
				(string) $row['policy'],
				isset( $row['orphaned_at'] ) && '' !== $row['orphaned_at'] ? (string) $row['orphaned_at'] : null,
				isset( $row['updated_at'] ) && '' !== $row['updated_at'] ? (string) $row['updated_at'] : null
			);
		}
		return $out;
	}

	/**
	 * Sets policies, creating rows as needed. A saved row is no longer orphaned.
	 *
	 * @param int                   $formId   Form id.
	 * @param array<string, string> $policies Policy by path.
	 * @throws FormNotSaved When a row cannot be written.
	 */
	public function set( int $formId, array $policies ): void {
		$existing = $this->idsByPath( $formId );
		$now      = gmdate( 'Y-m-d H:i:s' );
		$wpdb     = $this->wpdb;
		foreach ( $policies as $path => $policy ) {
			$path = (string) $path;
			if ( isset( $existing[ $path ] ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table owned by this repository.
				$ok = $wpdb->update(
					$this->table,
					[
						'policy'      => $policy,
						'orphaned_at' => null,
						'updated_at'  => $now,
					],
					[ 'id' => $existing[ $path ] ],
					[ '%s', '%s', '%s' ],
					[ '%d' ]
				);
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table owned by this repository.
				$ok = $wpdb->insert(
					$this->table,
					[
						'form_id'    => $formId,
						'path'       => $path,
						'policy'     => $policy,
						'updated_at' => $now,
					],
					[ '%d', '%s', '%s', '%s' ]
				);
			}
			if ( false === $ok ) {
				throw new FormNotSaved( esc_html( 'A field policy could not be saved.' ) );
			}
		}
	}

	/**
	 * Marks the policies of fields that left the form; already orphaned rows
	 * keep their original time.
	 *
	 * @param int      $formId       Form id.
	 * @param string[] $currentPaths Paths of the form's current value fields.
	 * @return string[] Paths newly marked orphaned.
	 * @throws FormNotSaved When a row cannot be written.
	 */
	public function orphanMissing( int $formId, array $currentPaths ): array {
		$current = array_flip( $currentPaths );
		$now     = gmdate( 'Y-m-d H:i:s' );
		$marked  = [];
		foreach ( $this->rows( $formId ) as $row ) {
			$path = (string) $row['path'];
			if ( isset( $current[ $path ] ) || ( isset( $row['orphaned_at'] ) && '' !== $row['orphaned_at'] ) ) {
				continue;
			}
			$this->update( (int) $row['id'], [ 'orphaned_at' => $now ] );
			$marked[] = $path;
		}
		return $marked;
	}

	/**
	 * Sets the given fields back to Blocked (used when a shared field gains a
	 * privacy warning at re-import).
	 *
	 * @param int      $formId Form id.
	 * @param string[] $paths  Paths.
	 * @return string[] Paths that were shared and are now Blocked.
	 * @throws FormNotSaved When a row cannot be written.
	 */
	public function block( int $formId, array $paths ): array {
		$wanted  = array_flip( $paths );
		$blocked = [];
		foreach ( $this->rows( $formId ) as $row ) {
			$path = (string) $row['path'];
			if ( isset( $wanted[ $path ] ) && FieldPolicy::BLOCKED !== $row['policy'] && ( ! isset( $row['orphaned_at'] ) || '' === $row['orphaned_at'] ) ) {
				$this->update(
					(int) $row['id'],
					[
						'policy'     => FieldPolicy::BLOCKED,
						'updated_at' => gmdate( 'Y-m-d H:i:s' ),
					]
				);
				$blocked[] = $path;
			}
		}
		return $blocked;
	}

	/**
	 * Deletes every policy of the given forms (FR-05 cascade).
	 *
	 * @param int[] $formIds Form ids.
	 * @return int Rows deleted.
	 * @throws FormNotSaved When a delete fails.
	 */
	public function deleteForForms( array $formIds ): int {
		$wpdb    = $this->wpdb;
		$deleted = 0;
		foreach ( $formIds as $formId ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table owned by this repository.
			$count = $wpdb->delete( $this->table, [ 'form_id' => (int) $formId ], [ '%d' ] );
			if ( false === $count ) {
				throw new FormNotSaved( esc_html( 'Field policies could not be deleted.' ) );
			}
			$deleted += (int) $count;
		}
		return $deleted;
	}

	/**
	 * Raw rows of a form, in id order.
	 *
	 * @param int $formId Form id.
	 * @return array<int, array<string, mixed>>
	 */
	private function rows( int $formId ): array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, admin and sync paths.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, path, policy, orphaned_at, updated_at FROM %i WHERE form_id = %d ORDER BY id ASC', $this->table, $formId ), ARRAY_A );
		$out  = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			if ( is_array( $row ) ) {
				$clean = [];
				foreach ( $row as $key => $value ) {
					$clean[ (string) $key ] = $value;
				}
				$out[] = $clean;
			}
		}
		return $out;
	}

	/**
	 * Row id by path.
	 *
	 * @param int $formId Form id.
	 * @return array<string, int>
	 */
	private function idsByPath( int $formId ): array {
		$out = [];
		foreach ( $this->rows( $formId ) as $row ) {
			$out[ (string) $row['path'] ] = (int) $row['id'];
		}
		return $out;
	}

	/**
	 * Updates one row.
	 *
	 * @param int                        $id      Row id.
	 * @param array<string, string|null> $columns Columns.
	 * @throws FormNotSaved When the write fails.
	 */
	private function update( int $id, array $columns ): void {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table owned by this repository.
		$ok = $wpdb->update( $this->table, $columns, [ 'id' => $id ], array_fill( 0, count( $columns ), '%s' ), [ '%d' ] );
		if ( false === $ok ) {
			throw new FormNotSaved( esc_html( 'A field policy could not be updated.' ) );
		}
	}
}
