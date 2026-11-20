<?php
/**
 * Base class for token encryption errors.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Connections;

defined( 'ABSPATH' ) || exit;

/**
 * Every failure of TokenCipher extends this, so callers can fail closed with
 * one catch. Messages never contain the token or key material (SEC-02).
 */
abstract class CipherException extends \RuntimeException {
}
