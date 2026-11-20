<?php
/**
 * Whether visitors can submit a form inside the embed.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Forms;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Kobo\Dto\Account;
use Qonnect\Kobo\Kobo\Dto\Asset;

/**
 * The FR-25 login-warning rule:
 *
 *   form grants add_submissions to AnonymousUser  -> no warning
 *   account require_auth is false                  -> no warning
 *   require_auth true and no anonymous grant       -> "login_required"
 *   either fact unknown and no anonymous grant     -> "login_possible"
 *
 * The per-form grant overrides the account setting, so require_auth alone
 * is never enough to warn.
 */
final class EmbedAccess {

	public const WARNING_NONE     = 'none';
	public const WARNING_REQUIRED = 'login_required';
	public const WARNING_POSSIBLE = 'login_possible';

	/**
	 * Account-level extra_details.require_auth; null when unknown.
	 *
	 * @var bool|null
	 */
	private ?bool $accountRequiresLogin;

	/**
	 * Whether the form grants add_submissions to AnonymousUser; null when unknown.
	 *
	 * @var bool|null
	 */
	private ?bool $anonymousSubmissions;

	/**
	 * Constructor.
	 *
	 * @param bool|null $accountRequiresLogin require_auth from /me/.
	 * @param bool|null $anonymousSubmissions Anonymous add_submissions on the asset.
	 */
	public function __construct( ?bool $accountRequiresLogin, ?bool $anonymousSubmissions ) {
		$this->accountRequiresLogin = $accountRequiresLogin;
		$this->anonymousSubmissions = $anonymousSubmissions;
	}

	/**
	 * From the account and the asset detail.
	 *
	 * @param Account $account /me/.
	 * @param Asset   $asset   Asset detail.
	 */
	public static function fromKobo( Account $account, Asset $asset ): self {
		return new self( $account->requireAuth(), $asset->allowsAnonymousSubmissions() );
	}

	/**
	 * Whether the form accepts submissions without a Kobo login; null when unknown.
	 */
	public function anonymousSubmissions(): ?bool {
		return $this->anonymousSubmissions;
	}

	/**
	 * Whether the account requires login for forms; null when unknown.
	 */
	public function accountRequiresLogin(): ?bool {
		return $this->accountRequiresLogin;
	}

	/**
	 * One of the WARNING_* constants.
	 */
	public function loginWarning(): string {
		if ( true === $this->anonymousSubmissions || false === $this->accountRequiresLogin ) {
			return self::WARNING_NONE;
		}
		if ( true === $this->accountRequiresLogin && false === $this->anonymousSubmissions ) {
			return self::WARNING_REQUIRED;
		}
		return self::WARNING_POSSIBLE;
	}

	/**
	 * Stored and REST shape.
	 *
	 * @return array{anonymous_submissions: bool|null, account_requires_login: bool|null, login_warning: string}
	 */
	public function toArray(): array {
		return [
			'anonymous_submissions'  => $this->anonymousSubmissions,
			'account_requires_login' => $this->accountRequiresLogin,
			'login_warning'          => $this->loginWarning(),
		];
	}

	/**
	 * From toArray() output.
	 *
	 * @param array<mixed> $data Stored data.
	 */
	public static function fromArray( array $data ): self {
		return new self(
			isset( $data['account_requires_login'] ) && is_bool( $data['account_requires_login'] ) ? $data['account_requires_login'] : null,
			isset( $data['anonymous_submissions'] ) && is_bool( $data['anonymous_submissions'] ) ? $data['anonymous_submissions'] : null
		);
	}
}
