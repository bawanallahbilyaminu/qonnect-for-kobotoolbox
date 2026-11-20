<?php
/**
 * A token the administrator has just entered.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Connections;

defined( 'ABSPATH' ) || exit;

/**
 * Lets Kobo\Client check a token before it is saved (FR-02). Lives only for
 * the REST request that received the token; never stored or logged.
 */
final class EnteredTokenSource implements TokenSource {

	/**
	 * Plain token.
	 *
	 * @var string
	 */
	private string $token;

	/**
	 * Constructor.
	 *
	 * @param string $token Plain token from the request.
	 */
	public function __construct( #[\SensitiveParameter] string $token ) {
		$this->token = $token;
	}

	/**
	 * The entered token.
	 *
	 * @param Connection $connection Unsaved connection (unused).
	 */
	public function tokenForClient( Connection $connection ): string {
		return $this->token;
	}

	/**
	 * Keeps the token out of var_dump() and print_r().
	 *
	 * @return array<string, string>
	 */
	public function __debugInfo(): array {
		return [ 'token' => '[redacted]' ];
	}
}
