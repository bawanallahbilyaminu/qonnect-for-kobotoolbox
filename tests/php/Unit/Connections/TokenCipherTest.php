<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Connections;

use Qonnect\Kobo\Tests\Unit\TestCase;
use Qonnect\Kobo\Connections\CipherException;
use Qonnect\Kobo\Connections\CipherUnavailable;
use Qonnect\Kobo\Connections\DecryptionFailed;
use Qonnect\Kobo\Connections\EmptyToken;
use Qonnect\Kobo\Connections\TokenCipher;

/**
 * TokenCipher: libsodium secretbox, failing closed (SEC-01, SEC-02).
 */
final class TokenCipherTest extends TestCase {

	private const AUTH_KEY = 'synthetic-auth-key-0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJ';
	private const SALT     = 'synthetic-secure-auth-salt-ZYXWVUTSRQPONMLKJIHGFEDCBA9876543210zyx';
	private const TOKEN    = 'synthetictoken0123456789abcdef0123456789';
	/**
	 * self::TOKEN encrypted with self::AUTH_KEY and self::SALT by the plugin
	 * before it used sodium's base64 functions: stored
	 * tokens of that time must still decrypt.
	 */
	private const STORED_BEFORE = 'v1:VpR8qT7sj1KJIJ9IQMELxWauLiZfbB8j86zZk2ae+hMwAh1ddxzor92Pr9LtuS7QJ+eDdegpZhyyeywGdOAWenDVym0YrjO4kEGuP8HOu7M=';

	private const DEDICATED = 'synthetic-dedicated-key-QWERTYUIOPasdfghjkl0987654321zxcvbnmMNBVCXZ';

