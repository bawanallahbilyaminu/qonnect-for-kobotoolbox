<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit;

use Brain\Monkey\Functions;
use Mockery;
use Mockery\MockInterface;
use Qonnect\Kobo\Activation;
use Qonnect\Kobo\Database\Schema;
use Qonnect\Kobo\Deactivation;
use Qonnect\Kobo\Support\Capabilities;
use Qonnect\Kobo\Sync\Scheduler;
use Qonnect\Kobo\Uninstaller;

/**
 * Activation, deactivation and uninstall orchestration, asserted on their
 * WordPress side effects.
 */
final class LifecycleTest extends TestCase {

	/** @var \wpdb&MockInterface */
	private $wpdb;

	/** @var array<string, \WP_Role> */
	private array $roles;

	/** @var string[] */
	private array $queries = [];

	protected function setUp(): void {
		parent::setUp();
		/** @var \wpdb&MockInterface $wpdb */
		$wpdb       = Mockery::mock( \wpdb::class )->makePartial();
		$this->wpdb = $wpdb;
		$this->wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			static fn( string $q, ...$a ): string => vsprintf(
				strtr(
					$q,
					[
						'%i' => '`%s`',
						'%s' => "'%s'",
					]
				),
				$a
			)
		);
		$this->wpdb->shouldReceive( 'query' )->andReturnUsing(
			function ( string $q ): int {
				$this->queries[] = $q;
				return 1;
			}
		);
		// Schema 8 migration checks: no field_policies table yet, no mask_mode column.
		$this->wpdb->shouldReceive( 'get_var' )->andReturn( null );
		$GLOBALS['wpdb'] = $this->wpdb;

