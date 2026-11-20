<?php
/**
 * Admin routes for a form's sync and stored data.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Rest;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Connections\ConnectionRepository;
use Qonnect\Kobo\Forms\Form;
use Qonnect\Kobo\Forms\FormNotSaved;
use Qonnect\Kobo\Forms\FormRepository;
use Qonnect\Kobo\Store\SubmissionNotSaved;
use Qonnect\Kobo\Store\SubmissionRepository;
use Qonnect\Kobo\Support\CacheVersion;
use Qonnect\Kobo\Support\ClientIp;
use Qonnect\Kobo\Support\Clock;
use Qonnect\Kobo\Support\RateLimiter;
use Qonnect\Kobo\Sync\CronHealth;
use Qonnect\Kobo\Sync\Scheduler;
use Qonnect\Kobo\Sync\SyncRunner;
use Qonnect\Kobo\Sync\SyncStateRepository;

/**
 * qonnect_manage plus a wp_rest nonce on every route (SEC-08):
 *
 *   POST   /forms/{id}/sync     "Sync now" (FR-34): queues a manual run, which
 *                               also ends FR-36's stop when it succeeds
 *   DELETE /forms/{id}/data     deletes everything stored for the form
 *                               (FR-54): submissions, indexed values, cache,
 *                               sync position; the form and its policies stay
 *   GET    /forms/{id}/status   sync status of one form
 *   GET    /status              every form's status and the cron health
 *
 * The manual run is queued as a single WP-Cron event and WP-Cron is spawned,
 * so the request returns at once and the sync runs in the background.
 */
final class SyncController extends RestController {

	public const SYNC_NOW_HOOK = Scheduler::SYNC_NOW_HOOK;

	public const E_FORM_NOT_FOUND = 'qonnect_form_not_found';
	public const E_SYNC_RUNNING   = 'qonnect_sync_running';

	/**
	 * Form storage.
	 *
	 * @var FormRepository
	 */
	private FormRepository $forms;

	/**
	 * Connection storage.
	 *
	 * @var ConnectionRepository
	 */
	private ConnectionRepository $connections;

	/**
	 * Sync state storage.
	 *
	 * @var SyncStateRepository
	 */
	private SyncStateRepository $states;

	/**
	 * Submission storage.
	 *
	 * @var SubmissionRepository
	 */
	private SubmissionRepository $submissions;

	/**
	 * Cache invalidation.
	 *
	 * @var CacheVersion
	 */
	private CacheVersion $cache;

	/**
	 * Scheduler.
	 *
	 * @var Scheduler
	 */
	private Scheduler $scheduler;

	/**
	 * Cron health record.
	 *
	 * @var CronHealth
	 */
	private CronHealth $health;

	/**
	 * Clock.
	 *
	 * @var Clock
	 */
	private Clock $clock;

	/**
	 * Constructor.
	 *
	 * @param FormRepository       $forms       Form storage.
	 * @param ConnectionRepository $connections Connection storage.
	 * @param SyncStateRepository  $states      Sync state storage.
	 * @param SubmissionRepository $submissions Submission storage.
	 * @param CacheVersion         $cache       Cache invalidation.
	 * @param Scheduler            $scheduler   Scheduler.
	 * @param CronHealth           $health      Cron health record.
	 * @param Clock                $clock       Clock.
	 */
	public function __construct( FormRepository $forms, ConnectionRepository $connections, SyncStateRepository $states, SubmissionRepository $submissions, CacheVersion $cache, Scheduler $scheduler, CronHealth $health, Clock $clock ) {
		$this->forms       = $forms;
		$this->connections = $connections;
		$this->states      = $states;
		$this->submissions = $submissions;
		$this->cache       = $cache;
		$this->scheduler   = $scheduler;
		$this->health      = $health;
		$this->clock       = $clock;
	}

	/**
	 * Permission check for this controller's admin routes: only users with
	 * the qonnect_manage capability, with a valid wp_rest nonce (SEC-08).
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return true|\WP_Error
	 */
	public function canManage( \WP_REST_Request $request ) {
		if ( ! current_user_can( 'qonnect_manage' ) ) {
			return self::forbidden();
		}
		return self::nonceError( $request ) ?? true;
	}

