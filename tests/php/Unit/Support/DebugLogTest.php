<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Support;

use Qonnect\Kobo\Support\DebugLog;
use Qonnect\Kobo\Sync\SyncRunner;
use Qonnect\Kobo\Tests\Support\FixtureForms as F;
use Qonnect\Kobo\Tests\Unit\Sync\SyncTestCase;

/**
 * The opt-in debug log (NFR-12, SEC-06; T-P8): off by default, sync events
 * and error reasons only, a size cap with rotation, and no token, answer or
 * response body can reach it.
 */
final class DebugLogTest extends SyncTestCase {

	private const LOG = 'wp_qonnect_log';

	private function debugLog(): DebugLog {
		return new DebugLog( $this->wpdb, $this->clock );
	}

	/**
	 * Everything stored in the log table, as one string.
	 */
	private function stored(): string {
		return (string) json_encode( $this->wpdb->rows[ self::LOG ] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	/**
	 * Every text answer in the synthetic fixtures (at least 4 characters and
	 * not a bare number, so counts in messages do not match by accident).
	 *
	 * @return string[]
	 */
	private static function fixtureValues(): array {
		$values = [];
		$walk   = static function ( $value ) use ( &$walk, &$values ): void {
			if ( is_array( $value ) ) {
				array_walk( $value, $walk );
			} elseif ( is_string( $value ) && strlen( $value ) >= 4 && ! is_numeric( $value ) ) {
				$values[] = $value;
			}
		};
		foreach ( [ F::GROUPED, F::GEO ] as $uid ) {
			foreach ( F::records( $uid ) as $record ) {
				foreach ( $record as $key => $value ) {
					if ( 0 !== strpos( (string) $key, '_' ) ) {
						$walk( $value );
					}
				}
			}
		}
		return array_values( array_unique( $values ) );
	}

	public function test_nfr12_off_by_default_it_writes_nothing(): void {
		$log = $this->debugLog();
		self::assertFalse( $log->enabled() );
		$log->log( 'error', 'sync', 'Form 1 sync stopped (server_error).', 1 );
		self::assertSame( [], $this->wpdb->rows[ self::LOG ] ?? [] );
		self::assertSame( 0, $log->count() );
	}

	public function test_on_it_keeps_sync_events_and_error_reasons_only(): void {
		$log                               = $this->debugLog();
		$this->options['qonnect_settings'] = [ 'cache_ttl' => 600 ];
		$log->setEnabled( true );
		self::assertSame(
			[
				'cache_ttl' => 600,
				'debug'     => true,
			],
			$this->options['qonnect_settings'],
			'Other settings are kept'
		);

		$log->log( 'info', 'sync', 'Form 1 synced: 1 pages, 3 records.', 1 );
		$log->log( 'warning', 'api', 'GET /assets/x/data/ -> HTTP 500 in 12 ms' );
		$log->log( 'error', 'sync', 'Form 1: sync stopped after 3 failures in a row (server_error).', 1 );
		$log->log( 'debug', 'api', 'GET /assets/x/data/ -> HTTP 200 in 9 ms' );
		$log->log( 'info', 'Not a context!', 'Not one of ours.' );

		$entries = $log->entries();
		self::assertSame( [ 'error', 'warning', 'info' ], array_column( $entries, 'level' ), 'Newest first; per-request debug lines and unknown areas are dropped' );
		self::assertSame( 1, $entries[0]['form_id'] );
		self::assertNull( $entries[1]['form_id'] );
		self::assertSame( gmdate( 'Y-m-d H:i:s', $this->clock->now ), $entries[0]['created_at'] );

		$log->setEnabled( false );
		$log->log( 'error', 'sync', 'After switching off.' );
		self::assertSame( 3, $log->count() );
	}

	public function test_a_size_cap_with_rotation_and_clear(): void {
		$log = $this->debugLog();
		$log->setEnabled( true );
		for ( $i = 1; $i <= DebugLog::MAX_ROWS + 25; $i++ ) {
			$log->log( 'info', 'sync', 'Entry ' . $i );
		}
		self::assertSame( DebugLog::MAX_ROWS, $log->count(), 'The oldest are removed' );
		self::assertSame( 'Entry ' . ( DebugLog::MAX_ROWS + 25 ), $log->entries( 1 )[0]['message'] );
		self::assertCount( DebugLog::LIST_LIMIT, $log->entries( 5000 ), 'The viewer shows at most 200' );
		$messages = array_column( $this->wpdb->rows[ self::LOG ], 'message' );
		self::assertNotContains( 'Entry 25', $messages );
		self::assertContains( 'Entry 26', $messages );

		self::assertSame( DebugLog::MAX_ROWS, $log->clear() );
		self::assertSame( 0, $log->count() );
	}

	public function test_sec06_tokens_secrets_bodies_and_long_text_are_cleaned_before_storing(): void {
		$token = str_repeat( 'a1b2c3d4e5', 4 );
		self::assertSame( 40, strlen( $token ), 'As long as a Kobo token' );
		$clean = DebugLog::clean( "GET /api/v2/assets/aSimpleFixture00000001/data/?query={\"name\":\"Amina Bello\"}&token={$token}\n Authorization: Token {$token} body {\"head\": \"Amina Bello\", \"phone\": \"+2348000000000\"} user amina@example.org bare {$token}" );

		self::assertStringNotContainsString( $token, $clean );
		self::assertStringNotContainsString( 'Amina', $clean );
		self::assertStringNotContainsString( '+234', $clean );
		self::assertStringNotContainsString( 'amina@', $clean );
		self::assertStringNotContainsString( "\n", $clean );
		self::assertStringContainsString( 'aSimpleFixture00000001', $clean, 'Form uids (22 characters) stay readable' );
		self::assertStringContainsString( DebugLog::REDACTED, $clean );
		self::assertSame( DebugLog::MAX_LENGTH, mb_strlen( DebugLog::clean( str_repeat( 'word ', 200 ) ) ) );
		self::assertStringContainsString( 'Token ' . DebugLog::REDACTED, DebugLog::clean( 'Token Sy7Nq2Wk9Lp4' ), 'Even a short token after "Token"' );
	}

	public function test_tp8_no_token_or_answer_reaches_the_log_through_real_syncs_and_failures(): void {
		// Every field shared, so every answer goes through the sync.
		$form  = $this->register( F::GROUPED, [ 'household/head_name', 'household/size', 'household/members/member_age', 'household/members/member_sex', 'services', 'monthly_income', 'start' ] );
		$geo   = $this->register( F::GEO, [ 'site_name', 'location', 'status', 'caretaker_phone', 'visit_time', 'route', 'photo' ] );
		$log   = $this->debugLog();
		$runAs = function () use ( $form, $geo ): void {
			$this->runner()->manual( $form->id() );
			$this->runner()->manual( $geo->id() );
		};

		$runAs();
		$this->clock->advance( 7200 );
		$this->http->extraHeaders = [ 'X-Mock-Error' => '500' ];
		$runAs();
		$this->clock->advance( 7200 );
		$this->http->extraHeaders = [ 'X-Mock-Error' => '429' ];
		$runAs();
		$this->clock->advance( 7200 );
		$this->http->extraHeaders = [ 'X-Mock-Error' => '401' ];
		$runAs();
		self::assertSame( SyncRunner::SKIP_NEEDS_REAUTH, $this->runner()->manual( $form->id() ) );

		self::assertGreaterThan( 5, count( $this->log->entries ), 'The syncs did log' );
		$log->setEnabled( true );
		foreach ( $this->log->entries as $entry ) {
			$log->log( $entry['level'], $entry['context'], $entry['message'], $entry['formId'] );
		}
		self::assertGreaterThan( 3, $log->count() );

		$stored = $this->stored();
		self::assertStringNotContainsString( self::TOKEN, $stored, 'The token never reaches the log' );
		self::assertStringNotContainsString( self::TOKEN, $this->log->text(), 'Not even in the messages before cleaning' );
		$values = self::fixtureValues();
		self::assertGreaterThan( 10, count( $values ), 'Sanity: the fixtures have answers to look for' );
		foreach ( $values as $value ) {
			self::assertStringNotContainsString( $value, $stored, 'An answer reached the log: ' . $value );
			self::assertStringNotContainsString( $value, $this->log->text(), 'An answer is in a log message: ' . $value );
		}
		self::assertStringContainsString( 'server_error', $stored, 'Error reasons are what the log is for' );
	}
}