	protected function setUp(): void {
		parent::setUp();
		if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
			self::markTestSkipped( 'sodium is not available in this PHP build.' );
		}
	}

	private static function cipher( string $authKey = self::AUTH_KEY, string $salt = self::SALT ): TokenCipher {
		return TokenCipher::fromSalts( $authKey, $salt );
	}

	/**
	 * Re-encodes a stored value after changing one byte of its binary payload.
	 */
	private static function flipByte( string $stored, int $offset ): string {
		$raw            = sodium_base642bin( substr( $stored, strlen( TokenCipher::VERSION_PREFIX ) ), SODIUM_BASE64_VARIANT_ORIGINAL );
		$raw[ $offset ] = chr( ord( $raw[ $offset ] ) ^ 0x01 );
		return TokenCipher::VERSION_PREFIX . sodium_bin2base64( $raw, SODIUM_BASE64_VARIANT_ORIGINAL );
	}

	public function test_sec01_round_trip(): void {
		$cipher = self::cipher();

		self::assertSame( self::TOKEN, $cipher->decrypt( $cipher->encrypt( self::TOKEN ) ) );
	}

	public function test_sec01_stored_value_is_versioned_and_never_contains_the_token(): void {
		$stored = self::cipher()->encrypt( self::TOKEN );

		self::assertStringStartsWith( 'v1:', $stored );
		self::assertStringNotContainsString( self::TOKEN, $stored );
		self::assertNotSame( '', sodium_base642bin( substr( $stored, 3 ), SODIUM_BASE64_VARIANT_ORIGINAL ) );
	}

	public function test_each_encryption_uses_a_fresh_nonce(): void {
		$cipher = self::cipher();

		self::assertNotSame( $cipher->encrypt( self::TOKEN ), $cipher->encrypt( self::TOKEN ) );
	}

	public function test_adr0003_key_and_layout(): void {
		$stored = self::cipher()->encrypt( self::TOKEN );
		$raw    = sodium_base642bin( substr( $stored, 3 ), SODIUM_BASE64_VARIANT_ORIGINAL );
		$key    = sodium_crypto_generichash( self::AUTH_KEY . self::SALT, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );

		$plain = sodium_crypto_secretbox_open(
			substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			$key
		);

		self::assertSame( self::TOKEN, $plain, 'base64(nonce || secretbox) under generichash(AUTH_KEY . SECURE_AUTH_SALT, "", 32)' );
	}

	public function test_multibyte_token_round_trips_byte_for_byte(): void {
		$cipher = self::cipher();
		$token  = "tök\u{00E9}n-\u{043A}\u{043B}\u{044E}\u{0447}-\u{1F511}-\u{4EE4}\u{724C}";

		$back = $cipher->decrypt( $cipher->encrypt( $token ) );

		self::assertSame( $token, $back );
		self::assertSame( strlen( $token ), strlen( $back ) );
	}

	/**
	 * @return array<string, array{0: callable(string): string}>
	 */
	public static function tamperings(): array {
		return [
			'flipped ciphertext byte' => [ static fn( string $s ): string => self::flipByte( $s, 30 ) ],
			'flipped MAC byte'        => [ static fn( string $s ): string => self::flipByte( $s, 24 ) ],
			'flipped nonce byte'      => [ static fn( string $s ): string => self::flipByte( $s, 0 ) ],
			'truncated'               => [ static fn( string $s ): string => substr( $s, 0, 20 ) ],
			'last byte dropped'       => [ static fn( string $s ): string => TokenCipher::VERSION_PREFIX . sodium_bin2base64( substr( sodium_base642bin( substr( $s, 3 ), SODIUM_BASE64_VARIANT_ORIGINAL ), 0, -1 ), SODIUM_BASE64_VARIANT_ORIGINAL ) ],
			'not base64'              => [ static fn(): string => 'v1:***not base64***' ],
			'unknown version'         => [ static fn( string $s ): string => 'v2:' . substr( $s, 3 ) ],
			'no version prefix'       => [ static fn( string $s ): string => substr( $s, 3 ) ],
			'plain token stored'      => [ static fn(): string => self::TOKEN ],
		];
	}

	/**
	 * @dataProvider tamperings
	 * @param callable(string): string $tamper
	 */
	public function test_tampered_value_fails_closed( callable $tamper ): void {
		$cipher = self::cipher();
		$stored = $tamper( $cipher->encrypt( self::TOKEN ) );

		$this->expectException( DecryptionFailed::class );
		$cipher->decrypt( $stored );
	}

	public function test_r12_wrong_key_fails_closed(): void {
		$stored = self::cipher()->encrypt( self::TOKEN );

		$this->expectException( DecryptionFailed::class );
		self::cipher( self::AUTH_KEY, self::SALT . '-rotated' )->decrypt( $stored );
	}

	public function test_empty_or_blank_token_is_never_encrypted(): void {
		foreach ( [ '', '   ', "\n\t" ] as $blank ) {
			try {
				self::cipher()->encrypt( $blank );
				self::fail( 'Expected EmptyToken for ' . json_encode( $blank ) );
			} catch ( EmptyToken $e ) {
				self::assertInstanceOf( CipherException::class, $e );
			}
		}
	}

	public function test_empty_stored_value_fails_closed(): void {
		$this->expectException( DecryptionFailed::class );
		self::cipher()->decrypt( '' );
	}

	public function test_never_returns_an_empty_token(): void {
		// A well-formed value whose plaintext is empty (not producible by encrypt()).
		$key    = sodium_crypto_generichash( self::AUTH_KEY . self::SALT, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
		$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$stored = 'v1:' . sodium_bin2base64( $nonce . sodium_crypto_secretbox( '', $nonce, $key ), SODIUM_BASE64_VARIANT_ORIGINAL );

		$this->expectException( DecryptionFailed::class );
		self::cipher()->decrypt( $stored );
	}

	public function test_missing_sodium_fails_closed_both_ways(): void {
		$stored   = self::cipher()->encrypt( self::TOKEN );
		$noSodium = TokenCipher::fromSalts( self::AUTH_KEY, self::SALT, false );

		foreach ( [ static fn() => $noSodium->encrypt( self::TOKEN ), static fn() => $noSodium->decrypt( $stored ) ] as $call ) {
			try {
				$call();
				self::fail( 'Expected CipherUnavailable.' );
			} catch ( CipherUnavailable $e ) {
				self::assertStringContainsString( 'sodium', $e->getMessage() );
			}
		}
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function unusableSalts(): array {
		return [
			'empty auth key'          => [ '', self::SALT ],
			'empty salt'              => [ self::AUTH_KEY, '' ],
			'blank salt'              => [ self::AUTH_KEY, '   ' ],
			'placeholder auth key'    => [ TokenCipher::PLACEHOLDER_SALT, self::SALT ],
			'placeholder secure salt' => [ self::AUTH_KEY, TokenCipher::PLACEHOLDER_SALT ],
		];
	}

	/**
	 * @dataProvider unusableSalts
	 */
	public function test_unconfigured_wordpress_keys_fail_closed( string $authKey, string $salt ): void {
		$cipher = self::cipher( $authKey, $salt );

		try {
			$cipher->encrypt( self::TOKEN );
			self::fail( 'Expected CipherUnavailable on encrypt.' );
		} catch ( CipherUnavailable $e ) {
			self::assertStringContainsString( 'wp-config.php', $e->getMessage() );
		}
		$this->expectException( CipherUnavailable::class );
		$cipher->decrypt( 'v1:AAAA' );
	}

	public function test_sec02_token_and_keys_never_appear_in_exception_messages(): void {
		$stored    = self::cipher()->encrypt( self::TOKEN );
		$scenarios = [
			'wrong key'     => static fn() => self::cipher( self::AUTH_KEY, 'other-' . self::SALT )->decrypt( $stored ),
			'tampered'      => static fn() => self::cipher()->decrypt( self::flipByte( $stored, 40 ) ),
			'plain stored'  => static fn() => self::cipher()->decrypt( self::TOKEN ),
			'no sodium enc' => static fn() => TokenCipher::fromSalts( self::AUTH_KEY, self::SALT, false )->encrypt( self::TOKEN ),
			'no sodium dec' => static fn() => TokenCipher::fromSalts( self::AUTH_KEY, self::SALT, false )->decrypt( $stored ),
			'no keys enc'   => static fn() => self::cipher( '', '' )->encrypt( self::TOKEN ),
			'placeholder'   => static fn() => self::cipher( TokenCipher::PLACEHOLDER_SALT, self::SALT )->encrypt( self::TOKEN ),
		];

		// Traces print at most 15 characters of each string argument, so look for
		// prefixes too. #[\SensitiveParameter] only takes effect on PHP 8.2+.
		$secrets = [ self::TOKEN, self::AUTH_KEY, self::SALT ];
		if ( PHP_VERSION_ID >= 80200 ) {
			$secrets = array_merge( $secrets, array_map( static fn( string $s ): string => substr( $s, 0, 15 ), $secrets ) );
		}

		foreach ( $scenarios as $name => $call ) {
			try {
				$call();
				self::fail( "Expected a CipherException for {$name}." );
			} catch ( CipherException $e ) {
				self::assertNull( $e->getPrevious(), "{$name}: no chained exception that could carry details" );
				self::assertStringNotContainsString( self::TOKEN, $e->getMessage() );
				$text = $e->getMessage() . "\n" . $e->getTraceAsString();
				foreach ( $secrets as $secret ) {
					self::assertStringNotContainsString( $secret, $text, "{$name}: secret leaked into an exception or its trace" );
				}
			}
		}
	}

	public function test_sec02_debug_output_hides_key_material(): void {
		$dump = print_r( self::cipher(), true ) . var_export( self::cipher()->__debugInfo(), true );

		self::assertStringNotContainsString( self::AUTH_KEY, $dump );
		self::assertStringNotContainsString( self::SALT, $dump );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_from_wordpress_uses_auth_key_and_secure_auth_salt(): void {
		define( 'AUTH_KEY', self::AUTH_KEY );
		define( 'SECURE_AUTH_SALT', self::SALT );

		$stored = TokenCipher::fromWordPress()->encrypt( self::TOKEN );

		self::assertSame( self::TOKEN, self::cipher()->decrypt( $stored ) );
	}

	public function test_from_wordpress_without_constants_fails_closed_on_use(): void {
		if ( defined( 'AUTH_KEY' ) || defined( 'SECURE_AUTH_SALT' ) || defined( TokenCipher::KEY_CONSTANT ) ) {
			self::markTestSkipped( 'WordPress key constants are defined in this process.' );
		}
		$cipher = TokenCipher::fromWordPress();

		self::assertFalse( $cipher->usesDedicatedKey() );
		$this->expectException( CipherUnavailable::class );
		$cipher->encrypt( self::TOKEN );
	}

	public function test_adr0003_dedicated_key_round_trips_and_uses_its_own_derivation(): void {
		$cipher = TokenCipher::fromKey( self::DEDICATED );
		$stored = $cipher->encrypt( self::TOKEN );
		$raw    = sodium_base642bin( substr( $stored, 3 ), SODIUM_BASE64_VARIANT_ORIGINAL );
		$key    = sodium_crypto_generichash( self::DEDICATED, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );

		self::assertTrue( $cipher->usesDedicatedKey() );
		self::assertSame( self::TOKEN, $cipher->decrypt( $stored ) );
		self::assertSame( self::TOKEN, sodium_crypto_secretbox_open( substr( $raw, 24 ), substr( $raw, 0, 24 ), $key ) );
	}

	public function test_r12_value_encrypted_with_salts_does_not_decrypt_under_the_dedicated_key(): void {
		$fromSalts = self::cipher()->encrypt( self::TOKEN );
		$fromKey   = TokenCipher::fromKey( self::DEDICATED )->encrypt( self::TOKEN );

		try {
			TokenCipher::fromKey( self::DEDICATED )->decrypt( $fromSalts );
			self::fail( 'A salt-encrypted value must not decrypt under QONNECT_ENCRYPTION_KEY.' );
		} catch ( DecryptionFailed $e ) {
			self::assertStringNotContainsString( self::DEDICATED, $e->getMessage() );
		}
		$this->expectException( DecryptionFailed::class );
		self::cipher()->decrypt( $fromKey );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function unusableDedicatedKeys(): array {
		return [
			'empty'       => [ '' ],
			'blank'       => [ "  \t" ],
			'placeholder' => [ TokenCipher::PLACEHOLDER_SALT ],
			'padded'      => [ ' ' . TokenCipher::PLACEHOLDER_SALT . ' ' ],
		];
	}

	/**
	 * @dataProvider unusableDedicatedKeys
	 */
	public function test_unusable_dedicated_key_is_refused( string $key ): void {
		$cipher = TokenCipher::fromKey( $key );

		try {
			$cipher->encrypt( self::TOKEN );
			self::fail( 'Expected CipherUnavailable.' );
		} catch ( CipherUnavailable $e ) {
			self::assertStringContainsString( 'QONNECT_ENCRYPTION_KEY', $e->getMessage() );
		}
		$this->expectException( CipherUnavailable::class );
		$cipher->decrypt( self::cipher()->encrypt( self::TOKEN ) );
	}

	public function test_dedicated_key_is_hidden_from_debug_output(): void {
		$dump = print_r( TokenCipher::fromKey( self::DEDICATED ), true );

		self::assertStringNotContainsString( self::DEDICATED, $dump );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_adr0003_constant_takes_precedence_over_salts(): void {
		define( 'AUTH_KEY', self::AUTH_KEY );
		define( 'SECURE_AUTH_SALT', self::SALT );
		define( 'QONNECT_ENCRYPTION_KEY', self::DEDICATED );

		$cipher = TokenCipher::fromWordPress();
		$stored = $cipher->encrypt( self::TOKEN );

		self::assertTrue( $cipher->usesDedicatedKey() );
		self::assertSame( self::TOKEN, TokenCipher::fromKey( self::DEDICATED )->decrypt( $stored ) );
		$this->expectException( DecryptionFailed::class );
		self::cipher()->decrypt( $stored );
	}

	/**
	 * Defined but empty means "not set": the salts are used.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_empty_constant_falls_back_to_salts(): void {
		define( 'AUTH_KEY', self::AUTH_KEY );
		define( 'SECURE_AUTH_SALT', self::SALT );
		define( 'QONNECT_ENCRYPTION_KEY', '' );

		$cipher = TokenCipher::fromWordPress();

		self::assertFalse( $cipher->usesDedicatedKey() );
		self::assertSame( self::TOKEN, self::cipher()->decrypt( $cipher->encrypt( self::TOKEN ) ) );
	}

	/**
	 * A placeholder constant is refused, never silently replaced by the salts.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_placeholder_constant_fails_closed_without_falling_back(): void {
		define( 'AUTH_KEY', self::AUTH_KEY );
		define( 'SECURE_AUTH_SALT', self::SALT );
		define( 'QONNECT_ENCRYPTION_KEY', TokenCipher::PLACEHOLDER_SALT );

		$cipher = TokenCipher::fromWordPress();

		self::assertTrue( $cipher->usesDedicatedKey() );
		$this->expectException( CipherUnavailable::class );
		$cipher->encrypt( self::TOKEN );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_non_scalar_constant_fails_closed(): void {
		define( 'AUTH_KEY', self::AUTH_KEY );
		define( 'SECURE_AUTH_SALT', self::SALT );
		define( 'QONNECT_ENCRYPTION_KEY', [ 'not', 'a', 'key' ] );

		$this->expectException( CipherUnavailable::class );
		TokenCipher::fromWordPress()->encrypt( self::TOKEN );
	}

	public function test_sec01_a_token_stored_before_the_sodium_base64_functions_still_decrypts(): void {
		self::assertSame( self::TOKEN, self::cipher()->decrypt( self::STORED_BEFORE ) );
		// The new encoding is the same alphabet with padding.
		self::assertMatchesRegularExpression( '#^v1:[A-Za-z0-9+/]+={0,2}$#', self::cipher()->encrypt( self::TOKEN ) );
	}

	public function test_a_value_that_is_not_base64_is_damaged(): void {
		$this->expectException( DecryptionFailed::class );
		self::cipher()->decrypt( TokenCipher::VERSION_PREFIX . 'not base64 at all!' );
	}
}
