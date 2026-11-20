<?php
/**
 * Decryption failure.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Connections;

defined( 'ABSPATH' ) || exit;

/**
 * Raised when a stored token cannot be decrypted: the value is missing,
 * damaged or in an unknown format, or the key changed because WordPress salts
 * were rotated. The admin must re-enter the token.
 */
final class DecryptionFailed extends CipherException {
}
