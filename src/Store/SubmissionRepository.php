<?php
/**
 * Reads and writes synced submissions.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Store;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Database\Schema;
use Qonnect\Kobo\Database\Transaction;
use Qonnect\Kobo\Privacy\Allowlist;
use Qonnect\Kobo\Privacy\Policy;

/**
 * {prefix}qonnect_submissions and {prefix}qonnect_submission_values.
 *
 * Privacy (FR-13, FR-32): writes take a SubmissionRecord, which
 * holds shared answers only; every read takes the form's current Allowlist
 * and filters again, so nothing outside it is ever returned, even a field
 * blocked since the row was written and still stored until the next sync
 * purges it. Stored answers
 * never leave this class unfiltered: change detection compares
 * fingerprints, and purge() rewrites rows in place.
 */
final class SubmissionRepository implements SubmissionReader {

	public const PAGE_MAX = 500;

	/**
	 * Filters one search or count can carry (the REST layer allows as many).
	 */
	public const FILTER_SLOTS = 10;

	/**
	 * Kobo `_id` values per IN list.
	 */
	public const ID_SLOTS = 100;

	/**
	 * Dates passed when none is asked for. The condition is switched off, but
	 * MySQL 8 still refuses a statement that compares a date column with
	 * something that is not a date, such as ''.
	 */
	private const FIRST_DATE = '1000-01-01 00:00:00';
	private const LAST_DATE  = '9999-12-31 23:59:59';

	/**
	 * WordPress database handle.
	 *
	 * @var \wpdb
	 */
	private \wpdb $wpdb;

	/**
	 * Record filter.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Transaction helper (purge batches).
	 *
	 * @var Transaction
	 */
	private Transaction $transaction;

	/**
	 * Submissions table.
	 *
	 * @var string
	 */
	private string $table;

	/**
	 * Indexed values table.
	 *
	 * @var string
	 */
	private string $values;

	/**
	 * Constructor.
	 *
	 * @param \wpdb       $wpdb        WordPress database handle.
	 * @param Policy      $policy      Record filter.
	 * @param Transaction $transaction Transaction helper.
	 */
	public function __construct( \wpdb $wpdb, Policy $policy, Transaction $transaction ) {
		$schema            = new Schema( $wpdb );
		$this->wpdb        = $wpdb;
		$this->policy      = $policy;
		$this->transaction = $transaction;
		$this->table       = $schema->table( 'submissions' );
		$this->values      = $schema->table( 'submission_values' );
	}

	/**
	 * Stored rows of a form with these Kobo `_id` values (the match key: an
	 * edit keeps `_id` but changes `_uuid`), as id, kobo_id, uuid and a
	 * fingerprint of the stored content.
	 *
	 * @param int   $formId  Form id.
	 * @param int[] $koboIds Kobo _id values.
	 * @return array<int, array{id: int, kobo_id: int, uuid: string, fingerprint: string}> By row id.
	 */
	public function existing( int $formId, array $koboIds ): array {
		$out = [];
		foreach ( array_chunk( array_values( array_unique( array_map( 'intval', $koboIds ) ) ), self::PAGE_MAX ) as $chunk ) {
			foreach ( $this->selectByKoboIds( $formId, $chunk ) as $row ) {
				$out[ (int) $row['id'] ] = [
					'id'          => (int) $row['id'],
					'kobo_id'     => (int) $row['kobo_id'],
					'uuid'        => (string) $row['uuid'],
					'fingerprint' => self::rowFingerprint( $row ),
				];
			}
		}
		return $out;
	}

