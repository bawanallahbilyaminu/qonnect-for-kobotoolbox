<?php
/**
 * Refusal to encrypt an empty token.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Connections;

defined( 'ABSPATH' ) || exit;

/**
 * Raised when asked to encrypt an empty or whitespace-only token. Kobo answers
 * some requests without a token with HTTP 200 and no data, so an
 * empty token must never be stored.
 */
final class EmptyToken extends CipherException {
}
