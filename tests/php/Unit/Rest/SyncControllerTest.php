<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Rest;

use Brain\Monkey\Functions;
use Qonnect\Kobo\Forms\Form;
use Qonnect\Kobo\Rest\SyncController as S;
use Qonnect\Kobo\Support\CacheVersion;
use Qonnect\Kobo\Support\Capabilities;
use Qonnect\Kobo\Sync\CronHealth;
use Qonnect\Kobo\Sync\Scheduler;
use Qonnect\Kobo\Sync\SyncRunner;
use Qonnect\Kobo\Sync\SyncState;
use Qonnect\Kobo\Tests\Support\FixtureForms as F;
use Qonnect\Kobo\Tests\Support\InMemoryCron;
use Qonnect\Kobo\Tests\Unit\Sync\SyncTestCase;

/**
 * POST /forms/{id}/sync, DELETE /forms/{id}/data, GET /forms/{id}/status,
 * GET /status (FR-34, FR-36, FR-54, R7; SEC-08).
 */
final class SyncControllerTest extends SyncTestCase {

	use InMemoryCron;

	private const NONCE = 'good-nonce';

	/** @var array<string, bool> */
	private array $caps = [ Capabilities::MANAGE => true ];

	private int $spawned = 0;

	protected function setUp(): void {
		parent::setUp();
		$this->stubCron();
		Functions\when( 'wp_schedule_single_event' )->alias(
			function ( int $timestamp, string $hook, array $args = [] ): bool {
				$this->cron[ $timestamp ][ $hook ][ md5( serialize( $args ) ) ] = [
					'schedule' => false,
					'args'     => $args,
				];
				return true;
			}
		);
		Functions\when( 'spawn_cron' )->alias(
			function (): void {
				++$this->spawned;
			}
		);
		Functions\when( 'current_user_can' )->alias( fn( string $cap ): bool => $this->caps[ $cap ] ?? false );
		Functions\when( 'wp_verify_nonce' )->alias( static fn( $nonce, $action ) => self::NONCE === $nonce && 'wp_rest' === $action ? 1 : false );
		Functions\when( 'rest_authorization_required_code' )->justReturn( 403 );
	}

	private function controller(): S {
		return new S( $this->forms, $this->connections, $this->states, $this->submissions, new CacheVersion( $this->wpdb ), new Scheduler(), new CronHealth(), $this->clock );
	}

	private function form(): Form {
		return $this->register( F::GROUPED, [ 'household/size', 'household/members/member_age' ] );
	}

	/**
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function call( string $handler, ?Form $form = null, ?string $nonce = self::NONCE ) {
		$controller = $this->controller();
		$request    = new \WP_REST_Request( 'POST', '/qonnect/v1/x' );
		if ( null !== $form ) {
			$request->set_param( 'id', (string) $form->id() );
		}
		if ( null !== $nonce ) {
			$request->set_header( 'X-WP-Nonce', $nonce );
		}
		$allowed = $controller->canManage( $request );
		return true === $allowed ? $controller->{$handler}( $request ) : $allowed;
	}

	/**
	 * @param mixed $result
	 * @return array<string, mixed>
	 */
	private static function body( $result, int $status = 200 ): array {
		self::assertInstanceOf( \WP_REST_Response::class, $result, $result instanceof \WP_Error ? $result->get_error_code() : '' );
		self::assertSame( $status, $result->get_status() );
		return (array) json_decode( (string) json_encode( $result->get_data() ), true );
	}

	/**
	 * @param mixed $result
	 */
	private static function assertError( $result, string $code, int $status ): void {
		self::assertInstanceOf( \WP_Error::class, $result, 'Expected ' . $code );
		self::assertSame( $code, $result->get_error_code() );
		self::assertSame( $status, ( (array) $result->get_error_data() )['status'] );
	}

	private function state( Form $form ): SyncState {
		$state = $this->states->state( $form->id() );
		self::assertNotNull( $state );
		return $state;
	}

	// ---- Routes and permissions ----------------------------------------------------------

