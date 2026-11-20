<?php
/**
 * Kobo token encryption (SEC-01).
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Connections;

defined( 'ABSPATH' ) || exit;

/**
 * Encrypts API tokens with libsodium secretbox (XSalsa20-Poly1305).
 *
 * - Key: sodium_crypto_generichash( QONNECT_ENCRYPTION_KEY, '', 32 )
 *   when that optional wp-config.php constant is set and non-empty, otherwise
 *   sodium_crypto_generichash( AUTH_KEY . SECURE_AUTH_SALT, '', 32 ). It is
 *   derived for each call and wiped afterwards where the platform allows.
 * - Stored value: "v1:" . base64( nonce(24) . ciphertext ). The format
 *   prefix names how the value was encrypted.
 * - Fails closed: every failure raises a CipherException subclass. It never
 *   returns an empty string and never puts the token or key in a message.
 *   Secret parameters carry #[\SensitiveParameter], so PHP 8.2+ redacts them
 *   from stack traces (PHP 8.0/8.1 ignore the attribute).
 *
 * WordPress loads its sodium_compat polyfill when the PHP extension is
 * missing (wp-includes/compat.php), so the functions exist on every
 * supported site; the availability check guards use outside WordPress.
 */
final class TokenCipher {

	/**
	 * Prefix of values written in the current cipher format.
	 */
	public const VERSION_PREFIX = 'v1:';

	/**
	 * Optional wp-config.php constant holding a dedicated encryption key.
	 */
	public const KEY_CONSTANT = 'QONNECT_ENCRYPTION_KEY';

	/**
	 * The placeholder WordPress ships in wp-config-sample.php.
	 */
	public const PLACEHOLDER_SALT = 'put your unique phrase here';

	/**
	 * Secretbox sizes (fixed by the algorithm; mirrors the SODIUM_* constants,
	 * which may be undefined when sodium is missing).
	 */
	private const KEY_BYTES   = 32;
	private const NONCE_BYTES = 24;
	private const MAC_BYTES   = 16;

	/**
	 * Secrets the key is derived from, each checked, then concatenated.
	 *
	 * @var string[]
	 */
	private array $keyParts;

	/**
	 * Whether the key comes from QONNECT_ENCRYPTION_KEY.
	 *
	 * @var bool
	 */
	private bool $dedicatedKey;

	/**
	 * Whether the sodium functions can be called.
	 *
	 * @var bool
	 */
	private bool $sodiumAvailable;

	/**
	 * Use the named constructors. Never throws: problems surface on
	 * encrypt()/decrypt(), so callers can treat them as an unreadable token.
	 *
	 * @param string[]  $keyParts        Secrets to derive the key from.
	 * @param bool      $dedicatedKey    Whether this is QONNECT_ENCRYPTION_KEY.
	 * @param bool|null $sodiumAvailable Override for tests; detected when null.
	 */
	private function __construct( #[\SensitiveParameter] array $keyParts, bool $dedicatedKey, ?bool $sodiumAvailable ) {
		$this->keyParts        = $keyParts;
		$this->dedicatedKey    = $dedicatedKey;
		$this->sodiumAvailable = $sodiumAvailable ?? self::detectSodium();
	}

	/**
	 * Cipher keyed from AUTH_KEY and SECURE_AUTH_SALT values.
	 *
	 * @param string    $authKey         AUTH_KEY.
	 * @param string    $secureAuthSalt  SECURE_AUTH_SALT.
	 * @param bool|null $sodiumAvailable Override for tests; detected when null.
	 */
	public static function fromSalts( #[\SensitiveParameter] string $authKey, #[\SensitiveParameter] string $secureAuthSalt, ?bool $sodiumAvailable = null ): self {
		return new self( [ $authKey, $secureAuthSalt ], false, $sodiumAvailable );
	}

	/**
	 * Cipher keyed from a dedicated QONNECT_ENCRYPTION_KEY value.
	 *
	 * @param string    $key             QONNECT_ENCRYPTION_KEY.
	 * @param bool|null $sodiumAvailable Override for tests; detected when null.
	 */
	public static function fromKey( #[\SensitiveParameter] string $key, ?bool $sodiumAvailable = null ): self {
		return new self( [ $key ], true, $sodiumAvailable );
	}

	/**
	 * Cipher keyed from this site's wp-config.php: QONNECT_ENCRYPTION_KEY when
	 * it is defined and non-empty, otherwise AUTH_KEY and SECURE_AUTH_SALT.
	 */
	public static function fromWordPress(): self {
		if ( defined( self::KEY_CONSTANT ) ) {
			$value = constant( self::KEY_CONSTANT );
			if ( ! is_scalar( $value ) ) {
				// Defined but unusable (an array, say): fail closed, never fall back.
				return self::fromKey( '' );
			}
			if ( '' !== trim( (string) $value ) ) {
				return self::fromKey( (string) $value );
			}
		}
		return self::fromSalts(
			defined( 'AUTH_KEY' ) ? (string) constant( 'AUTH_KEY' ) : '',
			defined( 'SECURE_AUTH_SALT' ) ? (string) constant( 'SECURE_AUTH_SALT' ) : ''
		);
	}

