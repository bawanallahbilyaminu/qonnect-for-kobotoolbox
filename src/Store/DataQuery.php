<?php
/**
 * A validated query on a form's stored submissions.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Built by the REST layer only after every path in it was checked against
 * the form's current allowlist (SEC-04): sort and filter paths are shared
 * fields, so the SQL never touches a field that is not shared.
 */
final class DataQuery {

	public const SORT_TIME = '_submission_time';

	/**
	 * Page number, from 1.
	 *
	 * @var int
	 */
	public int $page = 1;

	/**
	 * Rows per page.
	 *
	 * @var int
	 */
	public int $perPage = 25;

	/**
	 * Text to find in the shared answers, or null.
	 *
	 * @var string|null
	 */
	public ?string $search = null;

	/**
	 * SORT_TIME or a shared field path outside repeats.
	 *
	 * @var string
	 */
	public string $sortPath = self::SORT_TIME;

	/**
	 * Whether the sort field is numeric (integer, decimal).
	 *
	 * @var bool
	 */
	public bool $sortNumeric = false;

	/**
	 * Sort direction: 'asc' or 'desc'.
	 *
	 * @var string
	 */
	public string $sortDir = 'desc';

	/**
	 * Equality filters on shared indexed fields: path => value.
	 *
	 * @var array<string, string>
	 */
	public array $filters = [];

	/**
	 * Earliest _submission_time (DATETIME, UTC), or null.
	 *
	 * @var string|null
	 */
	public ?string $from = null;

	/**
	 * Latest _submission_time (DATETIME, UTC), or null.
	 *
	 * @var string|null
	 */
	public ?string $to = null;
}
