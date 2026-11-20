<?php
/**
 * The Qonnect admin menu and its React app.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Admin;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Support\Capabilities;

/**
 * Registers the top-level "Qonnect" menu with its Connections and Forms pages
 * (qonnect_manage only) and loads the admin app (build/admin/index.js) on
 * those pages and nowhere else. Each page prints the same mount point with a
 * data-page attribute that tells the app which screen to show.
 *
 * The app talks to qonnect/v1 through wp-api-fetch, whose root URL and
 * wp_rest nonce middleware WordPress core sets up when the script loads.
 */
final class Menu {

	public const SLUG         = 'qonnect';
	public const FORMS_SLUG   = 'qonnect-forms';
	public const PRIVACY_SLUG = 'qonnect-privacy';
	public const STATUS_SLUG  = 'qonnect-status';
	public const ROOT_ID      = 'qonnect-admin-root';
	public const SCRIPT       = 'qonnect-admin';
	public const TEXT_DOMAIN  = 'qonnect-for-kobotoolbox';

	/**
	 * Main plugin file, for asset URLs.
	 *
	 * @var string
	 */
	private string $pluginFile;

	/**
	 * Hook suffixes of the registered pages, once registered.
	 *
	 * @var string[]
	 */
	private array $hooks = [];

	/**
	 * Constructor.
	 *
	 * @param string $pluginFile Main plugin file.
	 */
	public function __construct( string $pluginFile ) {
		$this->pluginFile = $pluginFile;
	}

	/**
	 * Adds the menu. Runs on admin_menu.
	 */
	public function register(): void {
		$this->hooks = [];
		$this->remember(
			add_menu_page(
				__( 'Qonnect', 'qonnect-for-kobotoolbox' ),
				__( 'Qonnect', 'qonnect-for-kobotoolbox' ),
				Capabilities::MANAGE,
				self::SLUG,
				[ $this, 'renderConnections' ],
				'dashicons-admin-links',
				81
			)
		);
		// First submenu item repeats the slug, so the menu reads "Connections".
		add_submenu_page(
			self::SLUG,
			__( 'Connections', 'qonnect-for-kobotoolbox' ),
			__( 'Connections', 'qonnect-for-kobotoolbox' ),
			Capabilities::MANAGE,
			self::SLUG,
			[ $this, 'renderConnections' ]
		);
		$this->remember(
			add_submenu_page(
				self::SLUG,
				__( 'Forms', 'qonnect-for-kobotoolbox' ),
				__( 'Forms', 'qonnect-for-kobotoolbox' ),
				Capabilities::MANAGE,
				self::FORMS_SLUG,
				[ $this, 'renderForms' ]
			)
		);
		$this->remember(
			add_submenu_page(
				self::SLUG,
				__( 'Privacy', 'qonnect-for-kobotoolbox' ),
				__( 'Privacy', 'qonnect-for-kobotoolbox' ),
				Capabilities::MANAGE,
				self::PRIVACY_SLUG,
				[ $this, 'renderPrivacy' ]
			)
		);
		$this->remember(
			add_submenu_page(
				self::SLUG,
				__( 'Status', 'qonnect-for-kobotoolbox' ),
				__( 'Status', 'qonnect-for-kobotoolbox' ),
				Capabilities::MANAGE,
				self::STATUS_SLUG,
				[ $this, 'renderStatus' ]
			)
		);
	}

	/**
	 * Hook suffixes of the plugin's pages; empty before register().
	 *
	 * @return string[]
	 */
	public function hooks(): array {
		return $this->hooks;
	}

	/**
	 * Keeps a page's hook suffix.
	 *
	 * @param mixed $hook add_menu_page / add_submenu_page result.
	 */
	private function remember( $hook ): void {
		if ( is_string( $hook ) && '' !== $hook ) {
			$this->hooks[] = $hook;
		}
	}

	/**
	 * Loads the app on the plugin's own page only. Runs on admin_enqueue_scripts.
	 *
	 * @param string $hookSuffix Current admin page.
	 */
	public function enqueue( $hookSuffix ): void {
		if ( ! in_array( $hookSuffix, $this->hooks, true ) ) {
			return;
		}
		$asset = $this->asset();
		if ( null === $asset ) {
			return;
		}
		wp_enqueue_script(
			self::SCRIPT,
			plugins_url( 'build/admin/index.js', $this->pluginFile ),
			$asset['dependencies'],
			$asset['version'],
			true
		);
		wp_set_script_translations( self::SCRIPT, self::TEXT_DOMAIN, plugin_dir_path( $this->pluginFile ) . 'languages' );
		wp_enqueue_style( 'wp-components' );
		if ( is_readable( $this->buildPath( 'index.css' ) ) ) {
			wp_enqueue_style( self::SCRIPT, plugins_url( 'build/admin/index.css', $this->pluginFile ), [ 'wp-components' ], $asset['version'] );
			// The build also writes index-rtl.css; WordPress swaps it in on RTL sites.
			wp_style_add_data( self::SCRIPT, 'rtl', 'replace' );
		}
	}

	/**
	 * Connections page body.
	 */
	public function renderConnections(): void {
		$this->render( 'connections' );
	}

	/**
	 * Forms page body.
	 */
	public function renderForms(): void {
		$this->render( 'forms' );
	}

	/**
	 * Privacy page (FR-54).
	 */
	public function renderPrivacy(): void {
		$this->render( 'privacy' );
	}

	/**
	 * Status page (FR-71).
	 */
	public function renderStatus(): void {
		$this->render( 'status' );
	}

	/**
	 * Page body: the mount point for the app.
	 *
	 * @param string $page Screen the app shows.
	 */
	private function render( string $page ): void {
		echo '<div class="wrap qonnect-admin">';
		echo '<div id="' . esc_attr( self::ROOT_ID ) . '" data-page="' . esc_attr( $page ) . '">';
		if ( null === $this->asset() ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Some files of Qonnect for KoboToolbox are missing. Reinstall the plugin.', 'qonnect-for-kobotoolbox' ) . '</p></div>';
		} else {
			echo '<p>' . esc_html__( 'Loading…', 'qonnect-for-kobotoolbox' ) . '</p>';
		}
		echo '</div>';
		echo '<noscript><div class="notice notice-warning"><p>' . esc_html__( 'Qonnect needs JavaScript to manage connections and forms.', 'qonnect-for-kobotoolbox' ) . '</p></div></noscript>';
		echo '</div>';
	}

	/**
	 * Dependencies and version from the build's index.asset.php.
	 *
	 * @return array{dependencies: string[], version: string}|null
	 */
	private function asset(): ?array {
		$file = $this->buildPath( 'index.asset.php' );
		if ( ! is_readable( $file ) ) {
			return null;
		}
		$asset = require $file;
		if ( ! is_array( $asset ) ) {
			return null;
		}
		$deps = isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? array_values( array_filter( $asset['dependencies'], 'is_string' ) ) : [];
		return [
			'dependencies' => $deps,
			'version'      => isset( $asset['version'] ) && is_string( $asset['version'] ) ? $asset['version'] : '0',
		];
	}

	/**
	 * Absolute path of a file in build/admin.
	 *
	 * @param string $file File name.
	 */
	private function buildPath( string $file ): string {
		return dirname( $this->pluginFile ) . '/build/admin/' . $file;
	}
}
