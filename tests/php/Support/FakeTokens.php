<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Support;

use Qonnect\Kobo\Connections\Connection;
use Qonnect\Kobo\Connections\TokenSource;

/**
 * "Decrypts" by stripping a `cipher:` prefix, so tests can tell ciphertext from
 * plaintext. Returns null for anything else, as the repository does for a
 * token that no longer decrypts. Counts calls to prove decryption happens per
 * request.
 */
final class FakeTokens implements TokenSource {

	public int $calls = 0;

	public function tokenForClient( Connection $connection ): ?string {
		++$this->calls;
		$cipher = $connection->tokenCipher();
		return str_starts_with( $cipher, 'cipher:' ) ? substr( $cipher, 7 ) : null;
	}

	public static function encrypt( string $token ): string {
		return 'cipher:' . $token;
	}
}
