<?php
/**
 * A Kobo asset that cannot be registered.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Forms;

defined( 'ABSPATH' ) || exit;

/**
 * Raised by FormImporter for assets that are not deployed surveys.
 */
final class FormNotImportable extends \RuntimeException {

	public const REASON_NOT_A_SURVEY = 'not_a_survey';
	public const REASON_NOT_DEPLOYED = 'not_deployed';

	/**
	 * One of the REASON_* constants.
	 *
	 * @var string
	 */
	private string $reason;

	/**
	 * Constructor.
	 *
	 * @param string $reason  One of the REASON_* constants.
	 * @param string $message Explanation.
	 */
	public function __construct( string $reason, string $message ) {
		parent::__construct( $message );
		$this->reason = $reason;
	}

	/**
	 * Why the asset cannot be registered.
	 */
	public function reason(): string {
		return $this->reason;
	}
}
