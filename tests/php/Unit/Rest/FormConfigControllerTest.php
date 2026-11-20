<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Rest;

use Brain\Monkey\Functions;
use Qonnect\Kobo\Database\Transaction;
use Qonnect\Kobo\Forms\Field;
use Qonnect\Kobo\Forms\FieldPolicies;
use Qonnect\Kobo\Forms\FieldPolicy;
use Qonnect\Kobo\Forms\FieldPolicyRepository;
use Qonnect\Kobo\Forms\FormRepository;
use Qonnect\Kobo\Kobo\SchemaParser;
use Qonnect\Kobo\Rest\FormConfigController as R;
use Qonnect\Kobo\Support\CacheVersion;
use Qonnect\Kobo\Support\Capabilities;
use Qonnect\Kobo\Sync\Scheduler;
use Qonnect\Kobo\Tests\Support\InMemoryOptions;
use Qonnect\Kobo\Tests\Support\InMemoryWpdb;
use Qonnect\Kobo\Tests\Unit\TestCase;

/**
 * GET /forms/{id}/schema, GET|PUT /forms/{id}/policies, GET|PUT
 * /forms/{id}/settings (FR-12, FR-13, FR-14, FR-15; SEC-08).
 */
final class FormConfigControllerTest extends TestCase {

	use InMemoryOptions;

	private const NONCE = 'good-nonce';

	private InMemoryWpdb $wpdb;
	private int $formId;

	/** @var array<string, bool> */
	private array $caps = [ Capabilities::MANAGE => true ];

	protected function setUp(): void {
		parent::setUp();
		$this->wpdb   = new InMemoryWpdb();
		$asset        = self::fixture( 'kobo/assets/aGroupedFixture0000002.json' );
		$content      = is_array( $asset['content'] ) ? $asset['content'] : [];
		$parser       = new SchemaParser();
		[ $form ]     = ( new FormRepository( $this->wpdb ) )->save(
			1,
			'aGroupedFixture0000002',
			'household_survey_synthetic',
			'Household survey (synthetic)',
			null,
			[
				'fields'    => array_map( static fn( Field $f ): array => $f->toArray(), $parser->parse( $content ) ),
				'languages' => $parser->languages( $content ),
			],
			'v1'
		);
		$this->formId = $form->id();

		Functions\when( 'current_user_can' )->alias( fn( string $cap ): bool => $this->caps[ $cap ] ?? false );
		Functions\when( 'wp_verify_nonce' )->alias( static fn( $nonce, $action ) => self::NONCE === $nonce && 'wp_rest' === $action ? 1 : false );
		Functions\when( 'rest_authorization_required_code' )->justReturn( 403 );
	}

	private ?Scheduler $scheduler = null;

	private function controller(): R {
		return new R( new FormRepository( $this->wpdb ), new FieldPolicies( new FieldPolicyRepository( $this->wpdb ), new Transaction( $this->wpdb ) ), null, null, $this->scheduler );
	}

	/**
	 * @param array<string, mixed> $params
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function call( string $handler, array $params = [], string $permission = 'canManage', ?string $nonce = self::NONCE ) {
		$controller = $this->controller();
		$request    = new \WP_REST_Request( 'PUT', '/qonnect/v1/forms/' . $this->formId );
		$request->set_param( 'id', (string) ( $params['id'] ?? $this->formId ) );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		if ( null !== $nonce ) {
			$request->set_header( 'X-WP-Nonce', $nonce );
		}
		$allowed = $controller->{$permission}( $request );
		return true === $allowed ? $controller->{$handler}( $request ) : $allowed;
	}

	/**
	 * @param mixed $result
	 */
	private static function assertError( $result, string $code, int $status ): \WP_Error {
		self::assertInstanceOf( \WP_Error::class, $result, 'Expected ' . $code );
		self::assertSame( $code, $result->get_error_code() );
		self::assertSame( $status, ( (array) $result->get_error_data() )['status'] );
		return $result;
	}

	/**
	 * @param mixed $result
	 * @return array<string, mixed>
	 */
	private static function data( $result ): array {
		self::assertInstanceOf( \WP_REST_Response::class, $result );
		self::assertSame( 200, $result->get_status() );
		return (array) json_decode( (string) json_encode( $result->get_data() ), true );
	}

