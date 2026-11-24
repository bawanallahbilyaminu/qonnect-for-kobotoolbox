<?php
/**
 * Service container and hook registration.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Admin\Menu;
use Qonnect\Kobo\Admin\PrivacyPolicy;
use Qonnect\Kobo\Blocks\Registrar;
use Qonnect\Kobo\Blocks\Renderers\CountRenderer;
use Qonnect\Kobo\Blocks\Renderers\FormRenderer;
use Qonnect\Kobo\Blocks\Renderers\MapRenderer;
use Qonnect\Kobo\Blocks\Renderers\TableRenderer;
use Qonnect\Kobo\Connections\ConnectionRemover;
use Qonnect\Kobo\Connections\ConnectionRepository;
use Qonnect\Kobo\Connections\TokenCipher;
use Qonnect\Kobo\Connections\TokenSource;
use Qonnect\Kobo\Database\Schema;
use Qonnect\Kobo\Database\Transaction;
use Qonnect\Kobo\Forms\FieldPolicies;
use Qonnect\Kobo\Forms\FieldPolicyRepository;
use Qonnect\Kobo\Forms\FormImporter;
use Qonnect\Kobo\Forms\FormRepository;
use Qonnect\Kobo\Kobo\ClientFactory;
use Qonnect\Kobo\Kobo\Http\HttpTransport;
use Qonnect\Kobo\Kobo\Http\ServerUrlPolicy;
use Qonnect\Kobo\Kobo\Http\WpHttpTransport;
use Qonnect\Kobo\Kobo\SchemaParser;
use Qonnect\Kobo\Privacy\Policy;
use Qonnect\Kobo\Privacy\PrivacyRules;
use Qonnect\Kobo\Privacy\StrictRules;
use Qonnect\Kobo\Rest\ConnectionsController;
use Qonnect\Kobo\Rest\DataController;
use Qonnect\Kobo\Rest\DismissedController;
use Qonnect\Kobo\Rest\FormConfigController;
use Qonnect\Kobo\Rest\FormsController;
use Qonnect\Kobo\Rest\LogController;
use Qonnect\Kobo\Rest\PrivacyController;
use Qonnect\Kobo\Rest\SyncController;
use Qonnect\Kobo\Store\SubmissionRepository;
use Qonnect\Kobo\Support\CacheVersion;
use Qonnect\Kobo\Support\DebugLog;
use Qonnect\Kobo\Support\Capabilities;
use Qonnect\Kobo\Support\Clock;
use Qonnect\Kobo\Support\SystemClock;
use Qonnect\Kobo\Support\Logger;
use Qonnect\Kobo\Support\RateLimiter;
use Qonnect\Kobo\Support\ResponseCache;
use Qonnect\Kobo\Sync\CronHealth;
use Qonnect\Kobo\Sync\FormClient;
use Qonnect\Kobo\Sync\Puller;
use Qonnect\Kobo\Sync\Reconciler;
use Qonnect\Kobo\Sync\Scheduler;
use Qonnect\Kobo\Sync\SyncRunner;
use Qonnect\Kobo\Sync\SyncStateRepository;
use Qonnect\Kobo\Sync\Upserter;
use Qonnect\Kobo\Sync\Watchdog;

/**
 * Holds lazily built services and wires WordPress hooks.
 *
 * Services are keyed by class name and built once per request by their factory.
 */
final class Plugin {

	public const VERSION = '0.1.2';

	/**
	 * Service factories keyed by class name.
	 *
	 * @var array<string, callable(self): object>
	 */
	private array $factories = [];

	/**
	 * Built services keyed by class name.
	 *
	 * @var array<string, object>
	 */
	private array $instances = [];

	/**
	 * Path to the main plugin file.
	 *
	 * @var string
	 */
	private string $file;

