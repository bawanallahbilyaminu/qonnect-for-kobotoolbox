<?php
/**
 * REST routes for a registered form's schema, field policies and settings.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Rest;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Forms\Field;
use Qonnect\Kobo\Forms\FieldPolicies;
use Qonnect\Kobo\Forms\FieldPolicy;
use Qonnect\Kobo\Forms\Form;
use Qonnect\Kobo\Forms\FormNotSaved;
use Qonnect\Kobo\Forms\FormRepository;
use Qonnect\Kobo\Forms\FormSettings;
use Qonnect\Kobo\Privacy\PrivacyRules;
use Qonnect\Kobo\Privacy\SettingRefused;
use Qonnect\Kobo\Privacy\StrictRules;
use Qonnect\Kobo\Forms\PolicyRejected;
use Qonnect\Kobo\Forms\SettingRejected;
use Qonnect\Kobo\Support\CacheVersion;
use Qonnect\Kobo\Support\Capabilities;
use Qonnect\Kobo\Sync\Scheduler;

/**
 * Schema, policies and settings of a registered form (FR-12, FR-13, FR-14,
 * FR-15). None of these routes calls Kobo: they read the stored snapshot.
 *
 *   GET /forms/{id}/schema     fields with labels, paths, warnings and policies
 *   GET /forms/{id}/policies   effective policy per field, plus orphaned ones
 *   PUT /forms/{id}/policies   {policies: {path: allowed|blocked}, confirm_sensitive: [paths]}
 *   GET /forms/{id}/settings   display settings
 *   PUT /forms/{id}/settings   {label_language?, date_format?, number_format?, min_group_size?}
 *   PUT /forms/{id}/publish    {published: bool} (FR-16)
 *   GET /forms                 registered forms (block editor pickers)
 *
 * The schema and list routes also serve the block editor:
 * users with edit_posts but not qonnect_manage see published forms only, and
 * their Blocked fields by name only. Every route needs a wp_rest nonce.
 */
final class FormConfigController extends RestController {

	public const E_FORM_NOT_FOUND        = 'qonnect_form_not_found';
	public const E_POLICIES_INVALID      = 'qonnect_policies_invalid';
	public const E_UNKNOWN_FIELD         = 'qonnect_unknown_field';
	public const E_POLICY_INVALID        = 'qonnect_policy_invalid';
	public const E_SENSITIVE_UNCONFIRMED = 'qonnect_sensitive_unconfirmed';
	public const E_SETTING_INVALID       = 'qonnect_setting_invalid';
	public const E_PUBLISH_INVALID       = 'qonnect_publish_invalid';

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
	 * Cache invalidation (publishing changes what visitors may read).
	 *
	 * @var CacheVersion|null
	 */
	private ?CacheVersion $cache;

	/**
	 * Constructor.
	 *
	 * @param FormRepository    $forms    Form storage.
	 * @param FieldPolicies     $policies Field sharing rules.
	 * @param CacheVersion|null $cache    Cache invalidation.
	 * @param PrivacyRules|null $rules    Privacy choices (StrictRules by default).
	 */
	public function __construct( FormRepository $forms, FieldPolicies $policies, ?CacheVersion $cache = null, ?PrivacyRules $rules = null, ?Scheduler $scheduler = null ) {
		$this->forms     = $forms;
		$this->policies  = $policies;
		$this->cache     = $cache;
		$this->rules     = $rules ?? new StrictRules();
		$this->scheduler = $scheduler;
	}

	/**
	 * Cron events, moved to a new sync interval at once (FR-30).
	 *
	 * @var Scheduler|null
	 */
	private ?Scheduler $scheduler;