	/**
	 * Registers the routes. Runs on rest_api_init.
	 */
	public function registerRoutes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/forms/(?P<id>\d+)/sync',
			[
				[
					'methods'             => 'POST',
					'callback'            => [ $this, 'syncNow' ],
					'permission_callback' => [ $this, 'canManage' ],
				],
			]
		);
		register_rest_route(
			self::NAMESPACE,
			'/forms/(?P<id>\d+)/data',
			[
				[
					'methods'             => 'DELETE',
					'callback'            => [ $this, 'deleteData' ],
					'permission_callback' => [ $this, 'canManage' ],
				],
			]
		);
		register_rest_route(
			self::NAMESPACE,
			'/forms/(?P<id>\d+)/status',
			[
				[
					'methods'             => 'GET',
					'callback'            => [ $this, 'formStatus' ],
					'permission_callback' => [ $this, 'canManage' ],
				],
			]
		);
		register_rest_route(
			self::NAMESPACE,
			'/status',
			[
				[
					'methods'             => 'GET',
					'callback'            => [ $this, 'status' ],
					'permission_callback' => [ $this, 'canManage' ],
				],
			]
		);
	}

	/**
	 * POST /forms/{id}/sync.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function syncNow( \WP_REST_Request $request ) {
		$form = $this->forms->find( (int) $request->get_param( 'id' ) );
		if ( null === $form ) {
			return self::formNotFound();
		}
		$connection = $this->connections->find( $form->connectionId() );
		if ( null === $connection ) {
			return self::connectionNotFound();
		}
		if ( $connection->needsReauth() ) {
			return self::needsReauth( [ 'connection' => ConnectionsController::present( $connection ) ] );
		}
		if ( false === wp_next_scheduled( self::SYNC_NOW_HOOK, [ $form->id() ] ) ) {
			wp_schedule_single_event( $this->clock->now(), self::SYNC_NOW_HOOK, [ $form->id() ] );
		}
		spawn_cron();
		return new \WP_REST_Response(
			[
				'queued' => true,
				'status' => $this->present( $form ),
			],
			202
		);
	}

	/**
	 * DELETE /forms/{id}/data.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function deleteData( \WP_REST_Request $request ) {
		$form = $this->forms->find( (int) $request->get_param( 'id' ) );
		if ( null === $form ) {
			return self::formNotFound();
		}
		// The form's lock keeps a sync from writing rows while they are deleted.
		$token = bin2hex( random_bytes( 16 ) );
		if ( ! $this->states->acquireLock( $form->id(), $token, $this->clock->now(), SyncRunner::LOCK_TTL ) ) {
			return self::error( self::E_SYNC_RUNNING, __( 'A sync of this form is running. Try again in a few minutes.', 'qonnect-for-kobotoolbox' ), 409 );
		}
		try {
			$deleted = $this->submissions->deleteForForms( [ $form->id() ] );
			$this->states->reset( $form->id() );
			$this->cache->invalidate( [ $form->id() ] );
		} catch ( SubmissionNotSaved | FormNotSaved $e ) {
			return self::saveFailed();
		} finally {
			$this->states->releaseLock( $form->id(), $token );
		}
		return new \WP_REST_Response(
			[
				'deleted'             => true,
				'form_id'             => $form->id(),
				'submissions_deleted' => $deleted['submissions'],
			],
			200
		);
	}

	/**
	 * GET /forms/{id}/status.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function formStatus( \WP_REST_Request $request ) {
		$form = $this->forms->find( (int) $request->get_param( 'id' ) );
		return null === $form ? self::formNotFound() : new \WP_REST_Response( $this->present( $form ), 200 );
	}

	/**
	 * GET /status.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 */
	public function status( \WP_REST_Request $request ): \WP_REST_Response {
		$forms = [];
		foreach ( $this->forms->allIds() as $id ) {
			$form = $this->forms->find( $id );
			if ( null !== $form ) {
				$forms[] = $this->present( $form );
			}
		}
		$last = $this->health->last();
		$next = wp_next_scheduled( Scheduler::WATCHDOG_HOOK );
		return new \WP_REST_Response(
			[
				'cron'        => [
					'wp_cron_disabled'    => CronHealth::wpCronDisabled(),
					'alternate_wp_cron'   => defined( 'ALTERNATE_WP_CRON' ) && (bool) constant( 'ALTERNATE_WP_CRON' ),
					'watchdog_checked_at' => null === $last || ! isset( $last['checked_at'] ) ? null : self::isoTime( (int) $last['checked_at'] ),
					'next_watchdog'       => false === $next ? null : self::isoTime( (int) $next ),
					'last_watchdog'       => $last,
					'cron_url'            => site_url( 'wp-cron.php' ),
					'now'                 => self::isoTime( $this->clock->now() ),
				],
				'environment' => [
					'php'       => PHP_VERSION,
					'wordpress' => get_bloginfo( 'version' ),
					'plugin'    => \Qonnect\Kobo\Plugin::VERSION,
					'sodium'    => function_exists( 'sodium_crypto_secretbox' ),
					'debug_log' => self::debugLogOn(),
				],
				'rate_limit'  => self::rateLimitHealth(),
				'forms'       => $forms,
			],
			200
		);
	}

	/**
	 * One form's sync status (no answers, no response bodies).
	 *
	 * @param Form $form Form.
	 * @return array<string, mixed>
	 */
	private function present( Form $form ): array {
		$state     = $this->states->state( $form->id() );
		$now       = $this->clock->now();
		$scheduled = $this->scheduler->nextRun( $form->connectionId() );
		$due       = null === $state ? null : $state->nextSyncAt();
		$next      = null === $scheduled ? null : max( $scheduled, (int) $due );
		$error     = null === $state ? null : $state->lastError();
		return [
			'form_id'           => $form->id(),
			'name'              => $form->name(),
			'published'         => $form->published(),
			'connection_id'     => $form->connectionId(),
			'sync_status'       => null === $state ? 'idle' : $state->status(),
			'running'           => null !== $state && null !== $state->lockUntil() && $state->lockUntil() > $now,
			'failures'          => null === $state ? 0 : $state->failureCount(),
			'last_error'        => null === $error ? null : [
				'reason'      => $error['reason'],
				'http_status' => $error['http_status'],
				'retry_after' => $error['retry_after'],
				'at'          => self::iso( $error['at'] ),
			],
			'last_synced_at'    => self::iso( null === $state ? null : $state->lastSyncedAt() ),
			'next_run'          => self::isoTime( $next ),
			'interval'          => Scheduler::recurrenceFor( $form ),
			'reconciled_at'     => self::isoTime( null === $state ? null : $state->reconciledAt() ),
			'sweep_in_progress' => null !== $state && null !== $state->sweepAfterId(),
			'submissions'       => $this->submissions->count( $form->id() ),
		];
	}

	/**
	 * How public requests are told apart for the rate limit (SEC-07), for the
	 * Status page: by REMOTE_ADDR, or through the trusted proxies of
	 * QONNECT_TRUSTED_PROXIES (counts only; the ranges are not listed).
	 *
	 * @return array{client_address: string, trusted_proxies: int, invalid_trusted_proxies: int, limit_per_minute: int}
	 */
	private static function rateLimitHealth(): array {
		$proxies = ClientIp::trustedProxies();
		return [
			'client_address'          => [] === $proxies['ranges'] ? 'remote_addr' : 'x_forwarded_for_via_trusted_proxies',
			'trusted_proxies'         => count( $proxies['ranges'] ),
			'invalid_trusted_proxies' => $proxies['invalid'],
			'limit_per_minute'        => RateLimiter::LIMIT,
		];
	}

	/**
	 * Whether the debug log is on (qonnect_settings.debug).
	 */
	private static function debugLogOn(): bool {
		$settings = get_option( 'qonnect_settings', [] );
		return is_array( $settings ) && ! empty( $settings['debug'] );
	}

	/**
	 * Error for an unknown form id.
	 */
	private static function formNotFound(): \WP_Error {
		return self::error( self::E_FORM_NOT_FOUND, __( 'That form is not registered on this site.', 'qonnect-for-kobotoolbox' ), 404 );
	}
}
