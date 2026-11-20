<?php
/**
 * Refused field policy change.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Forms;

defined( 'ABSPATH' ) || exit;

/**
 * Raised by FieldPolicies::save() before anything is written. reason() is one
 * of the REASON_* constants; paths() lists the offending field paths.
 */
final class PolicyRejected extends \RuntimeException {

	public const REASON_EMPTY                 = 'empty';
	public const REASON_UNKNOWN_FIELD         = 'unknown_field';
	public const REASON_INVALID_POLICY        = 'invalid_policy';
	public const REASON_SENSITIVE_UNCONFIRMED = 'sensitive_unconfirmed';

	/**
	 * One of the REASON_* constants.
	 *
	 * @var string
	 */
	private string $reason;

	/**
	 * Offending paths.
	 *
	 * @var string[]
	 */
	private array $paths;

	/**
	 * Constructor.
	 *
	 * @param string   $reason One of the REASON_* constants.
	 * @param string[] $paths  Offending paths.
	 */
	public function __construct( string $reason, array $paths = [] ) {
		parent::__construct( 'Field policies rejected: ' . $reason );
		$this->reason = $reason;
		$this->paths  = array_values( $paths );
	}

	/**
	 * Why the change was refused.
	 */
	public function reason(): string {
		return $this->reason;
	}

	/**
	 * Offending paths.
	 *
	 * @return string[]
	 */
	public function paths(): array {
		return $this->paths;
	}
}
