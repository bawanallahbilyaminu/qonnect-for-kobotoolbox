<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Support;

use Qonnect\Kobo\Privacy\Allowlist;
use Qonnect\Kobo\Store\DataQuery;
use Qonnect\Kobo\Store\StoredSubmission;
use Qonnect\Kobo\Store\SubmissionReader;
use Qonnect\Kobo\Store\SubmissionRepository;

/**
 * SubmissionReader for unit tests: reads the stored rows through the real
 * repository (so they are filtered by the allowlist like in production) and
 * applies the query in PHP, since InMemoryWpdb has no JSON functions. The
 * SQL itself is tested in the integration suite. Records every query.
 */
final class ArraySubmissionReader implements SubmissionReader {

	/** @var array<int, array{0: string, 1: DataQuery|null}> */
	public array $calls = [];

	private SubmissionRepository $submissions;
	private InMemoryWpdb $wpdb;

	public function __construct( SubmissionRepository $submissions, InMemoryWpdb $wpdb ) {
		$this->submissions = $submissions;
		$this->wpdb        = $wpdb;
	}

	public function search( int $formId, Allowlist $allowed, DataQuery $query ): array {
		$this->calls[] = [ 'search', $query ];
		$rows          = array_values( array_filter( $this->all( $formId, $allowed ), fn( StoredSubmission $s ): bool => $this->matches( $s, $query, true ) ) );
		usort(
			$rows,
			static function ( StoredSubmission $a, StoredSubmission $b ) use ( $query ): int {
				if ( DataQuery::SORT_TIME === $query->sortPath ) {
					$cmp = strcmp( $a->submittedAt(), $b->submittedAt() );
				} else {
					$x   = $a->data()[ $query->sortPath ] ?? null;
					$y   = $b->data()[ $query->sortPath ] ?? null;
					$cmp = $query->sortNumeric ? ( (float) $x <=> (float) $y ) : strcmp( (string) $x, (string) $y );
				}
				$cmp = 0 === $cmp ? $a->id() <=> $b->id() : $cmp;
				return 'asc' === $query->sortDir ? $cmp : -$cmp;
			}
		);
		return [
			'total' => count( $rows ),
			'rows'  => array_slice( $rows, ( $query->page - 1 ) * $query->perPage, $query->perPage ),
		];
	}

	/**
	 * Records per stored answer of one field, like the values table.
	 *
	 * @param int    $formId Form id.
	 * @param string $path   Path.
	 * @return array<string, int>
	 */
	public function valueCounts( int $formId, string $path ): array {
		$this->calls[] = [ 'valueCounts', $path ];
		$out           = [];
		foreach ( $this->wpdb->rows['wp_qonnect_submissions'] ?? [] as $row ) {
			if ( $formId !== (int) $row['form_id'] ) {
				continue;
			}
			$data = (array) json_decode( (string) $row['data_json'], true );
			if ( isset( $data[ $path ] ) && is_scalar( $data[ $path ] ) && '' !== (string) $data[ $path ] ) {
				$key         = (string) $data[ $path ];
				$out[ $key ] = ( $out[ $key ] ?? 0 ) + 1;
			}
		}
		return $out;
	}

	public function countMatching( int $formId, DataQuery $query ): int {
		$this->calls[] = [ 'count', $query ];
		// Like the SQL (indexed values), filters see the stored answers; the
		// controller has already checked every filter path is shared.
		$count = 0;
		foreach ( $this->wpdb->rows['wp_qonnect_submissions'] ?? [] as $row ) {
			if ( $formId === (int) $row['form_id'] ) {
				$data   = (array) json_decode( (string) $row['data_json'], true );
				$s      = new StoredSubmission( (int) $row['id'], (int) $row['kobo_id'], (string) $row['uuid'], (string) $row['submitted_at'], null, null, $data );
				$count += $this->matches( $s, $query, false ) ? 1 : 0;
			}
		}
		return $count;
	}

	public function points( int $formId, Allowlist $allowed, ?array $bbox, int $limit ): array {
		$this->calls[] = [ 'points', null ];
		$rows          = array_values(
			array_filter(
				$this->all( $formId, $allowed ),
				static function ( StoredSubmission $s ) use ( $bbox ): bool {
					$c = $s->coordinates();
					return null !== $c && ( null === $bbox || ( $c[0] >= $bbox[0] && $c[0] <= $bbox[2] && $c[1] >= $bbox[1] && $c[1] <= $bbox[3] ) );
				}
			)
		);
		return [
			'total' => count( $rows ),
			'rows'  => array_slice( $rows, 0, $limit ),
		];
	}

	/**
	 * @return StoredSubmission[]
	 */
	private function all( int $formId, Allowlist $allowed ): array {
		$all   = [];
		$after = 0;
		do {
			$page = $this->submissions->page( $formId, $allowed, $after, SubmissionRepository::PAGE_MAX );
			$full = SubmissionRepository::PAGE_MAX === count( $page );
			foreach ( $page as $submission ) {
				$all[] = $submission;
				$after = $submission->id();
			}
		} while ( $full );
		return $all;
	}

	private function matches( StoredSubmission $s, DataQuery $query, bool $withSearch ): bool {
		$time = $s->submittedAt();
		if ( ( null !== $query->from && $time < $query->from ) || ( null !== $query->to && $time > $query->to ) ) {
			return false;
		}
		foreach ( $query->filters as $path => $value ) {
			if ( (string) ( $s->data()[ $path ] ?? '' ) !== $value ) {
				return false;
			}
		}
		if ( $withSearch && null !== $query->search ) {
			$text = (string) json_encode( array_values( $s->data() ), JSON_UNESCAPED_UNICODE );
			return false !== stripos( $text, $query->search );
		}
		return true;
	}
}
