<?php
/**
 * Page of submissions.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Kobo\Dto;

defined( 'ABSPATH' ) || exit;

/**
 * One page from the data endpoint.
 */
final class Page {

	/**
	 * Total records matching the query.
	 *
	 * @var int
	 */
	private int $count;

	/**
	 * Records on this page.
	 *
	 * @var Submission[]
	 */
	private array $results;

	/**
	 * Offset of this page.
	 *
	 * @var int
	 */
	private int $start;

	/**
	 * Whether Kobo reported a next page.
	 *
	 * @var bool
	 */
	private bool $hasNext;

	/**
	 * Constructor.
	 *
	 * @param int          $count   Total matching records.
	 * @param Submission[] $results Records.
	 * @param int          $start   Offset.
	 * @param bool         $hasNext Whether a next page exists.
	 */
	public function __construct( int $count, array $results, int $start, bool $hasNext ) {
		$this->count   = $count;
		$this->results = $results;
		$this->start   = $start;
		$this->hasNext = $hasNext;
	}

	/**
	 * Total matching records.
	 */
	public function count(): int {
		return $this->count;
	}

	/**
	 * Records on this page.
	 *
	 * @return Submission[]
	 */
	public function results(): array {
		return $this->results;
	}

	/**
	 * Offset of this page.
	 */
	public function start(): int {
		return $this->start;
	}

	/**
	 * Offset of the next page.
	 */
	public function nextStart(): int {
		return $this->start + count( $this->results );
	}

	/**
	 * Whether another page follows.
	 */
	public function hasNext(): bool {
		return $this->hasNext && [] !== $this->results;
	}
}