	/**
	 * Privacy choices (sensitive-field confirmations).
	 *
	 * @var PrivacyRules
	 */
	private PrivacyRules $rules;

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
	 * Registers the routes. Runs on rest_api_init.
	 */
	public function registerRoutes(): void {
		$base = '/forms/(?P<id>\d+)';

		register_rest_route(
			self::NAMESPACE,
			$base . '/schema',
			[
				[
					'methods'             => 'GET',
					'callback'            => [ $this, 'schema' ],
					'permission_callback' => [ $this, 'schemaPermission' ],
				],
			]
		);
		register_rest_route(
			self::NAMESPACE,
			$base . '/policies',
			[
				[
					'methods'             => 'GET',
					'callback'            => [ $this, 'getPolicies' ],
					'permission_callback' => [ $this, 'canManage' ],
				],
				[
					'methods'             => 'PUT, PATCH',
					'callback'            => [ $this, 'savePolicies' ],
					'permission_callback' => [ $this, 'canManage' ],
					'args'                => [
						'policies'          => [ 'description' => __( 'Policy by field path: allowed or blocked.', 'qonnect-for-kobotoolbox' ) ],
						'confirm_sensitive' => [ 'description' => __( 'Paths of sensitive fields the administrator confirmed sharing.', 'qonnect-for-kobotoolbox' ) ],
					],
				],
			]
		);
		register_rest_route(
			self::NAMESPACE,
			'/forms',
			[
				[
					'methods'             => 'GET',
					'callback'            => [ $this, 'listForms' ],
					'permission_callback' => [ $this, 'schemaPermission' ],
				],
			]
		);
		register_rest_route(
			self::NAMESPACE,
			$base . '/publish',
			[
				[
					'methods'             => 'PUT, PATCH',
					'callback'            => [ $this, 'publish' ],
					'permission_callback' => [ $this, 'canManage' ],
					'args'                => [
						'published' => [ 'description' => __( 'Whether visitors may see the shared fields.', 'qonnect-for-kobotoolbox' ) ],
					],
				],
			]
		);
		register_rest_route(
			self::NAMESPACE,
			$base . '/settings',
			[
				[
					'methods'             => 'GET',
					'callback'            => [ $this, 'getSettings' ],
					'permission_callback' => [ $this, 'canManage' ],
				],
				[
					'methods'             => 'PUT, PATCH',
					'callback'            => [ $this, 'saveSettings' ],
					'permission_callback' => [ $this, 'canManage' ],
				],
			]
		);
	}

	/**
	 * qonnect_manage or edit_posts, plus a valid nonce.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return true|\WP_Error
	 */
	public function schemaPermission( \WP_REST_Request $request ) {
		if ( ! current_user_can( 'qonnect_manage' ) && ! current_user_can( 'edit_posts' ) ) {
			return self::forbidden();
		}
		return self::nonceError( $request ) ?? true;
	}