	/**
	 * Constructor. Runs while the main plugin file is loading.
	 *
	 * @param string $file Absolute path to the main plugin file.
	 */
	public function __construct( string $file ) {
		$this->file = $file;
		$this->registerServices();

		/**
		 * The default services are registered; other plugins may add or
		 * replace services with Plugin::set().
		 *
		 * @param Plugin $plugin This plugin.
		 */
		do_action( 'qonnect_services_registered', $this );
	}

	/**
	 * Registers (or replaces) a service factory.
	 *
	 * @template T of object
	 * @param class-string<T>   $id      Service id (class name).
	 * @param callable(self): T $factory Builds the service.
	 */
	public function set( string $id, callable $factory ): void {
		$this->factories[ $id ] = $factory;
		unset( $this->instances[ $id ] );
	}

	/**
	 * Returns a service, building it on first use.
	 *
	 * @template T of object
	 * @param class-string<T> $id Service id (class name).
	 * @return T
	 * @throws \LogicException When no factory is registered for the id.
	 */
	public function get( string $id ): object {
		if ( ! isset( $this->instances[ $id ] ) ) {
			if ( ! isset( $this->factories[ $id ] ) ) {
				throw new \LogicException( esc_html( sprintf( 'No service registered for %s.', $id ) ) );
			}
			$service = ( $this->factories[ $id ] )( $this );
			if ( ! $service instanceof $id ) {
				throw new \LogicException( esc_html( sprintf( 'Factory for %s returned the wrong type.', $id ) ) );
			}
			$this->instances[ $id ] = $service;
		}

		/**
		 * Checked above.
		 *
		 * @var T $instance
		 */
		$instance = $this->instances[ $id ];
		return $instance;
	}

	/**
	 * Main plugin file path.
	 */
	public function file(): string {
		return $this->file;
	}

	/**
	 * Wires hooks. Runs on `plugins_loaded`.
	 */
	public function boot(): void {
		$scheduler = $this->get( Scheduler::class );
		// phpcs:ignore WordPress.WP.CronInterval.ChangeDetected -- intervals are 15 min, 30 min and 6 h; see Scheduler::INTERVALS.
		add_filter( 'cron_schedules', [ $scheduler, 'registerSchedules' ] );
		// Sync services are built only when an event or a registration fires.
		add_action(
			Scheduler::SYNC_HOOK,
			function ( $connectionId ): void {
				$this->get( SyncRunner::class )->scheduled( $connectionId );
			}
		);
		add_action(
			Scheduler::SYNC_NOW_HOOK,
			function ( $formId ): void {
				$this->get( SyncRunner::class )->manual( (int) $formId );
			}
		);
		add_action(
			Scheduler::WATCHDOG_HOOK,
			function (): void {
				$this->get( Watchdog::class )->run();
			}
		);
		add_action(
			'qonnect_form_registered',
			function ( $formId ) use ( $scheduler ): void {
				$forms = $this->get( FormRepository::class );
				$form  = $forms->find( (int) $formId );
				if ( null !== $form ) {
					$scheduler->ensureScheduled( $form->connectionId(), Scheduler::recurrenceForForms( $forms->forConnection( $form->connectionId() ) ), $this->get( Clock::class )->now() );
				}
			}
		);
		add_action(
			'qonnect_connection_deleted',
			static function ( $connectionId ) use ( $scheduler ): void {
				$scheduler->unschedule( (int) $connectionId );
			}
		);

		$activation = $this->get( Activation::class );
		add_action( 'wp_initialize_site', [ $activation, 'onNewSite' ], 200 );
		add_action( 'rest_api_init', [ $this, 'registerRestRoutes' ] );
		add_action(
			'init',
			function (): void {
				$this->get( Registrar::class )->register();
			}
		);

		$menu = $this->get( Menu::class );
		add_action( 'admin_menu', [ $menu, 'register' ] );
		add_action(
			'admin_init',
			function (): void {
				$this->get( PrivacyPolicy::class )->register();
			}
		);
		add_action( 'admin_enqueue_scripts', [ $menu, 'enqueue' ] );

		/**
		 * The plugin's hooks are wired (on plugins_loaded); other plugins wire
		 * theirs.
		 *
		 * @param Plugin $plugin This plugin.
		 */
		do_action( 'qonnect_booted', $this );

		$activation->maybeUpgrade();
	}

