<?php
/**
 * Database write failure for a connection.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Connections;

defined( 'ABSPATH' ) || exit;

/**
 * Raised when a connection row cannot be written. The message never includes
 * the database error text, which can echo column values.
 */
final class ConnectionNotSaved extends \RuntimeException {
}