	/**
	 * GET /forms/{id}/schema.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function schema( \WP_REST_Request $request ) {
		$form = $this->form( $request );
		if ( $form instanceof \WP_Error ) {
			return $form;
		}
		$manager = current_user_can( Capabilities::MANAGE );
		if ( ! $manager && ! $form->published() ) {
			// Editors work with published forms only (FR-16).
			return self::formNotFound();
		}
		$effective = $this->policies->effective( $form );
		$fields    = [];
		foreach ( $form->fields() as $field ) {
			$policy = $effective[ $field->path() ] ?? null;
			if ( ! $manager && FieldPolicy::ALLOWED !== $policy ) {
				if ( $field->hasValue() ) {
					// Blocked fields by name only for the block editor.
					$fields[] = [
						'name'   => $field->name(),
						'policy' => FieldPolicy::BLOCKED,
					];
				}
				continue;
			}
			$fields[] = self::presentField( $field, $policy );
		}

		$body = [
			'form_id'   => $form->id(),
			'name'      => $form->name(),
			'languages' => $form->languages(),
			'fields'    => $fields,
		];
		if ( $manager ) {
			$body['connection_id']     = $form->connectionId();
			$body['published']         = $form->published();
			$body['published_at']      = self::iso( $form->publishedAt() );
			$body['embed']             = $form->embedAccess()->toArray();
			$body['orphaned_policies'] = self::presentOrphans( $this->policies->orphaned( $form ) );
			$body['summary']           = self::summary( $form, $effective );
			// Whether sharing each sensitive field needs its own confirmation.
			$body['confirmation_required'] = $this->rules->confirmSensitive( $form );

			/**
			 * The schema response for a manager.
			 *
			 * @param array<string, mixed> $body Response body.
			 * @param Form                 $form Form.
			 */
			$body = apply_filters( 'qonnect_form_schema', $body, $form );
		}
		return new \WP_REST_Response( $body, 200 );
	}

	/**
	 * GET /forms: what the block editor needs to pick a form. Managers get
	 * every form with its published flag; other editors only published ones.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 */
	public function listForms( \WP_REST_Request $request ): \WP_REST_Response {
		$manager = current_user_can( Capabilities::MANAGE );
		$forms   = [];
		if ( $manager ) {
			foreach ( $this->forms->allIds() as $id ) {
				$form = $this->forms->find( $id );
				if ( null !== $form ) {
					$forms[] = $form;
				}
			}
			usort( $forms, [ FormRepository::class, 'byName' ] );
		} else {
			$forms = $this->forms->published();
		}
		return new \WP_REST_Response( array_map( [ self::class, 'presentListItem' ], $forms ), 200 );
	}

	/**
	 * PUT /forms/{id}/publish (FR-16). Either way the form's cached responses
	 * are cleared, so an unpublished form is never served from the cache.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function publish( \WP_REST_Request $request ) {
		$form = $this->form( $request );
		if ( $form instanceof \WP_Error ) {
			return $form;
		}
		$value = $request->get_param( 'published' );
		$flag  = is_bool( $value ) ? $value : ( in_array( $value, [ 1, '1', 'true' ], true ) ? true : ( in_array( $value, [ 0, '0', 'false' ], true ) ? false : null ) );
		if ( null === $flag ) {
			return self::error( self::E_PUBLISH_INVALID, __( 'Send "published" as true or false.', 'qonnect-for-kobotoolbox' ), 400 );
		}
		try {
			$saved = $this->forms->setPublished( $form->id(), $flag );
		} catch ( FormNotSaved $e ) {
			return self::saveFailed();
		}
		if ( null === $saved ) {
			return self::formNotFound();
		}
		if ( null !== $this->cache ) {
			$this->cache->invalidate( [ $saved->id() ] );
		}
		return new \WP_REST_Response(
			[
				'form_id'      => $saved->id(),
				'published'    => $saved->published(),
				'published_at' => self::iso( $saved->publishedAt() ),
			],
			200
		);
	}

	/**
	 * One form for the block editor's picker (no answers, no account data
	 * beyond the FR-25 login warning).
	 *
	 * @param Form $form Form.
	 * @return array<string, mixed>
	 */
	private static function presentListItem( Form $form ): array {
		return [
			'id'            => $form->id(),
			'name'          => $form->name(),
			'published'     => $form->published(),
			'deployed'      => $form->deployed(),
			'embeddable'    => $form->deployed() && null !== $form->enketoUrl(),
			'languages'     => $form->languages(),
			'login_warning' => $form->embedAccess()->loginWarning(),
		];
	}

	/**
	 * GET /forms/{id}/policies.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function getPolicies( \WP_REST_Request $request ) {
		$form = $this->form( $request );
		if ( $form instanceof \WP_Error ) {
			return $form;
		}
		return new \WP_REST_Response( $this->policyBody( $form, $this->policies->effective( $form ) ), 200 );
	}

	/**
	 * PUT /forms/{id}/policies: changes only the listed fields. Nothing is
	 * saved when any change is refused.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function savePolicies( \WP_REST_Request $request ) {
		$form = $this->form( $request );
		if ( $form instanceof \WP_Error ) {
			return $form;
		}
		$changes   = $request->get_param( 'policies' );
		$confirmed = $request->get_param( 'confirm_sensitive' ) ?? [];
		if ( ! is_array( $changes ) || [] === $changes || array_keys( $changes ) === range( 0, count( $changes ) - 1 ) || ! is_array( $confirmed ) ) {
			return self::error( self::E_POLICIES_INVALID, __( 'Send the policies as an object of field path to "allowed" or "blocked".', 'qonnect-for-kobotoolbox' ), 400 );
		}
		$clean = [];
		foreach ( $changes as $path => $policy ) {
			$clean[ (string) $path ] = $policy;
		}

		try {
			$confirmed = array_values( array_map( 'strval', array_filter( $confirmed, 'is_string' ) ) );
			if ( ! $this->rules->confirmSensitive( $form ) ) {
				// No separate confirmation step under these rules; a sensitive
				// field still shows its warning in the Field Selector.
				$confirmed = array_keys( $clean );
			}
			$effective = $this->policies->save( $form, $clean, $confirmed );
		} catch ( PolicyRejected $e ) {
			return self::policyError( $e );
		} catch ( FormNotSaved $e ) {
			return self::saveFailed();
		}
		/**
		 * A form's field policies were saved.
		 *
		 * @param int $formId Form id.
		 */
		do_action( 'qonnect_field_policies_saved', $form->id() );
		return new \WP_REST_Response( $this->policyBody( $form, $effective ), 200 );
	}

	/**
	 * GET /forms/{id}/settings.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function getSettings( \WP_REST_Request $request ) {
		$form = $this->form( $request );
		if ( $form instanceof \WP_Error ) {
			return $form;
		}
		return new \WP_REST_Response( $this->settingsBody( $form ), 200 );
	}

	/**
	 * PUT /forms/{id}/settings: changes only the keys sent.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function saveSettings( \WP_REST_Request $request ) {
		$form = $this->form( $request );
		if ( $form instanceof \WP_Error ) {
			return $form;
		}
		$changes       = [];
		$confirmations = [];
		foreach ( $request->get_params() as $key => $value ) {
			$key = (string) $key;
			if ( 0 === strpos( $key, 'confirm_' ) ) {
				$confirmations[ $key ] = $value;
			} elseif ( ! in_array( $key, [ 'id', '_wpnonce', '_locale', 'rest_route' ], true ) ) {
				$changes[ $key ] = $value;
			}
		}
		try {
			$settings = $form->displaySettings()->with( $changes, $form->languages() );
		} catch ( SettingRejected $e ) {
			return self::error(
				self::E_SETTING_INVALID,
				/* translators: %s: setting name. */
				sprintf( __( 'The setting "%s" has an invalid value.', 'qonnect-for-kobotoolbox' ), $e->setting() ),
				400,
				[
					'setting' => $e->setting(),
					'allowed' => $e->allowed(),
				]
			);
		}
		// The minimum group size (FR-51) and exact groups on aggregate only (FR-50) follow the privacy rules.
		try {
			$this->rules->checkSettings( $form, $settings, $confirmations );
		} catch ( SettingRefused $e ) {
			return self::error( $e->errorCode(), $e->getMessage(), $e->status(), $e->data() );
		}
		try {
			$saved = $this->forms->saveSettings( $form->id(), $settings->toArray() );
		} catch ( FormNotSaved $e ) {
			return self::saveFailed();
		}
		if ( null !== $saved && null !== $this->cache ) {
			$this->cache->invalidate( [ $saved->id() ] ); // Counts and pages follow the new settings at once.
		}
		if ( null !== $saved && null !== $this->scheduler && array_key_exists( 'sync_interval', $changes ) ) {
			// The connection's event runs at the shortest interval among its forms.
			$this->scheduler->ensureScheduled( $saved->connectionId(), Scheduler::recurrenceForForms( $this->forms->forConnection( $saved->connectionId() ) ), time() );
		}
		return null === $saved ? self::formNotFound() : new \WP_REST_Response( $this->settingsBody( $saved ), 200 );
	}

	/**
	 * The form named by the route id.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return Form|\WP_Error
	 */
	private function form( \WP_REST_Request $request ) {
		$form = $this->forms->find( (int) $request->get_param( 'id' ) );
		return null === $form ? self::formNotFound() : $form;
	}

	/**
	 * Policies response.
	 *
	 * @param Form                  $form      Form.
	 * @param array<string, string> $effective Effective policy by path.
	 * @return array<string, mixed>
	 */
	private function policyBody( Form $form, array $effective ): array {
		return [
			'form_id'           => $form->id(),
			'policies'          => (object) $effective,
			'orphaned_policies' => self::presentOrphans( $this->policies->orphaned( $form ) ),
			'summary'           => self::summary( $form, $effective ),
		];
	}

	/**
	 * Counts for the field selector summary.
	 *
	 * @param Form                  $form      Form.
	 * @param array<string, string> $effective Effective policy by path.
	 * @return array{fields: int, shared: int, sensitive_shared: int}
	 */
	private static function summary( Form $form, array $effective ): array {
		$fields    = FieldPolicies::valueFields( $form );
		$shared    = array_keys( array_filter( $effective, static fn( string $p ): bool => FieldPolicy::BLOCKED !== $p ) );
		$sensitive = array_filter( $shared, static fn( string $path ): bool => isset( $fields[ $path ] ) && FieldPolicies::needsConfirmation( $fields[ $path ] ) );
		return [
			'fields'           => count( $fields ),
			'shared'           => count( $shared ),
			'sensitive_shared' => count( $sensitive ),
		];
	}

	/**
	 * One field for the schema response.
	 *
	 * @param Field       $field  Field.
	 * @param string|null $policy Effective policy; null for fields without values.
	 * @return array<string, mixed>
	 */
	private static function presentField( Field $field, ?string $policy ): array {
		$path      = $field->path();
		$slash     = strrpos( $path, '/' );
		$groupPath = false === $slash ? null : substr( $path, 0, $slash );
		return [
			'name'               => $field->name(),
			'path'               => $path,
			'group_path'         => $groupPath,
			'repeat_path'        => $field->repeatPath(),
			'type'               => $field->type(),
			'kobo_type'          => $field->koboType(),
			'labels'             => $field->labels(),
			'choices'            => array_map( static fn( $c ) => $c->toArray(), $field->choices() ),
			'has_value'          => $field->hasValue(),
			'privacy_warnings'   => $field->privacyWarnings(),
			'needs_confirmation' => FieldPolicies::needsConfirmation( $field ),
			'policy'             => $policy,
		];
	}

	/**
	 * Orphaned policies.
	 *
	 * @param FieldPolicy[] $orphans Orphaned policies.
	 * @return array<int, array<string, mixed>>
	 */
	private static function presentOrphans( array $orphans ): array {
		return array_map(
			static fn( FieldPolicy $p ): array => [
				'path'        => $p->path(),
				'policy'      => $p->policy(),
				'orphaned_at' => self::iso( $p->orphanedAt() ),
			],
			$orphans
		);
	}

	/**
	 * Settings response.
	 *
	 * @param Form $form Form.
	 * @return array<string, mixed>
	 */
	private function settingsBody( Form $form ): array {
		$body = [
			'form_id'  => $form->id(),
			'settings' => $form->displaySettings()->toArray(),
			// What applies now, under the privacy rules.
			'in_force' => [
				'min_group_size' => $this->rules->minGroupSize( $form ),
			],
			'options'  => [
				'label_language' => $form->languages(),
				'date_format'    => FormSettings::DATE_FORMATS,
				'number_format'  => FormSettings::NUMBER_FORMATS,
				'min_group_size' => [
					'min'     => $this->rules->minGroupSizeFloor( $form ),
					'max'     => FormSettings::MIN_GROUP_HIGHEST,
					'default' => FormSettings::MIN_GROUP_DEFAULT,
				],
				'sync_interval'  => array_keys( Scheduler::RECURRENCES ),
			],
		];

		/**
		 * The display settings response.
		 *
		 * @param array<string, mixed> $body Response body.
		 * @param Form                 $form Form.
		 */
		$body = apply_filters( 'qonnect_form_settings', $body, $form );
		return is_array( $body ) ? $body : [];
	}

	/**
	 * Policy rule failure to a WP_Error.
	 *
	 * @param PolicyRejected $e Failure.
	 */
	private static function policyError( PolicyRejected $e ): \WP_Error {
		$extra = [ 'paths' => $e->paths() ];
		switch ( $e->reason() ) {
			case PolicyRejected::REASON_UNKNOWN_FIELD:
				return self::error( self::E_UNKNOWN_FIELD, __( 'Some fields are not in this form. Re-import the form and try again.', 'qonnect-for-kobotoolbox' ), 400, $extra );
			case PolicyRejected::REASON_SENSITIVE_UNCONFIRMED:
				return self::error( self::E_SENSITIVE_UNCONFIRMED, __( 'Some fields may contain personal data. Confirm that you want to share them.', 'qonnect-for-kobotoolbox' ), 400, $extra );
			case PolicyRejected::REASON_INVALID_POLICY:
				return self::error( self::E_POLICY_INVALID, __( 'Each field must be "allowed" or "blocked".', 'qonnect-for-kobotoolbox' ), 400, $extra );
			default:
				return self::error( self::E_POLICIES_INVALID, __( 'Send the policies as an object of field path to "allowed" or "blocked".', 'qonnect-for-kobotoolbox' ), 400 );
		}
	}

	/**
	 * Error for an unknown form id.
	 */
	private static function formNotFound(): \WP_Error {
		return self::error( self::E_FORM_NOT_FOUND, __( 'That form is not registered on this site.', 'qonnect-for-kobotoolbox' ), 404 );
	}
}