		$this->roles           = [ 'administrator' => new \WP_Role( 'administrator', [ 'manage_options' => true ] ) ];
		$wpRoles               = new \stdClass();
		$wpRoles->role_objects = $this->roles;
		Functions\when( 'wp_roles' )->justReturn( $wpRoles );
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'delete_metadata' )->justReturn( true );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	private function activation(): Activation {
		return new Activation( new Schema( $this->wpdb ), new Capabilities(), new Scheduler(), '/plugins/qonnect-for-kobotoolbox/qonnect-for-kobotoolbox.php' );
	}

	private function uninstaller(): Uninstaller {
		return new Uninstaller( new Schema( $this->wpdb ), new Capabilities(), new Scheduler() );
	}

	/**
	 * @return string[]
	 */
	private function queriesStartingWith( string $prefix ): array {
		return array_values( array_filter( $this->queries, static fn( string $q ): bool => str_starts_with( $q, $prefix ) ) );
	}

	public function test_activation_creates_tables_grants_capability_and_schedules_watchdog(): void {
		Functions\expect( 'dbDelta' )->once();
		Functions\expect( 'update_option' )->once()->with( 'qonnect_db_version', Schema::VERSION );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\expect( 'wp_schedule_event' )->once()->with( Mockery::any(), 'hourly', Scheduler::WATCHDOG_HOOK );

		$this->activation()->activate( false );

		self::assertTrue( $this->roles['administrator']->has_cap( Capabilities::MANAGE ) );
	}

	public function test_nfr01_network_activation_sets_up_every_site(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'get_sites' )->justReturn( [ '1', '2', '3' ] );
		Functions\expect( 'switch_to_blog' )->times( 3 );
		Functions\expect( 'restore_current_blog' )->times( 3 );
		Functions\expect( 'dbDelta' )->times( 3 );
		Functions\when( 'update_option' )->justReturn( true );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_event' )->justReturn( true );

		$this->activation()->activate( true );
	}

	public function test_nfr01_a_new_site_is_set_up_only_when_the_plugin_is_network_active(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'plugin_basename' )->justReturn( 'qonnect-for-kobotoolbox/qonnect-for-kobotoolbox.php' );
		Functions\when( 'update_option' )->justReturn( true );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_event' )->justReturn( true );
		$site          = new \WP_Site( new \stdClass() );
		$site->blog_id = '7';

		Functions\when( 'get_site_option' )->justReturn( [ 'other/other.php' => 1 ] );
		Functions\expect( 'switch_to_blog' )->never();
		$this->activation()->onNewSite( $site );

		Functions\when( 'get_site_option' )->justReturn( [ 'qonnect-for-kobotoolbox/qonnect-for-kobotoolbox.php' => 1 ] );
		Functions\expect( 'switch_to_blog' )->once()->with( 7 );
		Functions\expect( 'restore_current_blog' )->once();
		Functions\expect( 'dbDelta' )->once();
		$this->activation()->onNewSite( $site );
	}

	public function test_maybe_upgrade_skips_when_version_is_current(): void {
		Functions\when( 'get_option' )->justReturn( Schema::VERSION );
		Functions\expect( 'dbDelta' )->never();

		$this->activation()->maybeUpgrade();
	}

	public function test_maybe_upgrade_runs_dbdelta_when_version_is_behind(): void {
		Functions\when( 'get_option' )->justReturn( '0' );
		Functions\expect( 'dbDelta' )->once();
		Functions\expect( 'update_option' )->once()->with( 'qonnect_db_version', Schema::VERSION );

		$this->activation()->maybeUpgrade();
	}

	public function test_deactivation_unschedules_cron_and_keeps_data(): void {
		Functions\expect( 'wp_unschedule_hook' )->times( count( Scheduler::HOOKS ) );
		Functions\expect( 'dbDelta' )->never();

		( new Deactivation( new Scheduler() ) )->deactivate( false );

		self::assertSame( [], $this->queries, 'Deactivation must not touch tables.' );
	}

	public function test_fr55_uninstall_drops_tables_options_and_transients(): void {
		$lookups = [];
		$this->wpdb->shouldReceive( 'get_col' )->once()->andReturnUsing(
			static function ( string $sql ) use ( &$lookups ): array {
				$lookups[] = $sql;
				return [ 'qonnect_settings', 'qonnect_db_version', '_transient_qonnect_count_12', '_transient_timeout_qonnect_count_12' ];
			}
		);
		Functions\when( 'get_option' )->justReturn( [] );
		Functions\expect( 'wp_unschedule_hook' )->times( count( Scheduler::HOOKS ) );
		Functions\expect( 'delete_option' )->once()->with( 'qonnect_settings' );
		Functions\expect( 'delete_option' )->once()->with( 'qonnect_db_version' );
		Functions\expect( 'delete_option' )->once()->with( '_transient_timeout_qonnect_count_12' );
		Functions\expect( 'delete_transient' )->once()->with( 'qonnect_count_12' );
		Functions\when( 'wp_cache_supports' )->justReturn( true );
		Functions\expect( 'wp_cache_flush_group' )->once()->with( 'qonnect' );
		$this->roles['administrator']->add_cap( Capabilities::MANAGE );

		$this->uninstaller()->run();

		$drops = $this->queriesStartingWith( 'DROP TABLE' );
		self::assertCount( 6, $drops );
		foreach ( Schema::TABLES as $i => $table ) {
			self::assertSame( "DROP TABLE IF EXISTS `wp_qonnect_{$table}`", $drops[ $i ] );
		}
		self::assertSame( [], $this->queriesStartingWith( 'DELETE' ), 'Options go through delete_option so caches are cleared' );
		self::assertStringContainsString( "LIKE 'qonnect\\_%'", $lookups[0] );
		self::assertStringContainsString( "LIKE '\\_transient\\_qonnect\\_%'", $lookups[0] );
		self::assertStringContainsString( "LIKE '\\_transient\\_timeout\\_qonnect\\_%'", $lookups[0] );
		self::assertFalse( $this->roles['administrator']->has_cap( Capabilities::MANAGE ) );
	}

	public function test_fr55_uninstall_keeps_data_when_admin_chose_keep(): void {
		Functions\when( 'get_option' )->justReturn( [ 'keep_data_on_uninstall' => true ] );
		Functions\expect( 'wp_unschedule_hook' )->times( count( Scheduler::HOOKS ) );
		Functions\expect( 'wp_cache_flush_group' )->never();

		$this->uninstaller()->run();

		self::assertSame( [], $this->queries );
	}

	public function test_fr55_the_keep_data_filter_keeps_the_data(): void {
		Functions\when( 'get_option' )->justReturn( [] );
		Functions\when( 'apply_filters' )->alias( static fn( string $hook, $value ) => 'qonnect_keep_data_on_uninstall' === $hook ? true : $value );
		Functions\expect( 'wp_unschedule_hook' )->times( count( Scheduler::HOOKS ) );
		Functions\expect( 'wp_cache_flush_group' )->never();

		$this->uninstaller()->run();

		self::assertSame( [], $this->queries );
	}

	public function test_fr55_uninstall_covers_every_site_in_a_network(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'get_sites' )->justReturn( [ 1, 2 ] );
		Functions\expect( 'switch_to_blog' )->twice();
		Functions\expect( 'restore_current_blog' )->twice();
		Functions\when( 'get_option' )->justReturn( [] );
		Functions\when( 'wp_unschedule_hook' )->justReturn( 0 );
		Functions\when( 'wp_cache_supports' )->justReturn( false );
		$this->wpdb->shouldReceive( 'get_col' )->twice()->andReturn( [] );

		$this->uninstaller()->run();

		self::assertCount( 12, $this->queriesStartingWith( 'DROP TABLE' ) );
	}
}
