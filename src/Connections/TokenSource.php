<?php
/**
 * The one way to obtain a plain Kobo token.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Connections;

defined( 'ABSPATH' ) || exit;

/**
 * Hands Kobo\Client the plain token for one request (SEC-02).
 *
 * Implemented by ConnectionRepository, which marks the connection
 * needs_reauth when its token no longer decrypts. Nothing else in the plugin
 * returns a plain token.
 */
interface TokenSource {

	/**
	 * Plain token for one Kobo request, discarded by the caller afterwards.
	 *
	 * @param Connection $connection Saved connection.
	 * @return string|null The token, or null when it no longer decrypts (the
	 *                     connection is then marked needs_reauth).
	 * @throws CipherUnavailable When encryption cannot run on this site at all.
	 */
	public function tokenForClient( Connection $connection ): ?string;
}