	public function test_sec08_routes_need_the_capability_and_a_nonce(): void {
		$routes = [];
		Functions\expect( 'register_rest_route' )->times( 4 )->andReturnUsing(
			static function ( string $ns, string $route, array $args ) use ( &$routes ): bool {
				$routes[ $route ] = $args[0]['methods'];
				self::assertIsArray( $args[0]['permission_callback'] );
				self::assertSame( 'canManage', $args[0]['permission_callback'][1] );
				return true;
			}
		);
		$this->controller()->registerRoutes();
		self::assertSame(
			[
				'/forms/(?P<id>\d+)/sync'   => 'POST',
				'/forms/(?P<id>\d+)/data'   => 'DELETE',
				'/forms/(?P<id>\d+)/status' => 'GET',
				'/status'                   => 'GET',
			],
			$routes
		);

		$form = $this->form();
		self::assertError( $this->call( 'deleteData', $form, null ), S::E_BAD_NONCE, 403 );
		self::assertError( $this->call( 'deleteData', $form, 'stale' ), S::E_BAD_NONCE, 403 );
		$this->caps = [];
		self::assertError( $this->call( 'deleteData', $form ), S::E_FORBIDDEN, 403 );
		self::assertError( $this->call( 'syncNow', $form ), S::E_FORBIDDEN, 403 );
		self::assertError( $this->call( 'status' ), S::E_FORBIDDEN, 403 );
	}

	public function test_an_unknown_form_is_404(): void {
		$form                                 = $this->form();
		$this->wpdb->rows['wp_qonnect_forms'] = [];
		foreach ( [ 'syncNow', 'deleteData', 'formStatus' ] as $handler ) {
			self::assertError( $this->call( $handler, $form ), S::E_FORM_NOT_FOUND, 404 );
		}
	}

	// ---- Sync now ----------------------------------------------------------------------------

	public function test_fr34_sync_now_queues_one_manual_run_and_returns_at_once(): void {
		$form = $this->form();
		$body = self::body( $this->call( 'syncNow', $form ), 202 );

		self::assertTrue( $body['queued'] );
		self::assertSame( $form->id(), $body['status']['form_id'] );
		self::assertSame( $this->clock->now, wp_next_scheduled( Scheduler::SYNC_NOW_HOOK, [ $form->id() ] ) );
		self::assertSame( 1, $this->spawned );
		self::assertSame( [], $this->http->requests, 'Nothing fetched during the request' );

		self::body( $this->call( 'syncNow', $form ), 202 );
		self::assertCount( 1, $this->cron[ $this->clock->now ][ Scheduler::SYNC_NOW_HOOK ], 'Queued once' );
	}

	public function test_fr36_the_queued_manual_run_ends_the_three_failure_stop(): void {
		$form                     = $this->form();
		$this->http->extraHeaders = [ 'X-Mock-Error' => '500' ];
		for ( $i = 0; $i < SyncRunner::MAX_FAILURES; $i++ ) {
			$this->runner()->manual( $form->id() );
		}
		self::assertSame( SyncState::STATUS_ERROR, $this->state( $form )->status() );
		$status = self::body( $this->call( 'formStatus', $form ) );
		self::assertSame( 'error', $status['sync_status'] );
		self::assertSame( 3, $status['failures'] );
		self::assertSame( 'server_error', $status['last_error']['reason'] );

		$this->http->extraHeaders = [];
		self::body( $this->call( 'syncNow', $form ), 202 );
		// What the qonnect_sync_now handler in Plugin does when WP-Cron fires it.
		$args = $this->cron[ $this->clock->now ][ Scheduler::SYNC_NOW_HOOK ][ md5( serialize( [ $form->id() ] ) ) ]['args'];
		self::assertSame( SyncRunner::SYNCED, $this->runner()->manual( (int) $args[0] ) );

		$status = self::body( $this->call( 'formStatus', $form ) );
		self::assertSame( 'idle', $status['sync_status'] );
		self::assertSame( 0, $status['failures'] );
		self::assertNull( $status['last_error'] );
		self::assertSame( 3, $status['submissions'] );
	}

	public function test_sync_now_refuses_a_connection_that_needs_its_token_again(): void {
		$form = $this->form();
		$this->connections->markNeedsReauth( $this->connectionId );
		self::assertError( $this->call( 'syncNow', $form ), S::E_NEEDS_REAUTH, 409 );
		self::assertSame( [], $this->cron );
	}

	// ---- Delete stored data -------------------------------------------------------------------------