	/**
	 * `_uuid` of each stored submission with $after < `_id` <= $upTo, for
	 * the sweep (deletions and edits, FR-35).
	 *
	 * @param int $formId Form id.
	 * @param int $after  Exclusive lower bound.
	 * @param int $upTo   Inclusive upper bound.
	 * @return array<int, string> uuid by Kobo _id.
	 */
	public function identitiesInRange( int $formId, int $after, int $upTo ): array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, no WordPress API.
		$rows = self::clean( $wpdb->get_results( $wpdb->prepare( 'SELECT kobo_id, uuid FROM %i WHERE form_id = %d AND kobo_id > %d AND kobo_id <= %d', $this->table, $formId, $after, $upTo ), ARRAY_A ) );
		$out  = [];
		foreach ( $rows as $row ) {
			$out[ (int) $row['kobo_id'] ] = (string) $row['uuid'];
		}
		return $out;
	}

	/**
	 * Kobo `_id` of stored submissions above $after that were submitted
	 * before $before (the sweep's last range: newer ones may have arrived
	 * after the listing was read).
	 *
	 * @param int    $formId Form id.
	 * @param int    $after  Exclusive lower bound.
	 * @param string $before DATETIME (UTC).
	 * @return int[]
	 */
	public function idsAbove( int $formId, int $after, string $before ): array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, no WordPress API.
		$rows = self::clean( $wpdb->get_results( $wpdb->prepare( 'SELECT kobo_id FROM %i WHERE form_id = %d AND kobo_id > %d AND submitted_at < %s', $this->table, $formId, $after, $before ), ARRAY_A ) );
		return array_map( static fn( array $row ): int => (int) $row['kobo_id'], $rows );
	}

	/**
	 * Fingerprint of a record as it would be stored.
	 *
	 * @param SubmissionRecord $record Record.
	 */
	public function fingerprint( SubmissionRecord $record ): string {
		$coordinates = $record->coordinates();
		return self::hash(
			$record->uuid(),
			$record->submittedAt(),
			$record->validationStatus(),
			null === $coordinates ? null : self::decimal( $coordinates[0] ),
			null === $coordinates ? null : self::decimal( $coordinates[1] ),
			self::encode( $record->data() )
		);
	}

	/**
	 * Inserts a submission and its indexed values.
	 *
	 * @param int              $formId   Form id.
	 * @param SubmissionRecord $record   Record.
	 * @param string           $syncedAt Time (UTC, Y-m-d H:i:s).
	 * @return int Row id.
	 * @throws SubmissionNotSaved When a write fails.
	 */
	public function insert( int $formId, SubmissionRecord $record, string $syncedAt ): int {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own table, no WordPress API.
		$ok = $wpdb->insert( $this->table, [ 'form_id' => $formId ] + $this->columns( $record, $syncedAt ) );
		if ( false === $ok ) {
			throw new SubmissionNotSaved( esc_html( 'A submission could not be saved.' ) );
		}
		$id = (int) $wpdb->insert_id;
		$this->replaceValues( $id, $formId, $record->values() );
		return $id;
	}

	/**
	 * Updates a stored submission and replaces its indexed values.
	 *
	 * @param int              $id       Row id.
	 * @param int              $formId   Form id.
	 * @param SubmissionRecord $record   Record.
	 * @param string           $syncedAt Time (UTC, Y-m-d H:i:s).
	 * @throws SubmissionNotSaved When a write fails.
	 */
	public function update( int $id, int $formId, SubmissionRecord $record, string $syncedAt ): void {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, no WordPress API.
		$ok = $wpdb->update( $this->table, $this->columns( $record, $syncedAt ), [ 'id' => $id ], null, [ '%d' ] );
		if ( false === $ok ) {
			throw new SubmissionNotSaved( esc_html( 'A submission could not be updated.' ) );
		}
		$this->replaceValues( $id, $formId, $record->values() );
	}

	/**
	 * Removes every answer that is no longer shared from a form's stored
	 * rows (a field set to Blocked is purged at the next sync). Runs in
	 * batches, one transaction each.
	 *
	 * @param int       $formId  Form id.
	 * @param Allowlist $allowed Shared fields now.
	 * @return int Rows rewritten.
	 * @throws SubmissionNotSaved When a write fails (that batch is rolled back).
	 */
	public function purge( int $formId, Allowlist $allowed ): int {
		$rewritten = 0;
		$after     = 0;
		do {
			$rows = $this->rawPage( $formId, $after, self::PAGE_MAX );
			if ( [] === $rows ) {
				break;
			}
			$rewritten += $this->transaction->run(
				function () use ( $rows, $formId, $allowed ): int {
					$changed = 0;
					foreach ( $rows as $row ) {
						$changed += $this->rewrite( $row, $formId, $allowed ) ? 1 : 0;
					}
					return $changed;
				}
			);
			$after      = (int) end( $rows )['id'];
			$full       = self::PAGE_MAX === count( $rows );
		} while ( $full );
		return $rewritten;
	}

	/**
	 * One stored submission by uuid, filtered by the allowlist.
	 *
	 * @param int       $formId  Form id.
	 * @param string    $uuid    Kobo _uuid.
	 * @param Allowlist $allowed Shared fields now.
	 */
	public function find( int $formId, string $uuid, Allowlist $allowed ): ?StoredSubmission {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, no WordPress API.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, kobo_id, uuid, submitted_at, validation_status, lat, lng, data_json FROM %i WHERE form_id = %d AND uuid = %s', $this->table, $formId, $uuid ), ARRAY_A );
		return is_array( $row ) ? $this->hydrate( $row, $allowed ) : null;
	}

	/**
	 * Stored submissions of a form after a row id, in id order, filtered by
	 * the allowlist.
	 *
	 * @param int       $formId  Form id.
	 * @param Allowlist $allowed Shared fields now.
	 * @param int       $afterId Last row id already read (0 to start).
	 * @param int       $limit   Rows, 1 to PAGE_MAX.
	 * @return StoredSubmission[]
	 */
	public function page( int $formId, Allowlist $allowed, int $afterId = 0, int $limit = 100 ): array {
		return array_map(
			fn( array $row ): StoredSubmission => $this->hydrate( $row, $allowed ),
			$this->rawPage( $formId, $afterId, max( 1, min( self::PAGE_MAX, $limit ) ) )
		);
	}

	/**
	 * One page of matching submissions, filtered by the allowlist.
	 *
	 * Each sort is its own literal statement: the time sorts use the
	 * (form_id, submitted_at) index; a value sort orders by the number first
	 * when the field is numeric (the CASE is NULL otherwise), then by text.
	 *
	 * On MySQL 8 a text search has its own statements (searchAnswers()):
	 * MySQL's JSON_SEARCH compares letters exactly, MariaDB's does not.
	 *
	 * @param int       $formId  Form id.
	 * @param Allowlist $allowed Shared fields now.
	 * @param DataQuery $query   Validated query (paths already checked as shared).
	 * @return array{total: int, rows: StoredSubmission[]}
	 */
	public function search( int $formId, Allowlist $allowed, DataQuery $query ): array {
		$wpdb       = $this->wpdb;
		$answers    = null !== $query->search && '' !== $query->search && $this->hasJsonTable();
		$conditions = $this->matchParams( $formId, $query, true, $answers );
		$perPage    = max( 1, $query->perPage );
		$offset     = ( max( 1, $query->page ) - 1 ) * $perPage;
		$asc        = 'asc' === $query->sortDir;
		$page       = [ $perPage, $offset ];
		if ( $answers ) {
			$rows = $this->searchAnswers( $query, $conditions, $page );
		} elseif ( DataQuery::SORT_TIME === $query->sortPath ) {
			$params = array_merge( [ $this->table ], $conditions, $page );
			if ( $asc ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the plugin's own table, no WordPress API; callers cache responses; the values come as one array, one per placeholder.
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT s.id, s.kobo_id, s.uuid, s.submitted_at, s.validation_status, s.lat, s.lng, s.data_json FROM %i s WHERE s.form_id = %d AND (%d = 0 OR s.submitted_at >= %s) AND (%d = 0 OR s.submitted_at <= %s) AND (%d = 0 OR JSON_SEARCH(s.data_json, \'one\', %s) IS NOT NULL) AND (%d = 0 OR %d = (SELECT COUNT(*) FROM %i v WHERE v.submission_id = s.id AND ((v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s)))) ORDER BY s.submitted_at ASC, s.id ASC LIMIT %d OFFSET %d', $params ), ARRAY_A );
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the plugin's own table, no WordPress API; callers cache responses; the values come as one array, one per placeholder.
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT s.id, s.kobo_id, s.uuid, s.submitted_at, s.validation_status, s.lat, s.lng, s.data_json FROM %i s WHERE s.form_id = %d AND (%d = 0 OR s.submitted_at >= %s) AND (%d = 0 OR s.submitted_at <= %s) AND (%d = 0 OR JSON_SEARCH(s.data_json, \'one\', %s) IS NOT NULL) AND (%d = 0 OR %d = (SELECT COUNT(*) FROM %i v WHERE v.submission_id = s.id AND ((v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s)))) ORDER BY s.submitted_at DESC, s.id DESC LIMIT %d OFFSET %d', $params ), ARRAY_A );
			}
		} else {
			$jsonPath = '$."' . str_replace( '"', '', $query->sortPath ) . '"';
			$params   = array_merge( [ $this->table ], $conditions, [ $query->sortNumeric ? 1 : 0, $jsonPath, $jsonPath ], $page );
			if ( $asc ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the plugin's own table, no WordPress API; callers cache responses; the values come as one array, one per placeholder.
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT s.id, s.kobo_id, s.uuid, s.submitted_at, s.validation_status, s.lat, s.lng, s.data_json FROM %i s WHERE s.form_id = %d AND (%d = 0 OR s.submitted_at >= %s) AND (%d = 0 OR s.submitted_at <= %s) AND (%d = 0 OR JSON_SEARCH(s.data_json, \'one\', %s) IS NOT NULL) AND (%d = 0 OR %d = (SELECT COUNT(*) FROM %i v WHERE v.submission_id = s.id AND ((v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s)))) ORDER BY CASE WHEN %d = 1 THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(s.data_json, %s)) AS DECIMAL(20,6)) END ASC, JSON_UNQUOTE(JSON_EXTRACT(s.data_json, %s)) ASC, s.id ASC LIMIT %d OFFSET %d', $params ), ARRAY_A );
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the plugin's own table, no WordPress API; callers cache responses; the values come as one array, one per placeholder.
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT s.id, s.kobo_id, s.uuid, s.submitted_at, s.validation_status, s.lat, s.lng, s.data_json FROM %i s WHERE s.form_id = %d AND (%d = 0 OR s.submitted_at >= %s) AND (%d = 0 OR s.submitted_at <= %s) AND (%d = 0 OR JSON_SEARCH(s.data_json, \'one\', %s) IS NOT NULL) AND (%d = 0 OR %d = (SELECT COUNT(*) FROM %i v WHERE v.submission_id = s.id AND ((v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s)))) ORDER BY CASE WHEN %d = 1 THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(s.data_json, %s)) AS DECIMAL(20,6)) END DESC, JSON_UNQUOTE(JSON_EXTRACT(s.data_json, %s)) DESC, s.id DESC LIMIT %d OFFSET %d', $params ), ARRAY_A );
			}
		}
		return [
			'total' => $this->countMatch( $conditions, $answers ),
			'rows'  => array_map( fn( array $row ): StoredSubmission => $this->hydrate( $row, $allowed ), self::clean( $rows ) ),
		];
	}

	/**
	 * Number of matching submissions (the text search does not apply).
	 *
	 * @param int       $formId Form id.
	 * @param DataQuery $query  Validated query.
	 */
	public function countMatching( int $formId, DataQuery $query ): int {
		return $this->countMatch( $this->matchParams( $formId, $query, false ) );
	}

	/**
	 * Submissions with coordinates, optionally in a box.
	 *
	 * @param int                                                $formId  Form id.
	 * @param Allowlist                                          $allowed Shared fields now.
	 * @param array{0: float, 1: float, 2: float, 3: float}|null $bbox    South, west, north, east.
	 * @param int                                                $limit   Most points.
	 * @return array{total: int, rows: StoredSubmission[]}
	 */
	public function points( int $formId, Allowlist $allowed, ?array $bbox, int $limit ): array {
		$wpdb                            = $this->wpdb;
		$inBox                           = null === $bbox ? 0 : 1;
		[ $south, $west, $north, $east ] = $bbox ?? [ 0.0, 0.0, 0.0, 0.0 ];
		$limit                           = max( 1, $limit );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, no WordPress API; callers cache responses.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT s.id, s.kobo_id, s.uuid, s.submitted_at, s.validation_status, s.lat, s.lng, s.data_json FROM %i s WHERE s.form_id = %d AND s.lat IS NOT NULL AND s.lng IS NOT NULL AND (%d = 0 OR (s.lat BETWEEN %f AND %f AND s.lng BETWEEN %f AND %f)) ORDER BY s.id ASC LIMIT %d', $this->table, $formId, $inBox, $south, $north, $west, $east, $limit ), ARRAY_A );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, no WordPress API; callers cache responses.
		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i s WHERE s.form_id = %d AND s.lat IS NOT NULL AND s.lng IS NOT NULL AND (%d = 0 OR (s.lat BETWEEN %f AND %f AND s.lng BETWEEN %f AND %f))', $this->table, $formId, $inBox, $south, $north, $west, $east ) );
		return [
			'total' => $total,
			'rows'  => array_map( fn( array $row ): StoredSubmission => $this->hydrate( $row, $allowed ), self::clean( $rows ) ),
		];
	}

	/**
	 * The four statements of search() for a text search on MySQL 8: each
	 * stored answer (never a field name) is compared without regard to case
	 * or accents, as MariaDB's JSON_SEARCH does. The first LIKE only skips
	 * rows that cannot match.
	 *
	 * @param DataQuery              $query      Validated query.
	 * @param array<int, int|string> $conditions matchParams() values for these statements.
	 * @param int[]                  $page       Rows per page and offset.
	 * @return mixed get_results() output.
	 */
	private function searchAnswers( DataQuery $query, array $conditions, array $page ) {
		$wpdb = $this->wpdb;
		$asc  = 'asc' === $query->sortDir;
		if ( DataQuery::SORT_TIME === $query->sortPath ) {
			$params = array_merge( [ $this->table ], $conditions, $page );
			if ( $asc ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the plugin's own table, no WordPress API; callers cache responses; the values come as one array, one per placeholder.
				return $wpdb->get_results( $wpdb->prepare( 'SELECT s.id, s.kobo_id, s.uuid, s.submitted_at, s.validation_status, s.lat, s.lng, s.data_json FROM %i s WHERE s.form_id = %d AND (%d = 0 OR s.submitted_at >= %s) AND (%d = 0 OR s.submitted_at <= %s) AND (%d = 0 OR (CONVERT(s.data_json USING utf8mb4) COLLATE utf8mb4_unicode_520_ci LIKE CONVERT(%s USING utf8mb4) AND EXISTS (SELECT 1 FROM JSON_TABLE(s.data_json, \'$**.*\' COLUMNS (v LONGTEXT PATH \'$\' DEFAULT \'""\' ON ERROR)) j WHERE CONVERT(COALESCE(j.v, \'null\') USING utf8mb4) COLLATE utf8mb4_unicode_520_ci LIKE CONVERT(%s USING utf8mb4)))) AND (%d = 0 OR %d = (SELECT COUNT(*) FROM %i v WHERE v.submission_id = s.id AND ((v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s)))) ORDER BY s.submitted_at ASC, s.id ASC LIMIT %d OFFSET %d', $params ), ARRAY_A );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the plugin's own table, no WordPress API; callers cache responses; the values come as one array, one per placeholder.
			return $wpdb->get_results( $wpdb->prepare( 'SELECT s.id, s.kobo_id, s.uuid, s.submitted_at, s.validation_status, s.lat, s.lng, s.data_json FROM %i s WHERE s.form_id = %d AND (%d = 0 OR s.submitted_at >= %s) AND (%d = 0 OR s.submitted_at <= %s) AND (%d = 0 OR (CONVERT(s.data_json USING utf8mb4) COLLATE utf8mb4_unicode_520_ci LIKE CONVERT(%s USING utf8mb4) AND EXISTS (SELECT 1 FROM JSON_TABLE(s.data_json, \'$**.*\' COLUMNS (v LONGTEXT PATH \'$\' DEFAULT \'""\' ON ERROR)) j WHERE CONVERT(COALESCE(j.v, \'null\') USING utf8mb4) COLLATE utf8mb4_unicode_520_ci LIKE CONVERT(%s USING utf8mb4)))) AND (%d = 0 OR %d = (SELECT COUNT(*) FROM %i v WHERE v.submission_id = s.id AND ((v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s)))) ORDER BY s.submitted_at DESC, s.id DESC LIMIT %d OFFSET %d', $params ), ARRAY_A );
		}
		$jsonPath = '$."' . str_replace( '"', '', $query->sortPath ) . '"';
		$params   = array_merge( [ $this->table ], $conditions, [ $query->sortNumeric ? 1 : 0, $jsonPath, $jsonPath ], $page );
		if ( $asc ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the plugin's own table, no WordPress API; callers cache responses; the values come as one array, one per placeholder.
			return $wpdb->get_results( $wpdb->prepare( 'SELECT s.id, s.kobo_id, s.uuid, s.submitted_at, s.validation_status, s.lat, s.lng, s.data_json FROM %i s WHERE s.form_id = %d AND (%d = 0 OR s.submitted_at >= %s) AND (%d = 0 OR s.submitted_at <= %s) AND (%d = 0 OR (CONVERT(s.data_json USING utf8mb4) COLLATE utf8mb4_unicode_520_ci LIKE CONVERT(%s USING utf8mb4) AND EXISTS (SELECT 1 FROM JSON_TABLE(s.data_json, \'$**.*\' COLUMNS (v LONGTEXT PATH \'$\' DEFAULT \'""\' ON ERROR)) j WHERE CONVERT(COALESCE(j.v, \'null\') USING utf8mb4) COLLATE utf8mb4_unicode_520_ci LIKE CONVERT(%s USING utf8mb4)))) AND (%d = 0 OR %d = (SELECT COUNT(*) FROM %i v WHERE v.submission_id = s.id AND ((v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s)))) ORDER BY CASE WHEN %d = 1 THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(s.data_json, %s)) AS DECIMAL(20,6)) END ASC, JSON_UNQUOTE(JSON_EXTRACT(s.data_json, %s)) ASC, s.id ASC LIMIT %d OFFSET %d', $params ), ARRAY_A );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the plugin's own table, no WordPress API; callers cache responses; the values come as one array, one per placeholder.
		return $wpdb->get_results( $wpdb->prepare( 'SELECT s.id, s.kobo_id, s.uuid, s.submitted_at, s.validation_status, s.lat, s.lng, s.data_json FROM %i s WHERE s.form_id = %d AND (%d = 0 OR s.submitted_at >= %s) AND (%d = 0 OR s.submitted_at <= %s) AND (%d = 0 OR (CONVERT(s.data_json USING utf8mb4) COLLATE utf8mb4_unicode_520_ci LIKE CONVERT(%s USING utf8mb4) AND EXISTS (SELECT 1 FROM JSON_TABLE(s.data_json, \'$**.*\' COLUMNS (v LONGTEXT PATH \'$\' DEFAULT \'""\' ON ERROR)) j WHERE CONVERT(COALESCE(j.v, \'null\') USING utf8mb4) COLLATE utf8mb4_unicode_520_ci LIKE CONVERT(%s USING utf8mb4)))) AND (%d = 0 OR %d = (SELECT COUNT(*) FROM %i v WHERE v.submission_id = s.id AND ((v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s)))) ORDER BY CASE WHEN %d = 1 THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(s.data_json, %s)) AS DECIMAL(20,6)) END DESC, JSON_UNQUOTE(JSON_EXTRACT(s.data_json, %s)) DESC, s.id DESC LIMIT %d OFFSET %d', $params ), ARRAY_A );
	}

	/**
	 * Whether the server is MySQL 8.0.4 or later, which has JSON_TABLE.
	 * MariaDB's own JSON_SEARCH already ignores case and accents, and TiDB,
	 * which also reports a MySQL 8 version, has no JSON_TABLE.
	 */
	private function hasJsonTable(): bool {
		$server = (string) $this->wpdb->db_server_info();
		if ( false !== stripos( $server, 'mariadb' ) || false !== stripos( $server, 'tidb' ) ) {
			return false;
		}
		return 1 === preg_match( '/^\d+\.\d+\.\d+/', $server, $m ) && version_compare( $m[0], '8.0.4', '>=' );
	}

	/**
	 * Values for the match conditions every search and count statement
	 * shares, in their placeholder order: the form; the from and to dates
	 * (each with a switch, and always a valid date); the text search (with its switch); and the
	 * filters, as their count twice, the values table and FILTER_SLOTS
	 * path and value pairs (an unused slot has an empty path, which no
	 * stored value has). The MySQL 8 search statements take the term twice:
	 * as it is written inside JSON, and as it is.
	 *
	 * @param int       $formId     Form id.
	 * @param DataQuery $query      Validated query.
	 * @param bool      $withSearch Whether to apply the text search.
	 * @param bool      $answers    Whether the values are for the MySQL 8 search statements.
	 * @return array<int, int|string>
	 * @throws \LengthException With more than FILTER_SLOTS filters.
	 */
	private function matchParams( int $formId, DataQuery $query, bool $withSearch, bool $answers = false ): array {
		if ( count( $query->filters ) > self::FILTER_SLOTS ) {
			throw new \LengthException( esc_html( 'Too many filters.' ) );
		}
		$search = $withSearch && null !== $query->search && '' !== $query->search;
		$params = [
			$formId,
			null === $query->from ? 0 : 1,
			$query->from ?? self::FIRST_DATE,
			null === $query->to ? 0 : 1,
			$query->to ?? self::LAST_DATE,
			// The search looks at values only, never at keys (paths).
			$search ? 1 : 0,
		];
		if ( $answers ) {
			$written  = wp_json_encode( (string) $query->search, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			$params[] = '%' . $this->wpdb->esc_like( is_string( $written ) ? substr( $written, 1, -1 ) : '' ) . '%';
		}
		$params[] = $search ? '%' . $this->wpdb->esc_like( (string) $query->search ) . '%' : '';
		$params[] = count( $query->filters );
		$params[] = count( $query->filters );
		$params[] = $this->values;
		$slots    = 0;
		foreach ( $query->filters as $path => $value ) {
			$params[] = (string) $path;
			$params[] = (string) $value;
			++$slots;
		}
		for ( ; $slots < self::FILTER_SLOTS; $slots++ ) {
			$params[] = '';
			$params[] = '';
		}
		return $params;
	}

	/**
	 * COUNT(*) of the match conditions.
	 *
	 * @param array<int, int|string> $conditions matchParams() values.
	 * @param bool                   $answers    Whether they are for the MySQL 8 search statements.
	 */
	private function countMatch( array $conditions, bool $answers = false ): int {
		$wpdb = $this->wpdb;
		if ( $answers ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the plugin's own table, no WordPress API; callers cache responses; the values come as one array, one per placeholder.
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i s WHERE s.form_id = %d AND (%d = 0 OR s.submitted_at >= %s) AND (%d = 0 OR s.submitted_at <= %s) AND (%d = 0 OR (CONVERT(s.data_json USING utf8mb4) COLLATE utf8mb4_unicode_520_ci LIKE CONVERT(%s USING utf8mb4) AND EXISTS (SELECT 1 FROM JSON_TABLE(s.data_json, \'$**.*\' COLUMNS (v LONGTEXT PATH \'$\' DEFAULT \'""\' ON ERROR)) j WHERE CONVERT(COALESCE(j.v, \'null\') USING utf8mb4) COLLATE utf8mb4_unicode_520_ci LIKE CONVERT(%s USING utf8mb4)))) AND (%d = 0 OR %d = (SELECT COUNT(*) FROM %i v WHERE v.submission_id = s.id AND ((v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s))))', array_merge( [ $this->table ], $conditions ) ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the plugin's own table, no WordPress API; callers cache responses; the values come as one array, one per placeholder.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i s WHERE s.form_id = %d AND (%d = 0 OR s.submitted_at >= %s) AND (%d = 0 OR s.submitted_at <= %s) AND (%d = 0 OR JSON_SEARCH(s.data_json, \'one\', %s) IS NOT NULL) AND (%d = 0 OR %d = (SELECT COUNT(*) FROM %i v WHERE v.submission_id = s.id AND ((v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s) OR (v.path = %s AND v.value_text = %s))))', array_merge( [ $this->table ], $conditions ) ) );
	}

	/**
	 * Records per stored value of one indexed field.
	 *
	 * @param int    $formId Form id.
	 * @param string $path   Indexed shared path.
	 * @return array<string, int> Value => records.
	 */
	public function valueCounts( int $formId, string $path ): array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, no WordPress API; callers cache the result.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT value_text AS v, COUNT(*) AS n FROM %i WHERE form_id = %d AND path = %s AND value_text IS NOT NULL GROUP BY value_text', $this->values, $formId, $path ), ARRAY_A );
		$out  = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			if ( is_array( $row ) ) {
				$out[ (string) $row['v'] ] = (int) $row['n'];
			}
		}
		return $out;
	}

	/**
	 * Number of stored submissions of a form.
	 *
	 * @param int $formId Form id.
	 */
	public function count( int $formId ): int {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, no WordPress API.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE form_id = %d', $this->table, $formId ) );
	}

	/**
	 * Indexed values of a stored submission, for shared fields only.
	 *
	 * @param int       $submissionId Row id.
	 * @param Allowlist $allowed      Shared fields now.
	 * @return array<string, array{text: string|null, num: float|null}> By path.
	 */
	public function valuesFor( int $submissionId, Allowlist $allowed ): array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, no WordPress API.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT path, value_text, value_num FROM %i WHERE submission_id = %d', $this->values, $submissionId ), ARRAY_A );
		$out  = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			if ( is_array( $row ) && $allowed->allows( (string) $row['path'] ) ) {
				$out[ (string) $row['path'] ] = [
					'text' => null === $row['value_text'] ? null : (string) $row['value_text'],
					'num'  => null === $row['value_num'] ? null : (float) $row['value_num'],
				];
			}
		}
		return $out;
	}

	/**
	 * Kobo `_id` of every stored submission of a form.
	 *
	 * @param int $formId Form id.
	 * @return int[]
	 */
	public function koboIds( int $formId ): array {
		$wpdb  = $this->wpdb;
		$ids   = [];
		$after = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, no WordPress API.
			$rows = self::clean( $wpdb->get_results( $wpdb->prepare( 'SELECT id, kobo_id FROM %i WHERE form_id = %d AND id > %d ORDER BY id ASC LIMIT %d', $this->table, $formId, $after, self::PAGE_MAX ), ARRAY_A ) );
			foreach ( $rows as $row ) {
				$ids[] = (int) $row['kobo_id'];
				$after = (int) $row['id'];
			}
			$full = self::PAGE_MAX === count( $rows );
		} while ( $full );
		return $ids;
	}

	/**
	 * Deletes the stored submissions of a form with these Kobo `_id` values,
	 * and their indexed values, in batches of PAGE_MAX (one transaction each).
	 *
	 * @param int   $formId  Form id.
	 * @param int[] $koboIds Kobo _id values.
	 * @return int Submissions deleted.
	 * @throws SubmissionNotSaved When a delete fails (that batch is rolled back).
	 */
	public function deleteByKoboIds( int $formId, array $koboIds ): int {
		$deleted = 0;
		foreach ( array_chunk( array_values( array_unique( array_map( 'intval', $koboIds ) ) ), self::PAGE_MAX ) as $chunk ) {
			$deleted += $this->transaction->run(
				function () use ( $formId, $chunk ): int {
					$wpdb  = $this->wpdb;
					$count = 0;
					foreach ( $this->selectByKoboIds( $formId, $chunk ) as $row ) {
						$id = (int) $row['id'];
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, no WordPress API.
						if ( false === $wpdb->delete( $this->values, [ 'submission_id' => $id ], [ '%d' ] ) || false === $wpdb->delete( $this->table, [ 'id' => $id ], [ '%d' ] ) ) {
							throw new SubmissionNotSaved( esc_html( 'A submission deleted in Kobo could not be removed.' ) );
						}
						++$count;
					}
					return $count;
				}
			);
		}
		return $deleted;
	}

	/**
	 * Deletes every submission and indexed value of these forms (FR-05).
	 *
	 * @param int[] $formIds Form ids.
	 * @return array{submissions: int, values: int} Rows deleted.
	 * @throws SubmissionNotSaved When a delete fails.
	 */
	public function deleteForForms( array $formIds ): array {
		$wpdb    = $this->wpdb;
		$deleted = [
			'submissions' => 0,
			'values'      => 0,
		];
		foreach ( $formIds as $formId ) {
			foreach ( [
				'values'      => $this->values,
				'submissions' => $this->table,
			] as $key => $table ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables, no WordPress API.
				$count = $wpdb->delete( $table, [ 'form_id' => (int) $formId ], [ '%d' ] );
				if ( false === $count ) {
					throw new SubmissionNotSaved( esc_html( 'Synced submissions could not be deleted.' ) );
				}
				$deleted[ $key ] += (int) $count;
			}
		}
		return $deleted;
	}

	/**
	 * Filters a stored row again and writes it back when anything was
	 * removed.
	 *
	 * @param array<string, mixed> $row     Raw row.
	 * @param int                  $formId  Form id.
	 * @param Allowlist            $allowed Shared fields now.
	 * @return bool Whether the row changed.
	 * @throws SubmissionNotSaved When a write fails.
	 */
	private function rewrite( array $row, int $formId, Allowlist $allowed ): bool {
		$shared = $this->policy->filterRecord( self::decode( $row['data_json'] ?? '' ), $allowed );
		$coords = $this->policy->coordinates( $shared, $allowed );
		$json   = self::encode( $shared );
		$lat    = null === $coords ? null : self::decimal( $coords[0] );
		$lng    = null === $coords ? null : self::decimal( $coords[1] );
		$id     = (int) $row['id'];

		// Indexed values are rebuilt either way: a blocked field's copy goes.
		$this->replaceValues( $id, $formId, $this->policy->indexedValues( $shared, $allowed ) );

		$storedLat = null === $row['lat'] ? null : self::decimal( (float) $row['lat'] );
		$storedLng = null === $row['lng'] ? null : self::decimal( (float) $row['lng'] );
		if ( (string) $row['data_json'] === $json && $storedLat === $lat && $storedLng === $lng ) {
			return false;
		}
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, no WordPress API.
		$ok = $wpdb->update(
			$this->table,
			[
				'data_json' => $json,
				'lat'       => $lat,
				'lng'       => $lng,
			],
			[ 'id' => $id ],
			null,
			[ '%d' ]
		);
		if ( false === $ok ) {
			throw new SubmissionNotSaved( esc_html( 'A submission could not be purged.' ) );
		}
		return true;
	}

	/**
	 * Replaces the indexed values of a submission.
	 *
	 * @param int                                                      $submissionId Row id.
	 * @param int                                                      $formId       Form id.
	 * @param array<string, array{text: string|null, num: float|null}> $values       By path.
	 * @throws SubmissionNotSaved When a write fails.
	 */
	private function replaceValues( int $submissionId, int $formId, array $values ): void {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, no WordPress API.
		if ( false === $wpdb->delete( $this->values, [ 'submission_id' => $submissionId ], [ '%d' ] ) ) {
			throw new SubmissionNotSaved( esc_html( 'Indexed values could not be replaced.' ) );
		}
		foreach ( $values as $path => $value ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own table, no WordPress API.
			$ok = $wpdb->insert(
				$this->values,
				[
					'submission_id' => $submissionId,
					'form_id'       => $formId,
					'path'          => mb_substr( (string) $path, 0, 190 ),
					'value_text'    => $value['text'],
					'value_num'     => null === $value['num'] ? null : round( $value['num'], 4 ),
				]
			);
			if ( false === $ok ) {
				throw new SubmissionNotSaved( esc_html( 'Indexed values could not be saved.' ) );
			}
		}
	}

	/**
	 * Columns written for a record.
	 *
	 * @param SubmissionRecord $record   Record.
	 * @param string           $syncedAt Time.
	 * @return array<string, mixed>
	 */
	private function columns( SubmissionRecord $record, string $syncedAt ): array {
		$coordinates = $record->coordinates();
		return [
			'kobo_id'           => $record->koboId(),
			'uuid'              => $record->uuid(),
			'submitted_at'      => $record->submittedAt(),
			'validation_status' => $record->validationStatus(),
			'lat'               => null === $coordinates ? null : self::decimal( $coordinates[0] ),
			'lng'               => null === $coordinates ? null : self::decimal( $coordinates[1] ),
			'data_json'         => self::encode( $record->data() ),
			'synced_at'         => $syncedAt,
		];
	}

	/**
	 * Rows of a form with these Kobo `_id` values, ID_SLOTS at a time: the
	 * statement has a fixed list of ID_SLOTS placeholders, and a short chunk
	 * is padded with 0, which is never a Kobo `_id`.
	 *
	 * @param int   $formId  Form id.
	 * @param int[] $koboIds Kobo _id values.
	 * @return array<int, array<string, mixed>>
	 */
	private function selectByKoboIds( int $formId, array $koboIds ): array {
		$wpdb = $this->wpdb;
		$rows = [];
		foreach ( array_chunk( array_values( array_map( 'intval', $koboIds ) ), self::ID_SLOTS ) as $chunk ) {
			$ids = array_pad( $chunk, self::ID_SLOTS, 0 );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the plugin's own table, no WordPress API; the values come as one array, one per placeholder.
			$found = $wpdb->get_results( $wpdb->prepare( 'SELECT id, kobo_id, uuid, submitted_at, validation_status, lat, lng, data_json FROM %i WHERE form_id = %d AND kobo_id IN (%d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d, %d)', array_merge( [ $this->table, $formId ], $ids ) ), ARRAY_A );
			$rows  = array_merge( $rows, self::clean( $found ) );
		}
		return $rows;
	}

	/**
	 * Raw rows after an id, in id order. Never returned to callers.
	 *
	 * @param int $formId  Form id.
	 * @param int $afterId Last id read.
	 * @param int $limit   Rows.
	 * @return array<int, array<string, mixed>>
	 */
	private function rawPage( int $formId, int $afterId, int $limit ): array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table, no WordPress API.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, kobo_id, uuid, submitted_at, validation_status, lat, lng, data_json FROM %i WHERE form_id = %d AND id > %d ORDER BY id ASC LIMIT %d', $this->table, $formId, $afterId, $limit ), ARRAY_A );
		return self::clean( $rows );
	}

	/**
	 * Raw row to a filtered submission.
	 *
	 * @param array<string, mixed> $row     Raw row.
	 * @param Allowlist            $allowed Shared fields now.
	 */
	private function hydrate( array $row, Allowlist $allowed ): StoredSubmission {
		$shared = $this->policy->filterRecord( self::decode( $row['data_json'] ?? '' ), $allowed );
		// Coordinates only while their geopoint is shared.
		$coordinates = null !== $allowed->geopointPath() && null !== $row['lat'] && null !== $row['lng']
			? [ (float) $row['lat'], (float) $row['lng'] ]
			: null;
		return new StoredSubmission(
			(int) $row['id'],
			(int) $row['kobo_id'],
			(string) $row['uuid'],
			(string) $row['submitted_at'],
			null === $row['validation_status'] ? null : (string) $row['validation_status'],
			$coordinates,
			$shared
		);
	}

	/**
	 * Fingerprint of a stored row (same inputs as fingerprint()).
	 *
	 * @param array<string, mixed> $row Raw row.
	 */
	private static function rowFingerprint( array $row ): string {
		return self::hash(
			(string) $row['uuid'],
			(string) $row['submitted_at'],
			null === $row['validation_status'] ? null : (string) $row['validation_status'],
			null === $row['lat'] ? null : self::decimal( (float) $row['lat'] ),
			null === $row['lng'] ? null : self::decimal( (float) $row['lng'] ),
			(string) $row['data_json']
		);
	}

	/**
	 * Hash of a row's stored content.
	 *
	 * @param string      $uuid        Kobo _uuid.
	 * @param string      $submittedAt DATETIME.
	 * @param string|null $validation  Validation status code.
	 * @param string|null $lat         Latitude, 7 decimals.
	 * @param string|null $lng         Longitude, 7 decimals.
	 * @param string      $json        data_json.
	 */
	private static function hash( string $uuid, string $submittedAt, ?string $validation, ?string $lat, ?string $lng, string $json ): string {
		return hash( 'sha256', (string) wp_json_encode( [ $uuid, $submittedAt, $validation, $lat, $lng, $json ] ) );
	}

	/**
	 * A coordinate as DECIMAL(10,7) text.
	 *
	 * @param float $value Coordinate.
	 */
	private static function decimal( float $value ): string {
		return number_format( $value, 7, '.', '' );
	}

	/**
	 * Shared answers to JSON (an empty object when none are shared).
	 *
	 * @param array<string, mixed> $data Answers.
	 */
	private static function encode( array $data ): string {
		$json = wp_json_encode( [] === $data ? new \stdClass() : $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $json ) ) {
			throw new SubmissionNotSaved( esc_html( 'A submission could not be encoded.' ) );
		}
		return $json;
	}

	/**
	 * JSON column to an array ([] when absent or invalid).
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

	/**
	 * get_results() output to string-keyed rows.
	 *
	 * @param mixed $rows Rows.
	 * @return array<int, array<string, mixed>>
	 */
	private static function clean( $rows ): array {
		$out = [];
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
}
