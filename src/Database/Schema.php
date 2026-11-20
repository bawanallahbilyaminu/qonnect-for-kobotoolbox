<?php
/**
 * Database schema for the qonnect_* tables.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Creates, updates (via dbDelta) and drops the plugin's tables.
 *
 * dbDelta is idempotent, so install() is also the forward-only update path.
 */
final class Schema {

	/**
	 * Bump when a CREATE TABLE statement changes.
	 */
	public const VERSION = '9';

	public const VERSION_OPTION = 'qonnect_db_version';

	/**
	 * Unprefixed table names.
	 */
	public const TABLES = [ 'connections', 'forms', 'field_policies', 'submissions', 'submission_values', 'log' ];

	/**
	 * WordPress database handle.
	 *
	 * @var \wpdb
	 */
	private \wpdb $wpdb;

	/**
	 * Constructor.
	 *
	 * @param \wpdb $wpdb WordPress database handle.
	 */
	public function __construct( \wpdb $wpdb ) {
		$this->wpdb = $wpdb;
	}

	/**
	 * Full table name for the current site, e.g. wp_qonnect_forms.
	 *
	 * @param string $table Unprefixed table name from TABLES.
	 * @throws \InvalidArgumentException For unknown tables.
	 */
	public function table( string $table ): string {
		if ( ! in_array( $table, self::TABLES, true ) ) {
			throw new \InvalidArgumentException( esc_html( sprintf( 'Unknown table %s.', $table ) ) );
		}
		return $this->wpdb->prefix . 'qonnect_' . $table;
	}

	/**
	 * CREATE TABLE statements in dbDelta format, keyed by unprefixed name.
	 * dbDelta() reads the plain statement text and takes no placeholders,
	 * so the table names (this site's prefix and a fixed name) are written
	 * in; no input reaches these statements.
	 *
	 * @return array<string, string>
	 */
	public function createStatements(): array {
		$collate = $this->wpdb->get_charset_collate();

		return [
			'connections'       => "CREATE TABLE {$this->table( 'connections' )} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  name varchar(190) NOT NULL,
  server_url varchar(255) NOT NULL,
  token_cipher text NOT NULL,
  kobo_username varchar(190) NULL,
  status varchar(20) NOT NULL DEFAULT 'active',
  verified_at datetime NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id)
) {$collate};",
			'forms'             => "CREATE TABLE {$this->table( 'forms' )} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  connection_id bigint(20) unsigned NOT NULL,
  asset_uid varchar(64) NOT NULL,
  xform_id_string varchar(190) NOT NULL,
  name varchar(255) NOT NULL,
  enketo_url varchar(500) NULL,
  schema_json longtext NOT NULL,
  schema_version varchar(64) NULL,
  settings_json text NOT NULL,
  sync_status varchar(20) NOT NULL DEFAULT 'idle',
  last_synced_at datetime NULL,
  last_cursor datetime NULL,
  synced_fields longtext NULL,
  last_error text NULL,
  failure_count tinyint(3) unsigned NOT NULL DEFAULT 0,
  sync_lock varchar(64) NULL,
  sync_lock_until datetime NULL,
  next_sync_at datetime NULL,
  reconciled_at datetime NULL,
  sweep_after_id bigint(20) unsigned NULL,
  published_at datetime NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uq_conn_asset (connection_id,asset_uid),
  KEY idx_xform (xform_id_string)
) {$collate};",
			'field_policies'    => "CREATE TABLE {$this->table( 'field_policies' )} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  form_id bigint(20) unsigned NOT NULL,
  path varchar(500) NOT NULL,
  policy enum('blocked','allowed') NOT NULL DEFAULT 'blocked',
  orphaned_at datetime NULL,
  updated_at datetime NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uq_form_path (form_id,path(191))
) {$collate};",
			'submissions'       => "CREATE TABLE {$this->table( 'submissions' )} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  form_id bigint(20) unsigned NOT NULL,
  kobo_id bigint(20) unsigned NOT NULL,
  uuid char(36) NOT NULL,
  submitted_at datetime NOT NULL,
  validation_status varchar(40) NULL,
  lat decimal(10,7) NULL,
  lng decimal(10,7) NULL,
  data_json longtext NOT NULL,
  synced_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uq_form_uuid (form_id,uuid),
  UNIQUE KEY uq_form_kobo (form_id,kobo_id),
  KEY idx_form_time (form_id,submitted_at),
  KEY idx_form_geo (form_id,lat,lng)
) {$collate};",
			'submission_values' => "CREATE TABLE {$this->table( 'submission_values' )} (
  submission_id bigint(20) unsigned NOT NULL,
  form_id bigint(20) unsigned NOT NULL,
  path varchar(190) NOT NULL,
  value_text varchar(190) NULL,
  value_num decimal(18,4) NULL,
  PRIMARY KEY  (submission_id,path),
  KEY idx_form_path_text (form_id,path,value_text),
  KEY idx_form_path_num (form_id,path,value_num)
) {$collate};",
			'log'               => "CREATE TABLE {$this->table( 'log' )} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  level varchar(10) NOT NULL,
  context varchar(40) NOT NULL,
  message text NOT NULL,
  form_id bigint(20) unsigned NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY idx_created (created_at)
) {$collate};",
		];
	}

	/**
	 * Creates or updates all tables and records the schema version.
	 */
	public function install(): void {
		$this->beforeDelta();
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		dbDelta( array_values( $this->createStatements() ) );
		$this->afterDelta();
		update_option( self::VERSION_OPTION, self::VERSION );
	}

	/**
	 * Schema 8: field policies are allowed or blocked only. Any other value
	 * (an early development schema allowed a third one; none should exist)
	 * becomes blocked before dbDelta narrows the enum, so nothing is shared
	 * by accident.
	 */
	private function beforeDelta(): void {
		$table = $this->table( 'field_policies' );
		if ( ! $this->tableExists( $table ) ) {
			return;
		}
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a one-off schema migration of our own table.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET policy = %s WHERE policy NOT IN (%s, %s)', $table, 'blocked', 'blocked', 'allowed' ) );
	}

	/**
	 * Columns that early development schemas created and the plugin does not
	 * use, by table (dbDelta never drops columns): dropped by schemas 8 and 9.
	 */
	public const RETIRED_COLUMNS = [
		'field_policies' => [ 'mask_mode' ],
		'connections'    => [ 'webhook_secret' ],
	];

	/**
	 * Drops the retired columns that are still there.
	 */
	private function afterDelta(): void {
		$wpdb = $this->wpdb;
		foreach ( self::RETIRED_COLUMNS as $name => $columns ) {
			$table = $this->table( $name );
			foreach ( $columns as $column ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- reads our own table's columns.
				$found = $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, $column ) );
				if ( null !== $found ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- removes a retired column of our own table.
					$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN %i', $table, $column ) );
				}
			}
		}
	}

	/**
	 * Whether a table exists.
	 *
	 * @param string $table Full table name.
	 */
	private function tableExists( string $table ): bool {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- checks for our own table.
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * Whether the stored schema version matches this code.
	 */
	public function isCurrent(): bool {
		return get_option( self::VERSION_OPTION ) === self::VERSION;
	}

	/**
	 * Drops every qonnect_* table for the current site (uninstall only).
	 */
	public function dropAll(): void {
		$wpdb = $this->wpdb;
		foreach ( self::TABLES as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall removes our own tables.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $this->table( $table ) ) );
		}
	}
}