	public function test_fr54_deleting_a_forms_data_removes_everything_stored_for_it(): void {
		$form  = $this->form();
		$other = $this->register( F::GEO, [ 'site_name' ] );
		$this->runner()->manual( $form->id() );
		$this->runner()->manual( $other->id() );
		$this->seedTransient( $this->wpdb, CacheVersion::transientPrefix( $form->id() ) . 'abc' );
		$version = ( new CacheVersion( $this->wpdb ) )->current( $form->id() );
		self::assertNotSame( [], $this->rows( $form ) );
		self::assertNotNull( $this->state( $form )->cursor() );

		$body = self::body( $this->call( 'deleteData', $form ) );

		self::assertSame(
			[
				'deleted'             => true,
				'form_id'             => $form->id(),
				'submissions_deleted' => 3,
			],
			$body
		);
		self::assertSame( [], $this->rows( $form ) );
		self::assertSame( [], array_filter( $this->wpdb->rows[ self::VALUES ] ?? [], static fn( array $r ): bool => $form->id() === $r['form_id'] ), 'Indexed values too' );
		self::assertCount( 3, $this->rows( $other ), 'Other forms keep theirs' );
		$state = $this->state( $form );
		self::assertNull( $state->cursor(), 'The next sync reads everything again' );
		self::assertNull( $state->syncedFields() );
		self::assertNull( $state->lastSyncedAt() );
		self::assertNull( $state->reconciledAt() );
		self::assertNull( $state->sweepAfterId() );
		self::assertNull( $state->lockUntil(), 'Lock released' );
		self::assertSame( $version + 1, ( new CacheVersion( $this->wpdb ) )->current( $form->id() ), 'Cached responses invalidated' );
		self::assertSame( [], array_filter( $this->transientKeys( $this->wpdb ), static fn( string $k ): bool => 0 === strpos( $k, CacheVersion::transientPrefix( $form->id() ) ) ) );
		self::assertNotNull( $this->forms->find( $form->id() ), 'The form stays registered' );
		self::assertNotSame( [], $this->policyRows->forForm( $form->id() ), 'Its field choices stay' );
		self::assertCount( 0, array_filter( $this->http->requests, static fn( array $r ): bool => 'DELETE' === ( $r['method'] ?? '' ) ), 'Nothing is deleted in Kobo' );
	}

	public function test_data_is_not_deleted_while_a_sync_of_the_form_runs(): void {
		$form = $this->form();
		$this->runner()->manual( $form->id() );
		self::assertTrue( $this->states->acquireLock( $form->id(), 'running-sync', $this->clock->now, SyncRunner::LOCK_TTL ) );

		self::assertError( $this->call( 'deleteData', $form ), S::E_SYNC_RUNNING, 409 );
		self::assertCount( 3, $this->rows( $form ) );
		self::assertNotNull( $this->state( $form )->lockUntil(), 'The sync keeps its lock' );
	}

	// ---- Status ----------------------------------------------------------------------------------------

	public function test_r7_status_per_form_and_cron_health(): void {
		$form      = $this->form();
		$scheduler = new Scheduler();
		$scheduler->ensureScheduled( $this->connectionId, 'hourly', $this->clock->now );
		$this->runner()->manual( $form->id() );
		( new CronHealth() )->record( $this->clock->now, [ 'forms' => 1 ] );
		Functions\when( 'site_url' )->alias( static fn( string $path ): string => 'https://site.test/' . $path );
		Functions\when( 'get_bloginfo' )->justReturn( '6.8' );
		$this->forms->setPublished( $form->id(), true );

		$body = self::body( $this->call( 'status' ) );

		self::assertSame( 'https://site.test/wp-cron.php', $body['cron']['cron_url'], 'For the server cron command' );
		self::assertSame( PHP_VERSION, $body['environment']['php'] );
		self::assertSame( '6.8', $body['environment']['wordpress'] );
		self::assertFalse( $body['environment']['debug_log'], 'Off by default' );
		self::assertTrue( $body['forms'][0]['published'] );

		self::assertFalse( $body['cron']['wp_cron_disabled'] );
		self::assertFalse( $body['cron']['alternate_wp_cron'] );
		self::assertSame( gmdate( 'Y-m-d\TH:i:s\Z', $this->clock->now ), $body['cron']['watchdog_checked_at'] );
		self::assertCount( 1, $body['forms'] );
		$status = $body['forms'][0];
		self::assertSame( $form->id(), $status['form_id'] );
		self::assertSame( 'idle', $status['sync_status'] );
		self::assertFalse( $status['running'] );
		self::assertSame( 0, $status['failures'] );
		self::assertNull( $status['last_error'] );
		self::assertNotNull( $status['last_synced_at'] );
		self::assertSame( gmdate( 'Y-m-d\TH:i:s\Z', $this->clock->now + 3600 ), $status['next_run'], 'The form is due again after its interval' );
		self::assertSame( 'hourly', $status['interval'] );
		self::assertSame( 3, $status['submissions'] );
		self::assertStringNotContainsString( 'Synthetic', (string) json_encode( $body ), 'No answers in the status' );
	}

	public function test_a_form_never_synced_and_without_an_event_has_no_next_run(): void {
		$status = self::body( $this->call( 'formStatus', $this->form() ) );
		self::assertSame( 'idle', $status['sync_status'] );
		self::assertNull( $status['next_run'] );
		self::assertNull( $status['last_synced_at'] );
		self::assertSame( 0, $status['submissions'] );
	}
}
