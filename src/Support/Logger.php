<?php
/**
 * Logger contract.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Debug log writer (NFR-12, SEC-06).
 *
 * Callers pass ids, counts, status codes and short messages only: never
 * tokens, request headers or submission field values.
 */
interface Logger {

	/**
	 * Writes one entry.
	 *
	 * @param string   $level   debug | info | warning | error.
	 * @param string   $context sync | api | admin, or another short lowercase name.
	 * @param string   $message Message without secrets or field values.
	 * @param int|null $formId  Related form, if any.
	 */
	public function log( string $level, string $context, string $message, ?int $formId = null ): void;
}
