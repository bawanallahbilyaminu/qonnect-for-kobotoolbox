<?php
/**
 * Per-field sharing policy.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Forms;

defined( 'ABSPATH' ) || exit;

/**
 * One row of qonnect_field_policies (FR-12, FR-13). Default deny: a field
 * with no row is Blocked. An orphaned row (its field left the form at a
 * re-import) is kept for reference but never counts as shared, even if the
 * field comes back, until an administrator saves it again.
 */
final class FieldPolicy {

	public const BLOCKED = 'blocked';
	public const ALLOWED = 'allowed';

	/**
	 * Field path.
	 *
	 * @var string
	 */
	private string $path;

	/**
	 * Stored policy (BLOCKED or ALLOWED).
	 *
	 * @var string
	 */
	private string $policy;

	/**
	 * When the field disappeared from the form (UTC), or null.
	 *
	 * @var string|null
	 */
	private ?string $orphanedAt;

	/**
	 * Last change (UTC), or null.
	 *
	 * @var string|null
	 */
	private ?string $updatedAt;

	/**
	 * Constructor.
	 *
	 * @param string      $path       Field path.
	 * @param string      $policy     Stored policy.
	 * @param string|null $orphanedAt Orphaned time.
	 * @param string|null $updatedAt  Update time.
	 */
	public function __construct( string $path, string $policy, ?string $orphanedAt = null, ?string $updatedAt = null ) {
		$this->path       = $path;
		$this->policy     = $policy;
		$this->orphanedAt = $orphanedAt;
		$this->updatedAt  = $updatedAt;
	}

	/**
	 * Field path.
	 */
	public function path(): string {
		return $this->path;
	}

	/**
	 * Stored policy.
	 */
	public function policy(): string {
		return $this->policy;
	}

	/**
	 * Whether the field left the form at a re-import.
	 */
	public function isOrphaned(): bool {
		return null !== $this->orphanedAt;
	}

	/**
	 * When the field left the form (UTC "Y-m-d H:i:s").
	 */
	public function orphanedAt(): ?string {
		return $this->orphanedAt;
	}

	/**
	 * Last change (UTC "Y-m-d H:i:s").
	 */
	public function updatedAt(): ?string {
		return $this->updatedAt;
	}

	/**
	 * The policy that applies: orphaned rows are always Blocked.
	 */
	public function effective(): string {
		return $this->isOrphaned() ? self::BLOCKED : $this->policy;
	}

	/**
	 * Whether the field's values may be stored and shown.
	 */
	public function isShared(): bool {
		return self::BLOCKED !== $this->effective();
	}
}