	/**
	 * @param array<string, mixed> $policies
	 * @param string[]             $confirm
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function savePolicies( array $policies, array $confirm = [] ) {
		return $this->call(
			'savePolicies',
			[
				'policies'          => $policies,
				'confirm_sensitive' => $confirm,
			]
		);
	}

	// ---- Routes and permissions -------------------------------------------------------

	public function test_sec08_routes_and_permission_callbacks(): void {
		$controller = $this->controller();
		$routes     = [];
		Functions\expect( 'register_rest_route' )->times( 5 )->andReturnUsing(
			static function ( string $ns, string $route, array $handlers ) use ( &$routes ): bool {
				$routes[ $ns . $route ] = $handlers;
				return true;
			}
		);

		$controller->registerRoutes();

		self::assertSame( [ $controller, 'schemaPermission' ], $routes['qonnect/v1/forms/(?P<id>\d+)/schema'][0]['permission_callback'] );
		self::assertSame( [ $controller, 'schemaPermission' ], $routes['qonnect/v1/forms'][0]['permission_callback'] );
		self::assertSame( 'GET', $routes['qonnect/v1/forms'][0]['methods'] );
		foreach ( [ 'policies', 'settings', 'publish' ] as $route ) {
			foreach ( $routes[ 'qonnect/v1/forms/(?P<id>\d+)/' . $route ] as $handler ) {
				self::assertSame( [ $controller, 'canManage' ], $handler['permission_callback'], $route . ' needs qonnect_manage' );
			}
		}
	}

	public function test_sec08_policies_and_settings_need_manage_and_a_nonce(): void {
		$this->caps = [ 'edit_posts' => true ];
		self::assertError( $this->call( 'getPolicies' ), R::E_FORBIDDEN, 403 );
		self::assertError( $this->call( 'saveSettings', [ 'date_format' => 'Y-m-d' ] ), R::E_FORBIDDEN, 403 );

		$this->caps = [ Capabilities::MANAGE => true ];
		self::assertError( $this->call( 'getPolicies', [], 'canManage', 'stale' ), R::E_BAD_NONCE, 403 );
	}

	public function test_schema_needs_manage_or_edit_posts_and_a_nonce(): void {
		$this->caps = [];
		self::assertError( $this->call( 'schema', [], 'schemaPermission' ), R::E_FORBIDDEN, 403 );
		$this->caps = [ 'edit_posts' => true ];
		self::assertError( $this->call( 'schema', [], 'schemaPermission', null ), R::E_BAD_NONCE, 403 );
		self::assertError( $this->call( 'schema', [], 'schemaPermission' ), R::E_FORM_NOT_FOUND, 404 ); // FR-16: editors see published forms only.
		$this->publishForm();
		self::data( $this->call( 'schema', [], 'schemaPermission' ) );
	}

	private function publishForm(): void {
		( new FormRepository( $this->wpdb ) )->setPublished( $this->formId, true );
	}

	// ---- Publish (FR-16) ----------------------------------------------------------------

	public function test_fr16_a_form_starts_unpublished_and_the_switch_round_trips(): void {
		$schema = self::data( $this->call( 'schema', [], 'schemaPermission' ) );
		self::assertFalse( $schema['published'] );
		self::assertNull( $schema['published_at'] );

		$on = self::data( $this->call( 'publish', [ 'published' => true ] ) );
		self::assertTrue( $on['published'] );
		self::assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) $on['published_at'] );
		self::assertSame( $on['published_at'], self::data( $this->call( 'publish', [ 'published' => 'true' ] ) )['published_at'], 'Publishing again keeps the time' );

		$off = self::data( $this->call( 'publish', [ 'published' => false ] ) );
		self::assertFalse( $off['published'] );
		self::assertNull( $off['published_at'] );
		self::assertFalse( self::data( $this->call( 'schema', [], 'schemaPermission' ) )['published'] );
	}

	public function test_fr16_publish_takes_only_a_boolean_and_needs_manage(): void {
		foreach ( [ null, 'yes', 2, [ true ] ] as $bad ) {
			self::assertError( $this->call( 'publish', [ 'published' => $bad ] ), R::E_PUBLISH_INVALID, 400 );
		}
		self::assertError(
			$this->call(
				'publish',
				[
					'id'        => '999',
					'published' => true,
				]
			),
			R::E_FORM_NOT_FOUND,
			404
		);
		$this->caps = [ 'edit_posts' => true ];
		self::assertError( $this->call( 'publish', [ 'published' => true ] ), R::E_FORBIDDEN, 403 );
	}

	public function test_fr16_switching_clears_the_forms_cached_responses(): void {
		$this->stubOptions( $this->wpdb );
		$this->seedTransient( $this->wpdb, CacheVersion::transientPrefix( $this->formId ) . 'count' );
		$this->seedTransient( $this->wpdb, CacheVersion::transientPrefix( $this->formId + 1 ) . 'count' );
		$controller = new R( new FormRepository( $this->wpdb ), new FieldPolicies( new FieldPolicyRepository( $this->wpdb ), new Transaction( $this->wpdb ) ), new CacheVersion( $this->wpdb ) );
		$request    = new \WP_REST_Request( 'PUT', '/qonnect/v1/forms/' . $this->formId . '/publish' );
		$request->set_param( 'id', (string) $this->formId );
		$request->set_param( 'published', false );

		self::data( $controller->publish( $request ) );

		self::assertSame( [ CacheVersion::transientPrefix( $this->formId + 1 ) . 'count' ], $this->transientKeys( $this->wpdb ) );
		self::assertSame( 1, ( new CacheVersion( $this->wpdb ) )->current( $this->formId ) );
	}

	public function test_fr16_the_form_list_shows_editors_published_forms_only(): void {
		$all = array_values( self::data( $this->call( 'listForms', [], 'schemaPermission' ) ) );
		self::assertCount( 1, $all, 'Managers see every form' );
		self::assertIsArray( $all[0] );
		self::assertSame(
			[ 'id', 'name', 'published', 'deployed', 'embeddable', 'languages', 'login_warning' ],
			array_keys( $all[0] )
		);
		self::assertFalse( $all[0]['published'] );

		$this->caps = [ 'edit_posts' => true ];
		self::assertSame( [], self::data( $this->call( 'listForms', [], 'schemaPermission' ) ) );
		$this->publishForm();
		$listed = self::data( $this->call( 'listForms', [], 'schemaPermission' ) );
		self::assertSame( [ $this->formId ], array_column( $listed, 'id' ) );
		self::assertStringNotContainsString( 'schema', (string) json_encode( $listed ) );
	}

	public function test_unknown_form_is_404_everywhere(): void {
		foreach ( [ 'schema', 'getPolicies', 'getSettings' ] as $handler ) {
			self::assertError( $this->call( $handler, [ 'id' => '999' ], 'schema' === $handler ? 'schemaPermission' : 'canManage' ), R::E_FORM_NOT_FOUND, 404 );
		}
		self::assertError(
			$this->call(
				'savePolicies',
				[
					'id'       => '999',
					'policies' => [ 'services' => 'allowed' ],
				]
			),
			R::E_FORM_NOT_FOUND,
			404
		);
	}

	// ---- Schema -----------------------------------------------------------------------

	public function test_fr12_schema_lists_every_question_with_paths_labels_warnings_and_policy(): void {
		$data   = self::data( $this->call( 'schema', [], 'schemaPermission' ) );
		$fields = array_column( $data['fields'], null, 'path' );

		self::assertSame( [ 'English (en)', 'Hausa (ha)' ], $data['languages'] );
		self::assertSame( 'household/members', $fields['household/members/member_age']['group_path'] );
		self::assertSame( 'household', $fields['household/size']['group_path'] );
		self::assertSame( 'household/members', $fields['household/members/member_age']['repeat_path'] );
		self::assertNull( $fields['services']['group_path'] );
		self::assertSame( 'Shekaru', $fields['household/members/member_age']['labels']['Hausa (ha)'] );
		self::assertSame( [ 'free_text', 'identifier_name' ], $fields['household/head_name']['privacy_warnings'] );
		self::assertTrue( $fields['household/head_name']['needs_confirmation'] );
		self::assertSame( FieldPolicy::BLOCKED, $fields['household/size']['policy'], 'Default deny' );
		self::assertNull( $fields['thanks']['policy'], 'Notes have no policy' );
		self::assertSame( 0, $data['summary']['shared'] );
		self::assertSame( [], $data['orphaned_policies'] );
		self::assertSame( [ 'anonymous_submissions', 'account_requires_login', 'login_warning' ], array_keys( $data['embed'] ), 'Stored FR-25 access for the Field Selector' );
	}

	public function test_schema_for_editors_lists_blocked_fields_by_name_only(): void {
		$this->savePolicies( [ 'household/size' => 'allowed' ] );
		$this->publishForm();
		$this->caps = [ 'edit_posts' => true ];

		$data  = self::data( $this->call( 'schema', [], 'schemaPermission' ) );
		$named = array_column( $data['fields'], null, 'name' );

		self::assertSame( 'household/size', $named['size']['path'], 'Allowed fields in full' );
		self::assertSame(
			[
				'name'   => 'head_name',
				'policy' => FieldPolicy::BLOCKED,
			],
			$named['head_name']
		);
		self::assertArrayNotHasKey( 'thanks', $named, 'Notes are not listed for editors' );
		self::assertArrayNotHasKey( 'orphaned_policies', $data );
		self::assertArrayNotHasKey( 'summary', $data );
		self::assertArrayNotHasKey( 'embed', $data );
	}

	// ---- Policies ---------------------------------------------------------------------

	public function test_fr12_policies_default_to_blocked(): void {
		$data = self::data( $this->call( 'getPolicies' ) );

		self::assertSame( [ FieldPolicy::BLOCKED ], array_values( array_unique( $data['policies'] ) ) );
		self::assertArrayHasKey( 'household/members/member_sex', $data['policies'] );
	}

	public function test_saving_policies_changes_only_the_listed_fields(): void {
		$data = self::data( $this->savePolicies( [ 'household/size' => 'allowed' ] ) );

		self::assertSame( FieldPolicy::ALLOWED, $data['policies']['household/size'] );
		self::assertSame( FieldPolicy::BLOCKED, $data['policies']['services'] );
		self::assertSame( 1, $data['summary']['shared'] );
		self::assertSame( 0, $data['summary']['sensitive_shared'] );
	}

	public function test_fr14_sensitive_field_without_confirmation_is_rejected_with_its_paths(): void {
		$error = self::assertError( $this->savePolicies( [ 'household/head_name' => 'allowed' ] ), R::E_SENSITIVE_UNCONFIRMED, 400 );

		self::assertSame( [ 'household/head_name' ], ( (array) $error->get_error_data() )['paths'] );
		self::assertSame( FieldPolicy::BLOCKED, self::data( $this->call( 'getPolicies' ) )['policies']['household/head_name'] );
	}

	public function test_fr14_sensitive_field_with_confirmation_is_saved(): void {
		$data = self::data( $this->savePolicies( [ 'household/head_name' => 'allowed' ], [ 'household/head_name' ] ) );

		self::assertSame( FieldPolicy::ALLOWED, $data['policies']['household/head_name'] );
		self::assertSame( 1, $data['summary']['sensitive_shared'] );
	}

	/**
	 * @return array<string, array{0: mixed, 1: string}>
	 */
	public static function badPolicies(): array {
		return [
			'unknown field'   => [ [ 'nope' => 'allowed' ], R::E_UNKNOWN_FIELD ],
			'invalid value'   => [ [ 'services' => 'public' ], R::E_POLICY_INVALID ],
			'masked'          => [ [ 'services' => 'masked' ], R::E_POLICY_INVALID ],
			'not an object'   => [ [ 'services', 'household/size' ], R::E_POLICIES_INVALID ],
			'empty'           => [ [], R::E_POLICIES_INVALID ],
			'not even a list' => [ 'allowed', R::E_POLICIES_INVALID ],
		];
	}

