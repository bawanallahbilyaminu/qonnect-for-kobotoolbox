<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Sync;

use Qonnect\Kobo\Connections\ConnectionRepository;
use Qonnect\Kobo\Connections\TokenCipher;
use Qonnect\Kobo\Database\Transaction;
use Qonnect\Kobo\Forms\FieldPolicies;
use Qonnect\Kobo\Forms\FieldPolicyRepository;
use Qonnect\Kobo\Forms\Form;
use Qonnect\Kobo\Forms\FormRepository;
use Qonnect\Kobo\Kobo\ClientFactory;
use Qonnect\Kobo\Kobo\Http\HttpTransport;
use Qonnect\Kobo\Kobo\Http\ServerUrlPolicy;
use Qonnect\Kobo\Privacy\Policy;
use Qonnect\Kobo\Store\SubmissionRepository;
use Qonnect\Kobo\Support\CacheVersion;
use Qonnect\Kobo\Sync\FormClient;
use Qonnect\Kobo\Sync\Puller;
use Qonnect\Kobo\Sync\Reconciler;
use Qonnect\Kobo\Sync\RequestBudget;
use Qonnect\Kobo\Sync\SyncRunner;
use Qonnect\Kobo\Sync\SyncStateRepository;
use Qonnect\Kobo\Sync\Upserter;
use Qonnect\Kobo\Tests\Support\FakeResolver;
use Qonnect\Kobo\Tests\Support\FixedClock;
use Qonnect\Kobo\Tests\Support\FixtureForms as F;
use Qonnect\Kobo\Tests\Support\InMemoryOptions;
use Qonnect\Kobo\Tests\Support\InMemoryWpdb;
use Qonnect\Kobo\Tests\Support\InProcessTransport;
use Qonnect\Kobo\Tests\Support\RecordingLogger;
use Qonnect\Kobo\Tests\Unit\TestCase;
use Qonnect\Kobo\Tools\MockKobo\MockKoboServer;

/**
 * The sync wired to InMemoryWpdb and the mock Kobo server (in process, no
 * sockets). Synthetic fixtures only.
 */
abstract class SyncTestCase extends TestCase {

	use InMemoryOptions;

	protected const TOKEN       = 'Sy7Nq2Wk9Lp4Rv6Tn3Bx8Mc5';
	protected const SERVER      = 'https://mock-kobo.test';
	protected const SUBMISSIONS = 'wp_qonnect_submissions';
	protected const VALUES      = 'wp_qonnect_submission_values';
	protected const SIMPLE      = 'aSimpleFixture00000001';

	protected InMemoryWpdb $wpdb;
	protected InProcessTransport $http;
	protected RecordingLogger $log;
	protected FakeResolver $resolver;
	protected ConnectionRepository $connections;
	protected FormRepository $forms;
	protected FieldPolicyRepository $policyRows;
	protected SubmissionRepository $submissions;
	protected SyncStateRepository $states;
	protected Upserter $upserter;
	protected int $connectionId = 0;
	protected FixedClock $clock;

	/**
	 * Temporary fixture directories to remove.
	 *
	 * @var string[]
	 */
	private array $tempDirs = [];

