<?php
/**
 * Outcome of a form import.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Forms;

defined( 'ABSPATH' ) || exit;

/**
 * The saved form, whether it was new, what changed since the previous
 * snapshot, and what that did to the field policies.
 */
final class ImportResult {

	/**
	 * Saved form.
	 *
	 * @var Form
	 */
	private Form $form;

	/**
	 * Whether the form was registered by this import.
	 *
	 * @var bool
	 */
	private bool $created;

	/**
	 * Changes against the previous snapshot (everything is "added" on a first import).
	 *
	 * @var SchemaDiff
	 */
	private SchemaDiff $diff;

	/**
	 * Policies newly marked orphaned.
	 *
	 * @var string[]
	 */
	private array $orphaned;

	/**
	 * Shared fields set back to Blocked because they gained a privacy warning.
	 *
	 * @var string[]
	 */
	private array $reblocked;

	/**
	 * Constructor.
	 *
	 * @param Form       $form      Saved form.
	 * @param bool       $created   Whether it was new.
	 * @param SchemaDiff $diff      Changes.
	 * @param string[]   $orphaned  Paths newly orphaned.
	 * @param string[]   $reblocked Paths set back to Blocked.
	 */
	public function __construct( Form $form, bool $created, SchemaDiff $diff, array $orphaned = [], array $reblocked = [] ) {
		$this->form      = $form;
		$this->created   = $created;
		$this->diff      = $diff;
		$this->orphaned  = $orphaned;
		$this->reblocked = $reblocked;
	}

	/**
	 * Saved form.
	 */
	public function form(): Form {
		return $this->form;
	}

	/**
	 * Whether the form was registered by this import.
	 */
	public function created(): bool {
		return $this->created;
	}

	/**
	 * Changes against the previous snapshot.
	 */
	public function diff(): SchemaDiff {
		return $this->diff;
	}

	/**
	 * REST shape of the changes (FR-12): new fields start Blocked; removed
	 * fields keep their policy, marked orphaned.
	 *
	 * @return array<string, mixed>
	 */
	public function changes(): array {
		$changed = [];
		foreach ( $this->diff->changed() as $path => $what ) {
			$changed[] = [
				'path' => $path,
				'what' => $what,
			];
		}
		return [
			'added'             => $this->diff->added(),
			'removed'           => $this->diff->removed(),
			'changed'           => $changed,
			'orphaned_policies' => $this->orphaned,
			'reblocked'         => $this->reblocked,
		];
	}
}