	/**
	 * @dataProvider badPolicies
	 * @param mixed $policies
	 */
	public function test_invalid_policies_are_rejected( $policies, string $code ): void {
		self::assertError( $this->call( 'savePolicies', [ 'policies' => $policies ] ), $code, 400 );
		self::assertArrayNotHasKey( 'wp_qonnect_field_policies', $this->wpdb->rows );
	}

	public function test_orphaned_policies_are_reported(): void {
		( new FieldPolicyRepository( $this->wpdb ) )->set( $this->formId, [ 'removed_question' => FieldPolicy::ALLOWED ] );
		( new FieldPolicyRepository( $this->wpdb ) )->orphanMissing( $this->formId, [] );

		$data = self::data( $this->call( 'getPolicies' ) );

		self::assertSame( 'removed_question', $data['orphaned_policies'][0]['path'] );
		self::assertSame( FieldPolicy::ALLOWED, $data['orphaned_policies'][0]['policy'] );
		self::assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', (string) $data['orphaned_policies'][0]['orphaned_at'] );
		self::assertArrayNotHasKey( 'removed_question', $data['policies'] );
	}

	// ---- Settings ---------------------------------------------------------------------

	public function test_fr15_settings_have_defaults_and_options(): void {
		$data = self::data( $this->call( 'getSettings' ) );

		self::assertSame(
			[
				'label_language' => null,
				'date_format'    => 'site',
				'number_format'  => 'site',
				'min_group_size' => 5,
				'aggregate_only' => false,
				'sync_interval'  => 'hourly',
			],
			$data['settings']
		);
		self::assertSame( [ 'English (en)', 'Hausa (ha)' ], $data['options']['label_language'] );
	}

