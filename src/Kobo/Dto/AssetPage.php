<?php
/**
 * One page of the Kobo asset list.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Kobo\Dto;

defined( 'ABSPATH' ) || exit;

/**
 * Assets from one GET /api/v2/assets/ request plus Kobo's total count.
 */
final class AssetPage {

	/**
	 * Total matching assets across all pages.
	 *
	 * @var int
	 */
	private int $count;

	/**
	 * Assets on this page.
	 *
	 * @var Asset[]
	 */
	private array $assets;

	/**
	 * Constructor.
	 *
	 * @param int     $count  Total.
	 * @param Asset[] $assets Page items.
	 */
	public function __construct( int $count, array $assets ) {
		$this->count  = $count;
		$this->assets = $assets;
	}

	/**
	 * Total matching assets.
	 */
	public function count(): int {
		return $this->count;
	}

	/**
	 * Assets on this page.
	 *
	 * @return Asset[]
	 */
	public function assets(): array {
		return $this->assets;
	}
}
