<?php
/**
 * The privacy choices in force for a form.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Privacy;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Forms\Form;
use Qonnect\Kobo\Forms\FormSettings;

/**
 * Which privacy choices apply. The plugin registers StrictRules (strict by
 * default, each choice a documented filter); the container lets another
 * implementation replace it.
 *
 * Only privacy choices are here. The security safeguards (token
 * encryption, the server-address guard, permission checks, nonces,
 * sanitising and escaping) and the rule that a field that is not shared
 * is never stored, cached or logged are never switchable, and aggregate only
 * is enforced from its stored setting whatever these rules say.
 */
interface PrivacyRules {

	/**
	 * Whether sharing a sensitive field needs its own confirmation (FR-14).
	 *
	 * @param Form $form Form.
	 */
	public function confirmSensitive( Form $form ): bool;

	/**
	 * The minimum group size in force (FR-51); 1 means off (exact groups).
	 *
	 * @param Form $form Form.
	 */
	public function minGroupSize( Form $form ): int;

	/**
	 * The lowest minimum group size an administrator may save (FR-51); 0
	 * allows off.
	 *
	 * @param Form $form Form.
	 */
	public function minGroupSizeFloor( Form $form ): int;

	/**
	 * Public data requests allowed per visitor per minute (SEC-07); 0 is no
	 * limit.
	 */
	public function rateLimit(): int;

	/**
	 * Checks a display settings change (PUT /forms/{id}/settings) before it
	 * is saved.
	 *
	 * @param Form                 $form          Form, with its current settings.
	 * @param FormSettings         $next          The settings after the change.
	 * @param array<string, mixed> $confirmations The request's confirm_* parameters.
	 * @throws SettingRefused When the change is not allowed.
	 */
	public function checkSettings( Form $form, FormSettings $next, array $confirmations ): void;
}
