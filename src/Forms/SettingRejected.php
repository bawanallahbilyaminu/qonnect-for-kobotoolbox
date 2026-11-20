<?php
/**
 * Refused form setting.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Forms;

defined( 'ABSPATH' ) || exit;

/**
 * Raised by FormSettings::with() for an unknown key or an invalid value.
 */
final class SettingRejected extends \RuntimeException {

	/**
	 * Setting key.
	 *
	 * @var string
	 */
	private string $setting;

	/**
	 * Accepted values (or keys, for an unknown key).
	 *
	 * @var string[]
	 */
	private array $allowed;

	/**
	 * Constructor.
	 *
	 * @param string   $setting Setting key.
	 * @param string[] $allowed Accepted values.
	 */
	public function __construct( string $setting, array $allowed ) {
		parent::__construct( 'Invalid form setting: ' . $setting );
		$this->setting = $setting;
		$this->allowed = array_values( $allowed );
	}

	/**
	 * Setting key.
	 */
	public function setting(): string {
		return $this->setting;
	}

	/**
	 * Accepted values.
	 *
	 * @return string[]
	 */
	public function allowed(): array {
		return $this->allowed;
	}
}