	protected function setUp(): void {
		parent::setUp();
		if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
			self::markTestSkipped( 'sodium is not available in this PHP build.' );
		}
		$this->wpdb        = new InMemoryWpdb();
		$this->http        = new InProcessTransport();
		$this->log         = new RecordingLogger();
		$this->resolver    = new FakeResolver();
		$this->connections = new ConnectionRepository( $this->wpdb, TokenCipher::fromSalts( 'synthetic-auth-key-sync-0123456789abcdef', 'synthetic-salt-sync-0123456789abcdef' ) );
		$this->forms       = new FormRepository( $this->wpdb );
		$this->policyRows  = new FieldPolicyRepository( $this->wpdb );
		$this->submissions = new SubmissionRepository( $this->wpdb, new Policy(), new Transaction( $this->wpdb ) );
		$this->states      = new SyncStateRepository( $this->wpdb );
		$this->upserter    = new Upserter( $this->submissions, $this->states, new Policy(), new Transaction( $this->wpdb ), new CacheVersion( $this->wpdb ) );
		$this->stubOptions( $this->wpdb );
		$this->clock        = new FixedClock();
		$this->connectionId = (int) $this->connections->create( 'Sandbox', self::SERVER, self::TOKEN, 'synthetic_user' )->id();
	}

	protected function tearDown(): void {
		foreach ( $this->tempDirs as $dir ) {
			self::removeDir( $dir );
		}
		parent::tearDown();
	}

	protected function formClient( ?HttpTransport $http = null ): FormClient {
		return new FormClient( $this->connections, new ClientFactory( $http ?? $this->http, $this->log ), new ServerUrlPolicy( $this->resolver, false ) );
	}

	protected function puller( int $pageSize = Puller::PAGE_SIZE, ?HttpTransport $http = null ): Puller {
		return new Puller(
			$this->states,
			new FieldPolicies( $this->policyRows, new Transaction( $this->wpdb ) ),
			$this->formClient( $http ),
			$this->upserter,
			$this->log,
			$pageSize
		);
	}

	protected function reconciler( int $pageSize = Reconciler::PAGE_SIZE, ?HttpTransport $http = null ): Reconciler {
		return new Reconciler( $this->formClient( $http ), $this->submissions, $this->states, $this->puller( Puller::PAGE_SIZE, $http ), new CacheVersion( $this->wpdb ), $this->clock, $this->log, $pageSize );
	}

	protected function runner( ?HttpTransport $http = null, int $budget = RequestBudget::DEFAULT, int $pageSize = Puller::PAGE_SIZE ): SyncRunner {
		return new SyncRunner(
			$this->forms,
			$this->connections,
			$this->states,
			$this->puller( $pageSize, $http ),
			$this->reconciler( Reconciler::PAGE_SIZE, $http ),
			$this->clock,
			$this->log,
			static fn(): RequestBudget => new RequestBudget( $budget )
		);
	}

	/**
	 * Data requests made, with their decoded query parameters.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	protected function dataQueries(): array {
		$out = [];
		foreach ( $this->http->requests as $request ) {
			if ( false !== strpos( $request['url'], '/data/' ) ) {
				parse_str( (string) parse_url( $request['url'], PHP_URL_QUERY ), $query );
				$out[] = $query;
			}
		}
		return $out;
	}

	/**
	 * Kobo ids stored for a form, sorted.
	 *
	 * @return int[]
	 */
	protected function storedIds( Form $form ): array {
		$ids = array_map( 'intval', array_column( $this->rows( $form ), 'kobo_id' ) );
		sort( $ids );
		return $ids;
	}

	/**
	 * Registers a fixture form and shares the given paths.
	 *
	 * @param string[] $shared Shared paths.
	 */
	protected function register( string $uid, array $shared ): Form {
		if ( self::SIMPLE === $uid ) {
			$schema = [ 'fields' => self::simpleFields() ];
		} else {
			$schema = F::form( $uid )->schema();
		}
		[ $form ] = $this->forms->save( $this->connectionId, $uid, $uid, $uid, null, $schema, 'v1' );
		$this->share( $form, $shared );
		return $form;
	}

	/**
	 * Sets exactly these paths to Allowed, every other stored policy to Blocked.
	 *
	 * @param string[] $shared Shared paths.
	 */
	protected function share( Form $form, array $shared ): void {
		$changes = [];
		foreach ( $form->fields() as $field ) {
			if ( $field->hasValue() ) {
				$changes[ $field->path() ] = in_array( $field->path(), $shared, true ) ? 'allowed' : 'blocked';
			}
		}
		$this->policyRows->set( $form->id(), $changes );
	}

	/**
	 * Stored rows of a form.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	protected function rows( Form $form ): array {
		return array_values( array_filter( $this->wpdb->rows[ self::SUBMISSIONS ] ?? [], static fn( array $r ): bool => $form->id() === $r['form_id'] ) );
	}

	/**
	 * Everything the plugin wrote, as one string (for "never stored" checks).
	 */
	protected function storedText(): string {
		return (string) json_encode( $this->wpdb->rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	/**
	 * A copy of tests/fixtures/kobo whose data for $uid is $records, served
	 * through a fresh transport.
	 *
	 * @param array<int, array<string, mixed>> $records Records.
	 */
	protected function serveRecords( string $uid, array $records ): InProcessTransport {
		$dir = sys_get_temp_dir() . '/qonnect-sync-fixtures-' . bin2hex( random_bytes( 6 ) );
		self::copyDir( dirname( __DIR__, 3 ) . '/fixtures/kobo', $dir );
		file_put_contents( $dir . '/data/' . $uid . '.json', (string) json_encode( $records ) );
		$this->tempDirs[] = $dir;
		$this->http       = new InProcessTransport( new MockKoboServer( $dir ) );
		return $this->http;
	}

	/**
	 * A grouped-form record with the given id and time.
	 *
	 * @return array<string, mixed>
	 */
	protected static function groupedRecord( int $id, string $time, string $size = '3' ): array {
		$record                     = F::records( F::GROUPED )[0];
		$record['_id']              = $id;
		$record['_uuid']            = sprintf( '6f0c2a1e-0000-4000-8000-%012d', $id );
		$record['_submission_time'] = $time;
		$record['household/size']   = $size;
		return $record;
	}

	/**
	 * Fields of the generated simple form (aSimpleFixture00000001).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function simpleFields(): array {
		$asset  = F::json( 'assets/' . self::SIMPLE . '.json' );
		$fields = ( new \Qonnect\Kobo\Kobo\SchemaParser() )->parse( (array) $asset['content'] );
		return array_map( static fn( $f ): array => $f->toArray(), $fields );
	}

	private static function copyDir( string $from, string $to ): void {
		mkdir( $to, 0700, true );
		foreach ( (array) scandir( $from ) as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			is_dir( $from . '/' . $item ) ? self::copyDir( $from . '/' . $item, $to . '/' . $item ) : copy( $from . '/' . $item, $to . '/' . $item );
		}
	}

	private static function removeDir( string $dir ): void {
		foreach ( (array) scandir( $dir ) as $item ) {
			if ( '.' !== $item && '..' !== $item ) {
				is_dir( $dir . '/' . $item ) ? self::removeDir( $dir . '/' . $item ) : unlink( $dir . '/' . $item );
			}
		}
		@rmdir( $dir );
	}
}
