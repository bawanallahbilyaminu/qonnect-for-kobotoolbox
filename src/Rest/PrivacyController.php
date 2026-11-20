<?php
/**
 * REST route for the Privacy page.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Rest;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Blocks\Format\DisplayFormat;
use Qonnect\Kobo\Forms\FieldPolicies;
use Qonnect\Kobo\Forms\Form;
use Qonnect\Kobo\Forms\FormRepository;
use Qonnect\Kobo\Privacy\Allowlist;
use Qonnect\Kobo\Store\SubmissionRepository;
use Qonnect\Kobo\Sync\SyncStateRepository;

/**
 * GET /privacy (qonnect_manage + nonce; FR-54): per form, what this site
 * stores and what visitors can see. No answers, only field names, labels
 * and counts.
 *
 * - stored: the fields the stored rows were written with (`synced_fields`),
 *   plus the system values every row has;
 * - shared: the fields shared now, each with its privacy warnings;
 * - public: shared and the form published (FR-16); otherwise nothing is
 *   public.
 */
final class PrivacyController extends RestController {

	/**
	 * Form storage.
	 *
	 * @var FormRepository
	 */
	private FormRepository $forms;

	/**
	 * Field sharing rules.
	 *
	 * @var FieldPolicies
	 */
	private FieldPolicies $policies;

	/**
	 * Submission storage.
	 *
	 * @var SubmissionRepository
	 */
	private SubmissionRepository $submissions;

	/**
	 * Sync state storage.
	 *
	 * @var SyncStateRepository
	 */
	private SyncStateRepository $states;

	/**
	 * Constructor.
	 *
	 * @param FormRepository       $forms       Form storage.
	 * @param FieldPolicies        $policies    Field sharing rules.
	 * @param SubmissionRepository $submissions Submission storage.
	 * @param SyncStateRepository  $states      Sync state storage.
	 */
	public function __construct( FormRepository $forms, FieldPolicies $policies, SubmissionRepository $submissions, SyncStateRepository $states ) {
		$this->forms       = $forms;
		$this->policies    = $policies;
		$this->submissions = $submissions;
		$this->states      = $states;
	}

	/**
	 * Permission check for this controller's admin routes: only users with
	 * the qonnect_manage capability, with a valid wp_rest nonce (SEC-08).
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return true|\WP_Error
	 */
	public function canManage( \WP_REST_Request $request ) {
		if ( ! current_user_can( 'qonnect_manage' ) ) {
			return self::forbidden();
		}
		return self::nonceError( $request ) ?? true;
	}

	/**
	 * Registers the route. Runs on rest_api_init.
	 */
	public function registerRoutes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/privacy',
			[
				[
					'methods'             => 'GET',
					'callback'            => [ $this, 'summary' ],
					'permission_callback' => [ $this, 'canManage' ],
				],
			]
		);
	}

	/**
	 * GET /privacy.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 */
	public function summary( \WP_REST_Request $request ): \WP_REST_Response {
		$forms = [];
		foreach ( $this->forms->allIds() as $id ) {
			$form = $this->forms->find( $id );
			if ( null !== $form ) {
				$forms[] = $form;
			}
		}
		usort( $forms, [ FormRepository::class, 'byName' ] );
		return new \WP_REST_Response( [ 'forms' => array_map( [ $this, 'present' ], $forms ) ], 200 );
	}

	/**
	 * One form's privacy summary.
	 *
	 * @param Form $form Form.
	 * @return array<string, mixed>
	 */
	private function present( Form $form ): array {
		$allowed = Allowlist::fromEffective( $form, $this->policies->effective( $form ) );
		$format  = new DisplayFormat( $form );
		$state   = $this->states->state( $form->id() );
		$labels  = [];
		foreach ( FieldPolicies::valueFields( $form ) as $path => $field ) {
			$labels[ (string) $path ] = $format->label( $field );
		}
		$shared = [];
		foreach ( $allowed->paths() as $path ) {
			$field    = $allowed->field( $path );
			$warnings = null === $field ? [] : $field->privacyWarnings();
			$shared[] = [
				'path'      => $path,
				'label'     => $labels[ $path ] ?? $path,
				'type'      => null === $field ? null : $field->type(),
				'warnings'  => $warnings,
				'sensitive' => [] !== $warnings,
			];
		}
		$stored = [];
		foreach ( null === $state ? [] : (array) $state->syncedFields() as $path ) {
			$stored[] = [
				'path'  => (string) $path,
				'label' => $labels[ (string) $path ] ?? (string) $path,
			];
		}
		return [
			'form_id'        => $form->id(),
			'name'           => $form->name(),
			'connection_id'  => $form->connectionId(),
			'published'      => $form->published(),
			'submissions'    => $this->submissions->count( $form->id() ),
			'last_synced_at' => self::iso( null === $state ? null : $state->lastSyncedAt() ),
			'stored_fields'  => $stored,
			'shared_fields'  => $shared,
			'location'       => null !== $allowed->geopointPath(),
			'value_fields'   => count( $labels ),
		];
	}
}
