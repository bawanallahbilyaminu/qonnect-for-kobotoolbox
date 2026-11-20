<?php
/**
 * Encryption cannot run on this site.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Connections;

defined( 'ABSPATH' ) || exit;

/**
 * Raised when tokens can be neither encrypted nor decrypted: the sodium
 * functions are missing, or AUTH_KEY / SECURE_AUTH_SALT are not set to unique
 * values in wp-config.php.
 */
final class CipherUnavailable extends CipherException {
}
