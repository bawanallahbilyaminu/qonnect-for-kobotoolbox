<?php
/**
 * REST Services (hooks) kept by the mock Kobo server.
 *
 * @package Qonnect\Kobo\Tools
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Tools\MockKobo;

// Dev tool, never shipped: plain file functions for one JSON state file.
// phpcs:disable WordPress.WP.AlternativeFunctions

/**
 * One JSON file per fixture directory, so the built-in server (one PHP
 * process per request) remembers hooks between requests.
 *
 * - A working copy of the fixtures (e2e) keeps it inside the copy, in
 *   `_state/hooks.json`, so resetting the copy resets the hooks.
 * - The committed fixtures keep it in the system temp directory, never in
 *   tests/fixtures.
 *
 * Shapes follow a real KoboToolbox server: create
 * answers 201 with a uid; delete answers 204.
 */
final class HookStore {

	/**
	 * State file.
	 *
	 * @var string
	 */
	private string $file;

	/**
	 * Constructor.
	 *
	 * @param string $fixtureDir Fixture directory the server serves.
	 */
	public function __construct( string $fixtureDir ) {
		$this->file = self::path( $fixtureDir );
	}

	/**
	 * State file of a fixture directory.
	 *
	 * @param string $fixtureDir Fixture directory.
	 */
	public static function path( string $fixtureDir ): string {
		$dir     = self::real( $fixtureDir );
		$default = self::real( MockKoboServer::defaultFixtureDir() );
		if ( $dir !== $default ) {
			return $dir . '/_state/hooks.json';
		}
		return sys_get_temp_dir() . '/qonnect-mock-kobo-hooks-' . substr( md5( $dir ), 0, 10 ) . '.json';
	}

	/**
	 * A directory's real path, or the path as given.
	 *
	 * @param string $dir Directory.
	 */
	private static function real( string $dir ): string {
		$real = realpath( $dir );
		return false === $real ? $dir : $real;
	}

	/**
	 * Forgets every hook (tests).
	 *
	 * @param string $fixtureDir Fixture directory.
	 */
	public static function reset( string $fixtureDir ): void {
		$file = self::path( $fixtureDir );
		if ( is_file( $file ) ) {
			unlink( $file );
		}
	}

	/**
	 * Hooks of an asset, oldest first.
	 *
	 * @param string $asset Asset uid.
	 * @return array<int, array<string, mixed>>
	 */
	public function all( string $asset ): array {
		return array_values( $this->load()[ $asset ] ?? [] );
	}

	/**
	 * One hook, or null.
	 *
	 * @param string $asset Asset uid.
	 * @param string $uid   Hook uid.
	 * @return array<string, mixed>|null
	 */
	public function find( string $asset, string $uid ): ?array {
		return $this->load()[ $asset ][ $uid ] ?? null;
	}

	/**
	 * Saves a hook.
	 *
	 * @param string               $asset Asset uid.
	 * @param array<string, mixed> $hook  Hook with its uid.
	 */
	public function put( string $asset, array $hook ): void {
		$all                                    = $this->load();
		$all[ $asset ][ (string) $hook['uid'] ] = $hook;
		$this->save( $all );
	}

	/**
	 * Deletes a hook; false when there was none.
	 *
	 * @param string $asset Asset uid.
	 * @param string $uid   Hook uid.
	 */
	public function delete( string $asset, string $uid ): bool {
		$all = $this->load();
		if ( ! isset( $all[ $asset ][ $uid ] ) ) {
			return false;
		}
		unset( $all[ $asset ][ $uid ] );
		$this->save( $all );
		return true;
	}

	/**
	 * Everything stored.
	 *
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	private function load(): array {
		if ( ! is_file( $this->file ) ) {
			return [];
		}
		$data = json_decode( (string) file_get_contents( $this->file ), true );
		return is_array( $data ) ? $data : [];
	}

	/**
	 * Writes everything.
	 *
	 * @param array<string, array<string, array<string, mixed>>> $all State.
	 */
	private function save( array $all ): void {
		$dir = dirname( $this->file );
		if ( ! is_dir( $dir ) ) {
			mkdir( $dir, 0700, true );
		}
		file_put_contents( $this->file, (string) json_encode( $all, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ), LOCK_EX );
	}
}
