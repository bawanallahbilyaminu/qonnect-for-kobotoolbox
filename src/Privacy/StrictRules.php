<?php
/**
 * The plugin's privacy choices: strict by default, changeable with filters.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Privacy;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Forms\Form;
use Qonnect\Kobo\Forms\FormSettings;
use Qonnect\Kobo\Support\RateLimiter;

/**
 * Strict by default. Each choice is a documented filter, so a site owner
 * can change it with code (readme FAQ):
 *
 * - `qonnect_min_group_size_floor` (int $floor, Form $form), default 5: the
 *   lowest minimum group size an administrator may save. 0 allows "off"
 *   (exact groups). The size in force is the form's saved size, but never
 *   below the floor.
 * - `qonnect_confirm_sensitive_fields` (bool $confirm, Form $form), default
 *   true: whether sharing a field that may hold personal data needs its own
 *   confirmation (its warning shows either way).
 * - `qonnect_rate_limit` (int $limit), default 60: public data requests
 *   per visitor per minute; 0 is no limit.
 *
 * Aggregate only (FR-50) is a form setting, enforced from its stored value.
 */
final class StrictRules implements PrivacyRules {

	public const FLOOR_FILTER        = 'qonnect_min_group_size_floor';
	public const CONFIRM_FILTER      = 'qonnect_confirm_sensitive_fields';
	public const RATE_LIMIT_FILTER   = 'qonnect_rate_limit';
	public const E_EXACT_UNCONFIRMED = 'qonnect_exact_groups_unconfirmed';

	/**
	 * Whether sharing a sensitive field needs its own confirmation.
	 *
	 * @param Form $form Form.
	 */
	public function confirmSensitive( Form $form ): bool {
		return self::confirmFilter( true, $form );
	}

	/**
	 * The lowest minimum group size an administrator may save; 0 allows off.
	 *
	 * @param Form $form Form.
	 */
	public function minGroupSizeFloor( Form $form ): int {
		return self::floor( FormSettings::MIN_GROUP_DEFAULT, $form );
	}

	/**
	 * The form's saved minimum group size, never below the floor; 1 is off.
	 *
	 * @param Form $form Form.
	 */
	public function minGroupSize( Form $form ): int {
		return self::inForce( $form->displaySettings()->minGroupSize(), $this->minGroupSizeFloor( $form ) );
	}

	/**
	 * Requests per visitor per minute; 0 is no limit.
	 */
	public function rateLimit(): int {
		return self::rateLimitFilter( RateLimiter::LIMIT );
	}

	/**
	 * A new minimum group size must not be below the floor, and turning
	 * aggregate only on while groups are exact needs confirm_exact_groups.
	 *
	 * @param Form                 $form          Form.
	 * @param FormSettings         $next          Settings after the change.
	 * @param array<string, mixed> $confirmations confirm_* parameters.
	 * @throws SettingRefused When the change is not allowed.
	 */
	public function checkSettings( Form $form, FormSettings $next, array $confirmations ): void {
		$floor = $this->minGroupSizeFloor( $form );
		self::checkFloor( $form, $next, $floor );
		$exactBefore = $form->displaySettings()->aggregateOnly() && 1 === $this->minGroupSize( $form );
		$exactAfter  = $next->aggregateOnly() && 1 === self::inForce( $next->minGroupSize(), $floor );
		self::checkExactGroups( $exactBefore, $exactAfter, $confirmations );
	}

	/**
	 * The floor filter, kept between 0 and the highest size.
	 *
	 * @param int  $fallback The floor before the filter.
	 * @param Form $form    Form.
	 */
	public static function floor( int $fallback, Form $form ): int {
		$floor = apply_filters( 'qonnect_min_group_size_floor', $fallback, $form );
		return max( 0, min( FormSettings::MIN_GROUP_HIGHEST, is_numeric( $floor ) ? (int) $floor : $fallback ) );
	}

	/**
	 * The confirmation filter.
	 *
	 * @param bool $fallback Before the filter.
	 * @param Form $form    Form.
	 */
	public static function confirmFilter( bool $fallback, Form $form ): bool {
		return (bool) apply_filters( 'qonnect_confirm_sensitive_fields', $fallback, $form );
	}

	/**
	 * The rate limit filter; 0 is no limit.
	 *
	 * @param int $fallback Before the filter.
	 */
	public static function rateLimitFilter( int $fallback ): int {
		$limit = apply_filters( 'qonnect_rate_limit', $fallback );
		return is_numeric( $limit ) && (int) $limit >= 0 ? (int) $limit : max( 0, $fallback );
	}

	/**
	 * The size in force: the saved size, never below the floor; 1 is off.
	 *
	 * @param int $saved Saved size (0 is off).
	 * @param int $floor Floor.
	 */
	public static function inForce( int $saved, int $floor ): int {
		return max( 1, $saved, $floor );
	}

	/**
	 * Refuses a changed minimum group size below the floor, with why.
	 *
	 * @param Form         $form  Form, with its current settings.
	 * @param FormSettings $next  Settings after the change.
	 * @param int          $floor Floor.
	 * @throws SettingRefused When the new size is below the floor.
	 */
	public static function checkFloor( Form $form, FormSettings $next, int $floor ): void {
		$size = $next->minGroupSize();
		if ( $size === $form->displaySettings()->minGroupSize() || $size >= $floor ) {
			return;
		}
		// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a message for the REST layer, which escapes it; not output.
		throw new SettingRefused(
			'qonnect_setting_invalid',
			sprintf(
				/* translators: 1: lowest minimum group size; 2: highest. */
				__( 'Groups smaller than %1$d can identify people. Choose a minimum group size from %1$d to %2$d.', 'qonnect-for-kobotoolbox' ),
				$floor,
				FormSettings::MIN_GROUP_HIGHEST
			),
			400,
			[
				'setting' => 'min_group_size',
				'allowed' => [ (string) $floor, (string) FormSettings::MIN_GROUP_HIGHEST ],
			]
		);
		// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
	}

	/**
	 * Exact small groups on an aggregate-only form only with confirm_exact_groups.
	 *
	 * @param bool                 $before        Exact groups on aggregate only before the change.
	 * @param bool                 $after         After it.
	 * @param array<string, mixed> $confirmations confirm_* parameters.
	 * @throws SettingRefused Without the confirmation.
	 */
	public static function checkExactGroups( bool $before, bool $after, array $confirmations ): void {
		if ( ! $after || $before || in_array( $confirmations['confirm_exact_groups'] ?? null, [ true, 1, '1', 'true' ], true ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a message for the REST layer, which escapes it; not output.
		throw new SettingRefused( self::E_EXACT_UNCONFIRMED, __( 'This form’s minimum group size is off, so with aggregate only its filtered counts show exact small groups, which can identify people. Confirm that you want this.', 'qonnect-for-kobotoolbox' ), 400 );
	}
}