	/**
	 * Whether the key comes from QONNECT_ENCRYPTION_KEY (for the Status page).
	 */
	public function usesDedicatedKey(): bool {
		return $this->dedicatedKey;
	}

	/**
	 * Encrypts a token for storage.
	 *
	 * @param string $token Plain API token.
	 * @return string Versioned ciphertext, safe to store in the database.
	 * @throws EmptyToken        When the token is empty or whitespace.
	 * @throws CipherUnavailable When sodium or the configured key is unusable.
	 */
	public function encrypt( #[\SensitiveParameter] string $token ): string {
		if ( '' === trim( $token ) ) {
			throw new EmptyToken( 'An empty token cannot be stored.' );
		}
		$key = $this->key();
		try {
			$nonce = random_bytes( self::NONCE_BYTES );
			$box   = sodium_crypto_secretbox( $token, $nonce, $key );
		} catch ( \Exception $e ) {
			throw new CipherUnavailable( 'The token could not be encrypted.' );
		} finally {
			self::wipe( $key );
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary ciphertext to a text column, not obfuscation.
		return self::VERSION_PREFIX . base64_encode( $nonce . $box );
	}

	/**
	 * Decrypts a stored token.
	 *
	 * @param string $cipher Value from encrypt().
	 * @return string Plain API token, never empty.
	 * @throws DecryptionFailed  When the value is missing, damaged, in an unknown format or was encrypted with another key.
	 * @throws CipherUnavailable When sodium or the configured key is unusable.
	 */
	public function decrypt( #[\SensitiveParameter] string $cipher ): string {
		$key = $this->key();
		try {
			if ( '' === $cipher ) {
				throw new DecryptionFailed( 'No token is stored.' );
			}
			if ( 0 !== strpos( $cipher, self::VERSION_PREFIX ) ) {
				throw new DecryptionFailed( 'The stored token is in an unknown format.' );
			}
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- reading our own stored ciphertext.
			$raw = base64_decode( substr( $cipher, strlen( self::VERSION_PREFIX ) ), true );
			if ( false === $raw || strlen( $raw ) <= self::NONCE_BYTES + self::MAC_BYTES ) {
				throw new DecryptionFailed( 'The stored token is damaged.' );
			}
			try {
				$plain = sodium_crypto_secretbox_open( substr( $raw, self::NONCE_BYTES ), substr( $raw, 0, self::NONCE_BYTES ), $key );
			} catch ( \Exception $e ) {
				$plain = false;
			}
		} finally {
			self::wipe( $key );
		}
		if ( ! is_string( $plain ) || '' === $plain ) {
			throw new DecryptionFailed( 'The stored token could not be decrypted. It may be damaged, or the encryption key in wp-config.php changed.' );
		}
		return $plain;
	}

	/**
	 * Hides key material from var_dump() and print_r().
	 *
	 * @return array<string, mixed>
	 */
	public function __debugInfo(): array {
		return [
			'keyParts'     => '[redacted]',
			'dedicatedKey' => $this->dedicatedKey,
		];
	}

	/**
	 * Derives the secretbox key, failing closed.
	 *
	 * @throws CipherUnavailable When sodium or the configured key is unusable.
	 */
	private function key(): string {
		if ( ! $this->sodiumAvailable ) {
			throw new CipherUnavailable( 'Token encryption needs the PHP sodium functions, which are not available.' );
		}
		foreach ( $this->keyParts as $part ) {
			if ( '' === trim( $part ) || self::PLACEHOLDER_SALT === trim( $part ) ) {
				throw new CipherUnavailable(
					$this->dedicatedKey
						? 'QONNECT_ENCRYPTION_KEY must be set to a unique value in wp-config.php.'
						: 'AUTH_KEY and SECURE_AUTH_SALT must be set to unique values in wp-config.php.'
				);
			}
		}
		try {
			return sodium_crypto_generichash( implode( '', $this->keyParts ), '', self::KEY_BYTES );
		} catch ( \Exception $e ) {
			throw new CipherUnavailable( 'The encryption key could not be derived.' );
		}
	}

	/**
	 * Whether the secretbox functions exist (extension or sodium_compat).
	 */
	private static function detectSodium(): bool {
		return function_exists( 'sodium_crypto_secretbox' )
			&& function_exists( 'sodium_crypto_secretbox_open' )
			&& function_exists( 'sodium_crypto_generichash' );
	}

	/**
	 * Overwrites a secret in memory when the platform supports it.
	 *
	 * @param string|null $secret Secret, passed by reference; sodium_memzero() leaves it null.
	 */
	private static function wipe( #[\SensitiveParameter] ?string &$secret ): void {
		if ( ! function_exists( 'sodium_memzero' ) ) {
			return;
		}
		try {
			sodium_memzero( $secret );
		} catch ( \Exception $e ) {
			// sodium_compat cannot wipe memory and says so; the value is simply dropped.
			unset( $e );
		}
	}
}
