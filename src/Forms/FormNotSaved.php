<?php
/**
 * Database write failure for a form.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Forms;

defined( 'ABSPATH' ) || exit;

/**
 * Raised when a form row cannot be written. The message never includes the
 * database error text.
 */
final class FormNotSaved extends \RuntimeException {
}
