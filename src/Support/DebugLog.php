<?php
/**
 * The opt-in debug log.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Support;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Database\Schema;

/**
 * NFR-12, SEC-06: an opt-in log of sync events and error reasons, kept in
 * `qonnect_log`. Off by default (`qonnect_settings.debug`); while off it
 * writes nothing.
 *
 * What may reach it:
 * - levels info, warning and error only (per-request "debug" lines are
 *   dropped), from a context: sync, api, admin, or another short
 *   lowercase name;
 * - the plugin's own fixed messages, which carry ids, counts, HTTP status
 *   codes and reason codes, never answers, tokens or response bodies;
 * - and, as a second guard, every message is cleaned before it is stored:
 *   anything that looks like a token or a long secret, an e-mail address, a
 *   URL's query string or a JSON body is replaced, control characters are
 *   removed and the text is cut to 300 characters.
 *
 * Size cap with rotation: at most MAX_ROWS entries; each write removes the
 * oldest beyond that.
 */
final class DebugLog implements Logger {

	public const MAX_ROWS   = 1000;
	public const MAX_LENGTH = 300;
	public const LEVELS     = [ 'info', 'warning', 'error' ];
	public const CONTEXTS   = [ 'sync', 'api', 'admin' ];
	public const OPTION     = 'qonnect_settings';
	public const SETTING    = 'debug';
	public const REDACTED   = '[redacted]';
	public const LIST_LIMIT = 200;

	/**
	 * WordPress database handle.
	 *
	 * @var \wpdb
	 */
	private \wpdb $wpdb;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private Clock $clock;

	/**
	 * Log table.
	 *
	 * @var string
	 */
	private string $table;

	/**
	 * Constructor.
	 *
	 * @param \wpdb $wpdb  WordPress database handle.
	 * @param Clock $clock Clock.
	 */
	public function __construct( \wpdb $wpdb, Clock $clock ) {
		$this->wpdb  = $wpdb;
		$this->clock = $clock;
		$this->table = ( new Schema( $wpdb ) )->table( 'log' );
	}

	/**
	 * Whether the log is on.
	 */
	public function enabled(): bool {
		$settings = get_option( self::OPTION, [] );
		return is_array( $settings ) && ! empty( $settings[ self::SETTING ] );
	}

	/**
	 * Turns the log on or off; other settings are kept.
	 *
	 * @param bool $enabled On.
	 */
	public function setEnabled( bool $enabled ): void {
		$settings                  = get_option( self::OPTION, [] );
		$settings                  = is_array( $settings ) ? $settings : [];
		$settings[ self::SETTING ] = $enabled;
		update_option( self::OPTION, $settings, false );
	}

	/**
	 * Records one entry when the log is on.
	 *
	 * @param string   $level   info, warning or error (debug is dropped).
	 * @param string   $context sync, api, admin, or another short lowercase name.
	 * @param string   $message Fixed message with ids, counts and reasons.
	 * @param int|null $formId  Form id.
	 */
	public function log( string $level, string $context, string $message, ?int $formId = null ): void {
		if ( ! in_array( $level, self::LEVELS, true ) || 1 !== preg_match( '/^[a-z]{2,20}$/', $context ) || ! $this->enabled() ) {
			return;
		}
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own log table.
		$ok = $wpdb->insert(
			$this->table,
			[
				'level'      => $level,
				'context'    => $context,
				'message'    => self::clean( $message ),
				'form_id'    => $formId,
				'created_at' => gmdate( 'Y-m-d H:i:s', $this->clock->now() ),
			],
			[ '%s', '%s', '%s', '%d', '%s' ]
		);
		if ( false === $ok ) {
			return; // A log that cannot be written must not break a sync.
		}
		$keepAfter = (int) $wpdb->insert_id - self::MAX_ROWS;
		if ( $keepAfter > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- rotation of the plugin's own log.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id <= %d', $this->table, $keepAfter ) );
		}
	}

	/**
	 * The newest entries, newest first.
	 *
	 * @param int $limit Entries, 1 to LIST_LIMIT.
	 * @return array<int, array{id: int, level: string, context: string, message: string, form_id: int|null, created_at: string}>
	 */
	public function entries( int $limit = self::LIST_LIMIT ): array {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own log, admin screen only.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, level, context, message, form_id, created_at FROM %i ORDER BY id DESC LIMIT %d', $this->table, max( 1, min( self::LIST_LIMIT, $limit ) ) ), ARRAY_A );
		$out  = [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			if ( is_array( $row ) ) {
				$out[] = [
					'id'         => (int) $row['id'],
					'level'      => (string) $row['level'],
					'context'    => (string) $row['context'],
					'message'    => (string) $row['message'],
					'form_id'    => null === $row['form_id'] ? null : (int) $row['form_id'],
					'created_at' => (string) $row['created_at'],
				];
			}
		}
		return $out;
	}

	/**
	 * Number of stored entries.
	 */
	public function count(): int {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own log.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $this->table ) );
	}

	/**
	 * Deletes every entry.
	 *
	 * @return int Entries deleted.
	 */
	public function clear(): int {
		$wpdb = $this->wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own log.
		$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id > %d', $this->table, 0 ) );
		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * A message as it may be stored.
	 *
	 * @param string $message Message.
	 */
	public static function clean( string $message ): string {
		$text = (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $message );
		// Anything after "Token" or "Bearer" in an Authorization-like phrase.
		$text = (string) preg_replace( '/\b(Token|Bearer|Authorization:?)\s+\S+/i', '$1 ' . self::REDACTED, $text );
		// JSON-looking bodies.
		$text = (string) preg_replace( '/[\{\[][^\}\]]*[\}\]]/', self::REDACTED, $text );
		// Query strings.
		$text = (string) preg_replace( '/\?\S*/', '?' . self::REDACTED, $text );
		// E-mail addresses.
		$text = (string) preg_replace( '/[^\s@]+@[^\s@]+\.[^\s@]+/', self::REDACTED, $text );
		// Long secrets: 32 or more letters, digits, - or _ (a Kobo token is 40 hex characters; form uids are 22).
		$text = (string) preg_replace( '/[A-Za-z0-9_\-]{32,}/', self::REDACTED, $text );
		$text = trim( (string) preg_replace( '/\s+/', ' ', $text ) );
		return mb_substr( $text, 0, self::MAX_LENGTH );
	}
}
