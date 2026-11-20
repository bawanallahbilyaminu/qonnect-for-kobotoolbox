<?php
/**
 * Connection entity.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Connections;

defined( 'ABSPATH' ) || exit;

/**
 * A Kobo server plus an encrypted API token (row of qonnect_connections).
 *
 * Holds only TokenCipher output. The plain token is available solely through
 * TokenSource::tokenForClient(), which Kobo\Client calls per request
 * (SEC-02).
 */
final class Connection {

	/**
	 * The token decrypts and the connection can be used.
	 */
	public const STATUS_ACTIVE = 'active';

	/**
	 * The stored token no longer decrypts (WordPress salts or
	 * QONNECT_ENCRYPTION_KEY changed); the admin must re-enter it.
	 */
	public const STATUS_NEEDS_REAUTH = 'needs_reauth';

	/**
	 * Row id, null before saving.
	 *
	 * @var int|null
	 */
	private ?int $id;

	/**
	 * Display name.
	 *
	 * @var string
	 */
	private string $name;

	/**
	 * Kobo server base URL, e.g. https://kf.kobotoolbox.org.
	 *
	 * @var string
	 */
	private string $serverUrl;

	/**
	 * Encrypted token (TokenCipher output).
	 *
	 * @var string
	 */
	private string $tokenCipher;

	/**
	 * Kobo username confirmed by validation.
	 *
	 * @var string|null
	 */
	private ?string $koboUsername;

	/**
	 * One of the STATUS_* constants.
	 *
	 * @var string
	 */
	private string $status;

	/**
	 * Creation time, UTC "Y-m-d H:i:s"; null before saving.
	 *
	 * @var string|null
	 */
	private ?string $createdAt;

	/**
	 * Last update time, UTC "Y-m-d H:i:s"; null before saving.
	 *
	 * @var string|null
	 */
	private ?string $updatedAt;

	/**
	 * When Kobo last confirmed the token (UTC), or null.
	 *
	 * @var string|null
	 */
	private ?string $verifiedAt;

	/**
	 * Constructor.
	 *
	 * @param int|null    $id           Row id.
	 * @param string      $name         Display name.
	 * @param string      $serverUrl    Kobo server base URL.
	 * @param string      $tokenCipher  Encrypted token.
	 * @param string|null $koboUsername Confirmed username.
	 * @param string      $status       One of the STATUS_* constants.
	 * @param string|null $createdAt    Creation time (UTC).
	 * @param string|null $updatedAt    Last update time (UTC).
	 * @param string|null $verifiedAt   Last successful /me/ check (UTC).
	 */
	public function __construct( ?int $id, string $name, string $serverUrl, string $tokenCipher, ?string $koboUsername = null, string $status = self::STATUS_ACTIVE, ?string $createdAt = null, ?string $updatedAt = null, ?string $verifiedAt = null ) {
		$this->id           = $id;
		$this->name         = $name;
		$this->serverUrl    = $serverUrl;
		$this->tokenCipher  = $tokenCipher;
		$this->koboUsername = $koboUsername;
		$this->status       = $status;
		$this->createdAt    = $createdAt;
		$this->updatedAt    = $updatedAt;
		$this->verifiedAt   = $verifiedAt;
	}

	/**
	 * Row id.
	 */
	public function id(): ?int {
		return $this->id;
	}

	/**
	 * Display name.
	 */
	public function name(): string {
		return $this->name;
	}

	/**
	 * Server base URL.
	 */
	public function serverUrl(): string {
		return $this->serverUrl;
	}

	/**
	 * Encrypted token. Only a TokenSource should read this.
	 *
	 * @internal
	 */
	public function tokenCipher(): string {
		return $this->tokenCipher;
	}

	/**
	 * Confirmed Kobo username.
	 */
	public function koboUsername(): ?string {
		return $this->koboUsername;
	}

	/**
	 * Status (STATUS_* constant).
	 */
	public function status(): string {
		return $this->status;
	}

	/**
	 * Creation time, UTC "Y-m-d H:i:s".
	 */
	public function createdAt(): ?string {
		return $this->createdAt;
	}

	/**
	 * Last update time, UTC "Y-m-d H:i:s".
	 */
	public function updatedAt(): ?string {
		return $this->updatedAt;
	}

	/**
	 * When Kobo last confirmed the token (UTC "Y-m-d H:i:s").
	 */
	public function verifiedAt(): ?string {
		return $this->verifiedAt;
	}

	/**
	 * Whether the admin must re-enter the token.
	 */
	public function needsReauth(): bool {
		return self::STATUS_NEEDS_REAUTH === $this->status;
	}

	/**
	 * Keeps the ciphertext out of var_dump/print_r output.
	 *
	 * @return array<string, mixed>
	 */
	public function __debugInfo(): array {
		return [
			'id'           => $this->id,
			'name'         => $this->name,
			'serverUrl'    => $this->serverUrl,
			'tokenCipher'  => '[redacted]',
			'koboUsername' => $this->koboUsername,
			'status'       => $this->status,
			'createdAt'    => $this->createdAt,
			'updatedAt'    => $this->updatedAt,
			'verifiedAt'   => $this->verifiedAt,
		];
	}
}
