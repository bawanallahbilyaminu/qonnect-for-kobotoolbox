<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Admin;

use Brain\Monkey\Functions;
use Mockery;
use Qonnect\Kobo\Admin\Menu;
use Qonnect\Kobo\Support\Capabilities;
use Qonnect\Kobo\Tests\Unit\TestCase;

/**
 * The Qonnect admin pages: qonnect_manage only, scripts on their own pages only.
 */
final class MenuTest extends TestCase {

	private string $plugin;

	protected function setUp(): void {
		parent::setUp();
		$this->plugin = sys_get_temp_dir() . '/qonnect-menu-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->plugin . '/build/admin', 0700, true );
		Functions\when( 'plugins_url' )->alias( static fn( string $path ): string => 'https://example.test/wp-content/plugins/qonnect-for-kobotoolbox/' . $path );
		Functions\when( 'plugin_dir_path' )->alias( static fn( string $file ): string => dirname( $file ) . '/' );
	}

	protected function tearDown(): void {
		foreach ( [ 'index.asset.php', 'index.css', 'index.js' ] as $file ) {
			@unlink( $this->plugin . '/build/admin/' . $file );
		}
		@rmdir( $this->plugin . '/build/admin' );
		@rmdir( $this->plugin . '/build' );
		@rmdir( $this->plugin );
		parent::tearDown();
	}

	private function menu(): Menu {
		return new Menu( $this->plugin . '/qonnect-for-kobotoolbox.php' );
	}

	private function writeBuild( bool $css = true ): void {
		file_put_contents( $this->plugin . '/build/admin/index.asset.php', "<?php return array( 'dependencies' => array( 'wp-api-fetch', 'wp-components', 'wp-element', 'wp-i18n' ), 'version' => 'abc123' );" );
		if ( $css ) {
			file_put_contents( $this->plugin . '/build/admin/index.css', '.x{}' );
		}
	}

	private function registered(): Menu {
		Functions\when( 'add_menu_page' )->justReturn( 'toplevel_page_qonnect' );
		Functions\when( 'add_submenu_page' )->alias( static fn( $parentSlug, $title, $menu, $cap, $slug ) => Menu::FORMS_SLUG === $slug ? 'qonnect_page_qonnect-forms' : 'toplevel_page_qonnect' );
		$menu = $this->menu();
		$menu->register();
		return $menu;
	}

	public function test_sec08_menu_and_submenus_require_qonnect_manage(): void {
		Functions\expect( 'add_menu_page' )->once()->with( 'Qonnect', 'Qonnect', Capabilities::MANAGE, Menu::SLUG, Mockery::type( 'array' ), 'dashicons-admin-links', 81 )->andReturn( 'toplevel_page_qonnect' );
		Functions\expect( 'add_submenu_page' )->once()->with( Menu::SLUG, 'Connections', 'Connections', Capabilities::MANAGE, Menu::SLUG, Mockery::type( 'array' ) )->andReturn( 'toplevel_page_qonnect' );
		Functions\expect( 'add_submenu_page' )->once()->with( Menu::SLUG, 'Forms', 'Forms', Capabilities::MANAGE, Menu::FORMS_SLUG, Mockery::type( 'array' ) )->andReturn( 'qonnect_page_qonnect-forms' );
		Functions\expect( 'add_submenu_page' )->once()->with( Menu::SLUG, 'Privacy', 'Privacy', Capabilities::MANAGE, Menu::PRIVACY_SLUG, Mockery::type( 'array' ) )->andReturn( 'qonnect_page_qonnect-privacy' );
		Functions\expect( 'add_submenu_page' )->once()->with( Menu::SLUG, 'Status', 'Status', Capabilities::MANAGE, Menu::STATUS_SLUG, Mockery::type( 'array' ) )->andReturn( 'qonnect_page_qonnect-status' );

		$menu = $this->menu();
		$menu->register();

		self::assertSame( [ 'toplevel_page_qonnect', 'qonnect_page_qonnect-forms', 'qonnect_page_qonnect-privacy', 'qonnect_page_qonnect-status' ], $menu->hooks() );
	}

	public function test_scripts_load_only_on_the_plugin_page(): void {
		$this->writeBuild();
		$menu = $this->registered();
		Functions\expect( 'wp_enqueue_script' )->never();
		Functions\expect( 'wp_enqueue_style' )->never();

		$menu->enqueue( 'index.php' );
		$menu->enqueue( 'toplevel_page_other-plugin' );
		$menu->enqueue( 'options-general.php' );
	}

	public function test_plugin_page_loads_the_app_with_its_dependencies_translations_and_styles(): void {
		$this->writeBuild();
		$menu = $this->registered();
		Functions\expect( 'wp_enqueue_script' )->once()->with(
			Menu::SCRIPT,
			'https://example.test/wp-content/plugins/qonnect-for-kobotoolbox/build/admin/index.js',
			[ 'wp-api-fetch', 'wp-components', 'wp-element', 'wp-i18n' ],
			'abc123',
			true
		);
		Functions\expect( 'wp_set_script_translations' )->once()->with( Menu::SCRIPT, 'qonnect-for-kobotoolbox', $this->plugin . '/languages' );
		Functions\expect( 'wp_enqueue_style' )->once()->with( 'wp-components' );
		Functions\expect( 'wp_enqueue_style' )->once()->with( Menu::SCRIPT, 'https://example.test/wp-content/plugins/qonnect-for-kobotoolbox/build/admin/index.css', [ 'wp-components' ], 'abc123' );
		Functions\expect( 'wp_style_add_data' )->once()->with( Menu::SCRIPT, 'rtl', 'replace' );

		$menu->enqueue( 'toplevel_page_qonnect' );
	}

	public function test_forms_page_loads_the_same_app(): void {
		$this->writeBuild();
		$menu = $this->registered();
		Functions\expect( 'wp_enqueue_script' )->once()->with( Menu::SCRIPT, Mockery::any(), Mockery::any(), 'abc123', true );
		Functions\when( 'wp_set_script_translations' )->justReturn( true );
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		Functions\when( 'wp_style_add_data' )->justReturn( true );

		$menu->enqueue( 'qonnect_page_qonnect-forms' );
	}

	public function test_nothing_is_enqueued_before_the_menu_exists_or_without_a_build(): void {
		Functions\expect( 'wp_enqueue_script' )->never();

		$this->menu()->enqueue( 'toplevel_page_qonnect' );
		$this->registered()->enqueue( 'toplevel_page_qonnect' );
	}

	public function test_render_outputs_the_mount_point_and_a_noscript_notice(): void {
		$this->writeBuild( false );

		ob_start();
		$this->menu()->renderConnections();
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<div id="qonnect-admin-root" data-page="connections">', $html );
		self::assertStringContainsString( '<noscript>', $html );
		self::assertStringContainsString( 'Loading', $html );
	}

	public function test_forms_page_tells_the_app_which_screen_to_show(): void {
		$this->writeBuild( false );

		ob_start();
		$this->menu()->renderForms();
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<div id="qonnect-admin-root" data-page="forms">', $html );
	}

	public function test_render_explains_a_missing_build(): void {
		ob_start();
		$this->menu()->renderForms();
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'notice-error', $html );
		self::assertStringContainsString( 'Reinstall the plugin.', $html );
		self::assertStringNotContainsString( 'npm', $html );
	}
}
