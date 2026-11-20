<?php
/**
 * A submission write failed.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown when qonnect_submissions or qonnect_submission_values cannot be
 * written. The message never contains answers.
 */
final class SubmissionNotSaved extends \RuntimeException {
}
