<?php
/**
 * Field sharing rules.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Forms;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Database\Transaction;
use Qonnect\Kobo\Support\CacheVersion;

/**
 * Which fields of a form are shared, and the rules for changing that
 * (FR-12, FR-13, FR-14):
 *
 * - Default deny: a field is Blocked until an administrator allows it.
 * - Allowing a field with a privacy warning (free text, location, media,
 *   identifier-like name) that is not shared yet needs explicit
 *   confirmation; without it nothing is saved.
 * - Only the form's current value fields can be set, each to allowed or
 *   blocked.
 * - Orphaned policies (fields that left the form) are kept and listed but
 *   never count as shared.
 */
final class FieldPolicies {

	/**
	 * Policy storage.
	 *
	 * @var FieldPolicyRepository
	 */
	private FieldPolicyRepository $policies;

	/**
	 * Transaction helper.
	 *
	 * @var Transaction
	 */
	private Transaction $transaction;

	/**
	 * Cache invalidation, so a saved change shows at once (FR-13).
	 *
	 * @var CacheVersion|null
	 */
	private ?CacheVersion $cache;

	/**
	 * Constructor.
	 *
	 * @param FieldPolicyRepository $policies    Policy storage.
	 * @param Transaction           $transaction Transaction helper.
	 * @param CacheVersion|null     $cache       Cache invalidation.
	 */
	public function __construct( FieldPolicyRepository $policies, Transaction $transaction, ?CacheVersion $cache = null ) {
		$this->policies    = $policies;
		$this->transaction = $transaction;
		$this->cache       = $cache;
	}

	/**
	 * Effective policy of every current value field, Blocked by default.
	 *
	 * @param Form $form Form.
	 * @return array<string, string> Policy by path, in form order.
	 */
	public function effective( Form $form ): array {
		$stored = $this->policies->forForm( $form->id() );
		$out    = [];
		foreach ( array_keys( self::valueFields( $form ) ) as $path ) {
			$out[ $path ] = isset( $stored[ $path ] ) ? $stored[ $path ]->effective() : FieldPolicy::BLOCKED;
		}
		return $out;
	}

	/**
	 * Policies kept for fields that are no longer in the form.
	 *
	 * @param Form $form Form.
	 * @return FieldPolicy[]
	 */
	public function orphaned( Form $form ): array {
		return array_values( array_filter( $this->policies->forForm( $form->id() ), static fn( FieldPolicy $p ): bool => $p->isOrphaned() ) );
	}

	/**
	 * Validates and saves changes; nothing is written when any change is refused.
	 *
	 * @param Form                 $form      Form.
	 * @param array<string, mixed> $changes   New policy by path; other fields are unchanged.
	 * @param string[]             $confirmed Paths of sensitive fields the admin confirmed sharing.
	 * @return array<string, string> Effective policies after saving.
	 * @throws PolicyRejected When a change breaks a rule.
	 * @throws FormNotSaved   When the database write fails (rolled back).
	 */
	public function save( Form $form, array $changes, array $confirmed ): array {
		if ( [] === $changes ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a reason code and field paths for the REST layer, not output.
			throw new PolicyRejected( PolicyRejected::REASON_EMPTY );
		}
		$fields  = self::valueFields( $form );
		$current = $this->effective( $form );

		$unknown = array_values( array_diff( array_map( 'strval', array_keys( $changes ) ), array_keys( $fields ) ) );
		if ( [] !== $unknown ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a reason code and field paths for the REST layer, not output.
			throw new PolicyRejected( PolicyRejected::REASON_UNKNOWN_FIELD, $unknown );
		}

		$valid   = [ FieldPolicy::ALLOWED, FieldPolicy::BLOCKED ];
		$invalid = [];
		$clean   = [];
		foreach ( $changes as $path => $policy ) {
			$path = (string) $path;
			if ( ! is_string( $policy ) || ! in_array( $policy, $valid, true ) ) {
				$invalid[] = $path;
			} else {
				$clean[ $path ] = $policy;
			}
		}
		if ( [] !== $invalid ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a reason code and field paths for the REST layer, not output.
			throw new PolicyRejected( PolicyRejected::REASON_INVALID_POLICY, $invalid );
		}

		$confirmedSet = array_flip( $confirmed );
		$unconfirmed  = [];
		foreach ( $clean as $path => $policy ) {
			$newlyShared = FieldPolicy::ALLOWED === $policy && FieldPolicy::BLOCKED === $current[ $path ];
			if ( $newlyShared && self::needsConfirmation( $fields[ $path ] ) && ! isset( $confirmedSet[ $path ] ) ) {
				$unconfirmed[] = $path;
			}
		}
		if ( [] !== $unconfirmed ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a reason code and field paths for the REST layer, not output.
			throw new PolicyRejected( PolicyRejected::REASON_SENSITIVE_UNCONFIRMED, $unconfirmed );
		}

		$this->transaction->run( fn() => $this->policies->set( $form->id(), $clean ) );
		if ( null !== $this->cache ) {
			$this->cache->invalidate( [ $form->id() ] );
		}
		return $this->effective( $form );
	}

	/**
	 * Whether sharing this field needs explicit confirmation (FR-14).
	 *
	 * @param Field $field Field.
	 */
	public static function needsConfirmation( Field $field ): bool {
		return [] !== $field->privacyWarnings();
	}

	/**
	 * The form's fields that carry values (notes do not), keyed by path.
	 *
	 * @param Form $form Form.
	 * @return array<string, Field>
	 */
	public static function valueFields( Form $form ): array {
		$out = [];
		foreach ( $form->fields() as $field ) {
			if ( $field->hasValue() ) {
				$out[ $field->path() ] = $field;
			}
		}
		return $out;
	}
}