	/**
	 * Registers REST routes. Runs on `rest_api_init`, so the controllers are only
	 * built for REST requests.
	 */
	public function registerRestRoutes(): void {
		$this->get( ConnectionsController::class )->registerRoutes();
		$this->get( FormsController::class )->registerRoutes();
		$this->get( FormConfigController::class )->registerRoutes();
		$this->get( DataController::class )->registerRoutes();
		$this->get( SyncController::class )->registerRoutes();
		$this->get( LogController::class )->registerRoutes();
		$this->get( PrivacyController::class )->registerRoutes();
		$this->get( DismissedController::class )->registerRoutes();
	}

	/**
	 * Default service factories.
	 */
	private function registerServices(): void {
		$this->set( Menu::class, static fn( self $p ): Menu => new Menu( $p->file() ) );
		$this->set( FormRenderer::class, static fn( self $p ): FormRenderer => new FormRenderer( $p->get( FormRepository::class ) ) );
		$this->set(
			CountRenderer::class,
			static fn( self $p ): CountRenderer => new CountRenderer(
				$p->get( FormRepository::class ),
				$p->get( FieldPolicies::class ),
				$p->get( SubmissionRepository::class ),
				$p->get( ResponseCache::class ),
				$p->get( PrivacyRules::class )
			)
		);
		$this->set(
			TableRenderer::class,
			static fn( self $p ): TableRenderer => new TableRenderer(
				$p->get( FormRepository::class ),
				$p->get( FieldPolicies::class ),
				$p->get( SubmissionRepository::class ),
				$p->get( ResponseCache::class )
			)
		);
		$this->set(
			MapRenderer::class,
			static fn( self $p ): MapRenderer => new MapRenderer(
				$p->get( FormRepository::class ),
				$p->get( FieldPolicies::class ),
				$p->get( SubmissionRepository::class ),
				$p->get( SyncStateRepository::class )
			)
		);
		$this->set(
			Registrar::class,
			static fn( self $p ): Registrar => new Registrar(
				$p->file(),
				$p->get( FormRenderer::class ),
				$p->get( CountRenderer::class ),
				$p->get( TableRenderer::class ),
				$p->get( MapRenderer::class )
			)
		);
		$this->set(
			Schema::class,
			static function (): Schema {
				global $wpdb;
				return new Schema( $wpdb );
			}
		);
		$this->set( TokenCipher::class, static fn(): TokenCipher => TokenCipher::fromWordPress() );
		$this->set(
			ConnectionRepository::class,
			static function ( self $p ): ConnectionRepository {
				global $wpdb;
				return new ConnectionRepository( $wpdb, $p->get( TokenCipher::class ) );
			}
		);
		$this->set( TokenSource::class, static fn( self $p ): TokenSource => $p->get( ConnectionRepository::class ) );
		$this->set( ServerUrlPolicy::class, static fn(): ServerUrlPolicy => ServerUrlPolicy::fromWordPress() );
		$this->set( HttpTransport::class, static fn(): HttpTransport => new WpHttpTransport( ! ServerUrlPolicy::privateServersAllowed() ) );
		// The opt-in debug log (NFR-12); it writes nothing while it is off.
		$this->set(
			DebugLog::class,
			static function ( self $p ): DebugLog {
				global $wpdb;
				return new DebugLog( $wpdb, $p->get( Clock::class ) );
			}
		);
		$this->set( Logger::class, static fn( self $p ): Logger => $p->get( DebugLog::class ) );
		$this->set( LogController::class, static fn( self $p ): LogController => new LogController( $p->get( DebugLog::class ) ) );
		$this->set(
			PrivacyController::class,
			static fn( self $p ): PrivacyController => new PrivacyController(
				$p->get( FormRepository::class ),
				$p->get( FieldPolicies::class ),
				$p->get( SubmissionRepository::class ),
				$p->get( SyncStateRepository::class )
			)
		);
		$this->set( PrivacyPolicy::class, static fn(): PrivacyPolicy => new PrivacyPolicy() );
		$this->set( DismissedController::class, static fn(): DismissedController => new DismissedController() );
		$this->set(
			ClientFactory::class,
			static fn( self $p ): ClientFactory => new ClientFactory( $p->get( HttpTransport::class ), $p->get( Logger::class ) )
		);
		$this->set(
			ConnectionsController::class,
			static fn( self $p ): ConnectionsController => new ConnectionsController(
				$p->get( ConnectionRepository::class ),
				$p->get( ClientFactory::class ),
				$p->get( ServerUrlPolicy::class ),
				$p->get( ConnectionRemover::class )
			)
		);
		$this->set(
			Transaction::class,
			static function (): Transaction {
				global $wpdb;
				return new Transaction( $wpdb );
			}
		);
		$this->set(
			FieldPolicyRepository::class,
			static function (): FieldPolicyRepository {
				global $wpdb;
				return new FieldPolicyRepository( $wpdb );
			}
		);
		$this->set(
			FieldPolicies::class,
			static fn( self $p ): FieldPolicies => new FieldPolicies( $p->get( FieldPolicyRepository::class ), $p->get( Transaction::class ), $p->get( CacheVersion::class ) )
		);
		$this->set(
			ConnectionRemover::class,
			static fn( self $p ): ConnectionRemover => new ConnectionRemover(
				$p->get( ConnectionRepository::class ),
				$p->get( FormRepository::class ),
				$p->get( FieldPolicyRepository::class ),
				$p->get( Transaction::class ),
				$p->get( SubmissionRepository::class ),
				$p->get( CacheVersion::class )
			)
		);
		$this->set( Policy::class, static fn(): Policy => new Policy() );
		$this->set(
			CacheVersion::class,
			static function (): CacheVersion {
				global $wpdb;
				return new CacheVersion( $wpdb );
			}
		);
		$this->set(
			SubmissionRepository::class,
			static function ( self $p ): SubmissionRepository {
				global $wpdb;
				return new SubmissionRepository( $wpdb, $p->get( Policy::class ), $p->get( Transaction::class ) );
			}
		);
		$this->set(
			Upserter::class,
			static fn( self $p ): Upserter => new Upserter(
				$p->get( SubmissionRepository::class ),
				$p->get( SyncStateRepository::class ),
				$p->get( Policy::class ),
				$p->get( Transaction::class ),
				$p->get( CacheVersion::class )
			)
		);
		$this->set(
			Puller::class,
			static fn( self $p ): Puller => new Puller(
				$p->get( SyncStateRepository::class ),
				$p->get( FieldPolicies::class ),
				$p->get( FormClient::class ),
				$p->get( Upserter::class ),
				$p->get( Logger::class )
			)
		);
		$this->set( Clock::class, static fn(): Clock => new SystemClock() );
		$this->set( CronHealth::class, static fn(): CronHealth => new CronHealth() );
		$this->set(
			SyncStateRepository::class,
			static function (): SyncStateRepository {
				global $wpdb;
				return new SyncStateRepository( $wpdb );
			}
		);
		$this->set(
			FormClient::class,
			static fn( self $p ): FormClient => new FormClient( $p->get( ConnectionRepository::class ), $p->get( ClientFactory::class ), $p->get( ServerUrlPolicy::class ) )
		);
		$this->set(
			Reconciler::class,
			static fn( self $p ): Reconciler => new Reconciler(
				$p->get( FormClient::class ),
				$p->get( SubmissionRepository::class ),
				$p->get( SyncStateRepository::class ),
				$p->get( Puller::class ),
				$p->get( CacheVersion::class ),
				$p->get( Clock::class ),
				$p->get( Logger::class )
			)
		);
		$this->set(
			SyncRunner::class,
			static fn( self $p ): SyncRunner => new SyncRunner(
				$p->get( FormRepository::class ),
				$p->get( ConnectionRepository::class ),
				$p->get( SyncStateRepository::class ),
				$p->get( Puller::class ),
				$p->get( Reconciler::class ),
				$p->get( Clock::class ),
				$p->get( Logger::class )
			)
		);
		$this->set(
			Watchdog::class,
			static fn( self $p ): Watchdog => new Watchdog(
				$p->get( FormRepository::class ),
				$p->get( SyncStateRepository::class ),
				$p->get( Scheduler::class ),
				$p->get( SyncRunner::class ),
				$p->get( CronHealth::class ),
				$p->get( Clock::class ),
				$p->get( Logger::class )
			)
		);
		$this->set(
			FormConfigController::class,
			static fn( self $p ): FormConfigController => new FormConfigController( $p->get( FormRepository::class ), $p->get( FieldPolicies::class ), $p->get( CacheVersion::class ), $p->get( PrivacyRules::class ), $p->get( Scheduler::class ) )
		);
		$this->set(
			FormRepository::class,
			static function (): FormRepository {
				global $wpdb;
				return new FormRepository( $wpdb );
			}
		);
		$this->set( SchemaParser::class, static fn(): SchemaParser => new SchemaParser() );
		$this->set(
			FormImporter::class,
			static fn( self $p ): FormImporter => new FormImporter(
				$p->get( SchemaParser::class ),
				$p->get( FormRepository::class ),
				$p->get( FieldPolicyRepository::class ),
				$p->get( Transaction::class )
			)
		);
		$this->set(
			FormsController::class,
			static fn( self $p ): FormsController => new FormsController(
				$p->get( ConnectionRepository::class ),
				$p->get( FormRepository::class ),
				$p->get( FormImporter::class ),
				$p->get( ClientFactory::class ),
				$p->get( ServerUrlPolicy::class )
			)
		);
		$this->set( RateLimiter::class, static fn( self $p ): RateLimiter => new RateLimiter( $p->get( Clock::class ), $p->get( PrivacyRules::class ) ) );
		$this->set( PrivacyRules::class, static fn(): PrivacyRules => new StrictRules() );
		$this->set( ResponseCache::class, static fn( self $p ): ResponseCache => new ResponseCache( $p->get( CacheVersion::class ) ) );
		$this->set(
			DataController::class,
			static fn( self $p ): DataController => new DataController(
				$p->get( FormRepository::class ),
				$p->get( FieldPolicies::class ),
				$p->get( SubmissionRepository::class ),
				$p->get( SyncStateRepository::class ),
				$p->get( ResponseCache::class ),
				$p->get( RateLimiter::class ),
				$p->get( PrivacyRules::class )
			)
		);
		$this->set(
			SyncController::class,
			static fn( self $p ): SyncController => new SyncController(
				$p->get( FormRepository::class ),
				$p->get( ConnectionRepository::class ),
				$p->get( SyncStateRepository::class ),
				$p->get( SubmissionRepository::class ),
				$p->get( CacheVersion::class ),
				$p->get( Scheduler::class ),
				$p->get( CronHealth::class ),
				$p->get( Clock::class )
			)
		);
		$this->set( Capabilities::class, static fn(): Capabilities => new Capabilities() );
		$this->set( Scheduler::class, static fn(): Scheduler => new Scheduler() );
		$this->set(
			Activation::class,
			static fn( self $p ): Activation => new Activation(
				$p->get( Schema::class ),
				$p->get( Capabilities::class ),
				$p->get( Scheduler::class ),
				$p->file()
			)
		);
		$this->set(
			Deactivation::class,
			static fn( self $p ): Deactivation => new Deactivation( $p->get( Scheduler::class ) )
		);
		$this->set(
			Uninstaller::class,
			static fn( self $p ): Uninstaller => new Uninstaller(
				$p->get( Schema::class ),
				$p->get( Capabilities::class ),
				$p->get( Scheduler::class )
			)
		);
	}
}
