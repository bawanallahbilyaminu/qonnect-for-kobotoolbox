<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Rest;

use Brain\Monkey\Functions;
use Qonnect\Kobo\Database\Transaction;
use Qonnect\Kobo\Forms\FieldPolicies;
use Qonnect\Kobo\Rest\PrivacyController as P;
use Qonnect\Kobo\Support\Capabilities;
use Qonnect\Kobo\Tests\Support\FixtureForms as F;
use Qonnect\Kobo\Tests\Unit\Sync\SyncTestCase;

/**
 * GET /privacy (FR-54; SEC-08): per form, what is stored, what is shared,
 * what is public, and which shared fields may hold personal data, with no
 * answers in the response.
 */
final class PrivacyControllerTest extends SyncTestCase {

	private const NONCE = 'good-nonce';

	/** @var array<string, bool> */
	private array $caps = [ Capabilities::MANAGE => true ];

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'current_user_can' )->alias( fn( string $cap ): bool => $this->caps[ $cap ] ?? false );
		Functions\when( 'wp_verify_nonce' )->alias( static fn( $nonce, $action ) => self::NONCE === $nonce && 'wp_rest' === $action ? 1 : false );
		Functions\when( 'rest_authorization_required_code' )->justReturn( 403 );
	}

	/**
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function call() {
		$controller = new P( $this->forms, new FieldPolicies( $this->policyRows, new Transaction( $this->wpdb ) ), $this->submissions, $this->states );
		$request    = new \WP_REST_Request( 'GET', '/qonnect/v1/privacy' );
		$request->set_header( 'X-WP-Nonce', self::NONCE );
		$allowed = $controller->canManage( $request );
		return true === $allowed ? $controller->summary( $request ) : $allowed;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function body(): array {
		$response = $this->call();
		self::assertInstanceOf( \WP_REST_Response::class, $response );
		return (array) json_decode( (string) json_encode( $response->get_data() ), true );
	}

	public function test_fr54_per_form_stored_shared_public_and_sensitive_fields(): void {
		$geo     = $this->register( F::GEO, [ 'site_name', 'location', 'status' ] );
		$grouped = $this->register( F::GROUPED, [ 'household/size' ] );
		$this->runner()->manual( $geo->id() );
		$this->forms->setPublished( $geo->id(), true );

		$forms = array_column( $this->body()['forms'], null, 'form_id' );

		$summary = $forms[ $geo->id() ];
		self::assertTrue( $summary['published'] );
		self::assertSame( 3, $summary['submissions'] );
		self::assertNotNull( $summary['last_synced_at'] );
		self::assertTrue( $summary['location'] );
		self::assertSame( 7, $summary['value_fields'] );
		self::assertSame( [ 'location', 'site_name', 'status' ], array_column( $summary['shared_fields'], 'path' ) );
		$shared = array_column( $summary['shared_fields'], null, 'path' );
		self::assertTrue( $shared['location']['sensitive'] );
		self::assertSame( [ 'location' ], $shared['location']['warnings'] );
		self::assertTrue( $shared['site_name']['sensitive'], 'Free text may hold names' );
		self::assertFalse( $shared['status']['sensitive'] );
		self::assertSame( 'Site name', $shared['site_name']['label'] );
		self::assertSame( [ 'location', 'site_name', 'status' ], array_column( $summary['stored_fields'], 'path' ), 'What the stored rows were written with' );

		$other = $forms[ $grouped->id() ];
		self::assertFalse( $other['published'] );
		self::assertSame( 0, $other['submissions'] );
		self::assertSame( [], $other['stored_fields'], 'Never synced' );
		self::assertNull( $other['last_synced_at'] );

		self::assertStringNotContainsString( 'Synthetic', (string) json_encode( $this->body() ), 'No answers, only names and counts' );
	}

	public function test_a_field_blocked_since_the_sync_is_stored_but_no_longer_shared(): void {
		$geo = $this->register( F::GEO, [ 'site_name', 'status' ] );
		$this->runner()->manual( $geo->id() );
		$this->share( $geo, [ 'status' ] );

		$summary = $this->body()['forms'][0];
		self::assertSame( [ 'status' ], array_column( $summary['shared_fields'], 'path' ) );
		self::assertSame( [ 'site_name', 'status' ], array_column( $summary['stored_fields'], 'path' ), 'Until the next sync purges it' );
	}

	public function test_sec08_needs_manage(): void {
		$this->caps = [ 'edit_posts' => true ];
		$error      = $this->call();
		self::assertInstanceOf( \WP_Error::class, $error );
		self::assertSame( P::E_FORBIDDEN, $error->get_error_code() );
	}
}
