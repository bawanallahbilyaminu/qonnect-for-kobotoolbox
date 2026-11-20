<?php
/**
 * Kobo account from /me/.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Kobo\Dto;

defined( 'ABSPATH' ) || exit;

/**
 * The parts of GET /me/ the plugin uses (FR-02, FR-25). Profile fields such
 * as the email address are not kept.
 */
final class Account {

	/**
	 * Username.
	 *
	 * @var string
	 */
	private string $username;

	/**
	 * extra_details.require_auth: whether the account requires login to open
	 * and submit forms. Null when /me/ did not say.
	 *
	 * @var bool|null
	 */
	private ?bool $requireAuth;

	/**
	 * Constructor.
	 *
	 * @param string    $username    Username.
	 * @param bool|null $requireAuth extra_details.require_auth.
	 */
	public function __construct( string $username, ?bool $requireAuth ) {
		$this->username    = $username;
		$this->requireAuth = $requireAuth;
	}

	/**
	 * Username.
	 */
	public function username(): string {
		return $this->username;
	}

	/**
	 * Whether the account requires login for forms; null when unknown.
	 */
	public function requireAuth(): ?bool {
		return $this->requireAuth;
	}
}
