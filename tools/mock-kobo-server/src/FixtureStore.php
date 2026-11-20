<?php
/**
 * Loads fixtures for the mock Kobo server.
 *
 * @package Qonnect\Kobo\Tools
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Tools\MockKobo;

/**
 * Reads tests/fixtures/kobo: asset details, record files and generator specs.
 */
final class FixtureStore {

	/**
	 * Loaded records keyed by uid.
	 *
	 * @var array<string, array<int, array<string, mixed>>>
	 */
	private array $records = [];

	/**
	 * Constructor.
	 *
	 * @param string $dir Fixture directory.
	 */
	public function __construct( private string $dir ) {
	}

	/**
	 * Decoded /me/ fixture.
	 *
	 * @return array<mixed>
	 */
	public function me(): array {
		return $this->readJson( $this->dir . '/me.json' );
	}

	/**
	 * Asset uids in stable order.
	 *
	 * @return string[]
	 */
	public function assetUids(): array {
		$uids  = [];
		$files = glob( $this->dir . '/assets/*.json' );
		foreach ( false === $files ? [] : $files as $file ) {
			$uids[] = basename( $file, '.json' );
		}
		sort( $uids );
		return $uids;
	}

	/**
	 * Asset detail, or null when unknown.
	 *
	 * @param string $uid Asset uid.
	 * @return array<mixed>|null
	 */
	public function asset( string $uid ): ?array {
		if ( 1 !== preg_match( '/^[A-Za-z0-9]+$/', $uid ) ) {
			return null;
		}
		$file = $this->dir . '/assets/' . $uid . '.json';
		return is_file( $file ) ? $this->readJson( $file ) : null;
	}

	/**
	 * All records for an asset, sorted by _id.
	 *
	 * @param string $uid Asset uid.
	 * @return array<int, array<string, mixed>>
	 */
	public function records( string $uid ): array {
		if ( ! isset( $this->records[ $uid ] ) ) {
			$plain     = $this->dir . '/data/' . $uid . '.json';
			$generator = $this->dir . '/data/' . $uid . '.generator.json';
			if ( is_file( $plain ) ) {
				$records = $this->readJson( $plain );
			} elseif ( is_file( $generator ) ) {
				$records = self::generate( $this->readJson( $generator ) );
			} else {
				$records = [];
			}
			$clean = [];
			foreach ( $records as $record ) {
				if ( is_array( $record ) ) {
					$clean[] = $record;
				}
			}
			usort( $clean, static fn( array $a, array $b ): int => (int) $a['_id'] <=> (int) $b['_id'] );
			$this->records[ $uid ] = $clean;
		}
		return $this->records[ $uid ];
	}

	/**
	 * Expands a generator spec into deterministic synthetic records.
	 *
	 * @param array<mixed> $spec Generator spec.
	 * @return array<int, array<string, mixed>>
	 */
	public static function generate( array $spec ): array {
		$count   = (int) ( $spec['count'] ?? 0 );
		$firstId = (int) ( $spec['first_id'] ?? 1 );
		$t0      = (int) strtotime( (string) ( $spec['first_submission_time'] ?? '2026-01-01T00:00:00' ) . 'Z' );
		$step    = (int) ( $spec['step_seconds'] ?? 3600 );
		$fields  = is_array( $spec['fields'] ?? null ) ? $spec['fields'] : [];

		$records = [];
		for ( $i = 0; $i < $count; $i++ ) {
			$id   = $firstId + $i;
			$time = $t0 + $i * $step;
			$uuid = sprintf( '6f0c2a1e-0000-4000-8000-%012d', $id );

			$record = [
				'_id'                => $id,
				'_uuid'              => $uuid,
				'_submission_time'   => gmdate( 'Y-m-d\TH:i:s', $time ),
				'_validation_status' => [],
				'_status'            => 'submitted_via_web',
				'_geolocation'       => [ null, null ],
				'_attachments'       => [],
				'_submitted_by'      => null,
				'_xform_id_string'   => (string) ( $spec['xform_id_string'] ?? '' ),
				'__version__'        => (string) ( $spec['version'] ?? '' ),
				'meta/instanceID'    => 'uuid:' . $uuid,
				'meta/rootUuid'      => 'uuid:' . $uuid,
				'start'              => gmdate( 'Y-m-d\TH:i:s.000+00:00', $time - 300 ),
				'end'                => gmdate( 'Y-m-d\TH:i:s.000+00:00', $time - 30 ),
			];

			foreach ( $fields as $name => $rule ) {
				if ( ! is_array( $rule ) ) {
					continue;
				}
				if ( isset( $rule['cycle'] ) && is_array( $rule['cycle'] ) && [] !== $rule['cycle'] ) {
					$value = (string) $rule['cycle'][ $i % count( $rule['cycle'] ) ];
				} elseif ( isset( $rule['range'] ) && is_array( $rule['range'] ) ) {
					$min   = (int) $rule['range'][0];
					$max   = (int) $rule['range'][1];
					$value = (string) ( $min + ( $i * 7919 ) % ( $max - $min + 1 ) );
				} elseif ( ! empty( $rule['date_from_submission'] ) ) {
					$value = gmdate( 'Y-m-d', $time );
				} else {
					continue;
				}
				if ( '' !== $value ) {
					// Kobo omits empty answers from records.
					$record[ (string) $name ] = $value;
				}
			}
			$records[] = $record;
		}
		return $records;
	}

	/**
	 * Reads and decodes a JSON file.
	 *
	 * @param string $file Path.
	 * @return array<mixed>
	 * @throws \RuntimeException When the file is not a JSON array/object.
	 */
	private function readJson( string $file ): array {
		$data = json_decode( (string) file_get_contents( $file ), true );
		if ( ! is_array( $data ) ) {
			throw new \RuntimeException( 'Invalid fixture: ' . basename( $file ) );
		}
		return $data;
	}
}