	public function test_fr15_settings_save_only_the_keys_sent(): void {
		self::data( $this->call( 'saveSettings', [ 'label_language' => 'Hausa (ha)' ] ) );

		$data = self::data( $this->call( 'saveSettings', [ 'date_format' => 'j F Y' ] ) );

		self::assertSame( 'Hausa (ha)', $data['settings']['label_language'] );
		self::assertSame( 'j F Y', $data['settings']['date_format'] );
	}

	public function test_invalid_setting_reports_which_and_the_allowed_values(): void {
		$error = self::assertError( $this->call( 'saveSettings', [ 'number_format' => 'roman' ] ), R::E_SETTING_INVALID, 400 );

		$data = (array) $error->get_error_data();
		self::assertSame( 'number_format', $data['setting'] );
		self::assertContains( 'comma_dot', $data['allowed'] );
		$error = self::assertError( $this->call( 'saveSettings', [ 'sync_interval' => 'every_second' ] ), R::E_SETTING_INVALID, 400 );
		self::assertSame( [ 'qonnect_15min', 'qonnect_30min', 'hourly', 'qonnect_6h', 'twicedaily', 'daily' ], ( (array) $error->get_error_data() )['allowed'] );
	}

	public function test_fr30_saving_a_sync_interval_moves_the_connections_event_at_once(): void {
		$this->caps      = [ 'qonnect_manage' => true ];
		$this->scheduler = new Scheduler();
		Functions\when( 'wp_get_scheduled_event' )->justReturn( false );
		Functions\when( 'wp_clear_scheduled_hook' )->justReturn( 0 );
		Functions\expect( 'wp_schedule_event' )->once()->with( \Mockery::type( 'int' ), 'qonnect_6h', Scheduler::SYNC_HOOK, [ 1 ] );

		$response = $this->call( 'saveSettings', [ 'sync_interval' => 'qonnect_6h' ] );

		self::assertInstanceOf( \WP_REST_Response::class, $response );
		$data = (array) $response->get_data();
		self::assertSame( 'qonnect_6h', $data['settings']['sync_interval'] );
		self::assertSame( [ 'qonnect_15min', 'qonnect_30min', 'hourly', 'qonnect_6h', 'twicedaily', 'daily' ], $data['options']['sync_interval'] );
	}

	public function test_other_settings_leave_the_schedule_alone(): void {
		$this->caps      = [ 'qonnect_manage' => true ];
		$this->scheduler = new Scheduler();
		Functions\expect( 'wp_schedule_event' )->never();

		self::assertInstanceOf( \WP_REST_Response::class, $this->call( 'saveSettings', [ 'date_format' => 'j F Y' ] ) );
	}
}
