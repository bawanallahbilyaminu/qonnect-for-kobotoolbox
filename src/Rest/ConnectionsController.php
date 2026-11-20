<?php
/**
 * REST routes for Kobo connections.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Rest;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Connections\CipherException;
use Qonnect\Kobo\Connections\CipherUnavailable;
use Qonnect\Kobo\Connections\Connection;
use Qonnect\Kobo\Connections\ConnectionNotSaved;
use Qonnect\Kobo\Connections\ConnectionRemover;
use Qonnect\Kobo\Connections\ConnectionRepository;
use Qonnect\Kobo\Connections\EnteredTokenSource;
use Qonnect\Kobo\Connections\TokenSource;
use Qonnect\Kobo\Kobo\ClientFactory;
use Qonnect\Kobo\Kobo\Exceptions\AuthException;
use Qonnect\Kobo\Kobo\Exceptions\KoboException;
use Qonnect\Kobo\Kobo\Exceptions\TokenUnreadableException;
use Qonnect\Kobo\Kobo\Http\ServerUrlPolicy;

/**
 * /qonnect/v1/connections (FR-01, FR-02, FR-03, FR-05; SEC-02, SEC-08, SEC-13).
 *
 *   GET    /connections                    list
 *   POST   /connections                    create {name, server_url, token}
 *   PATCH  /connections/{id}               rename {name}
 *   DELETE /connections/{id}               delete
 *   PUT    /connections/{id}/credentials   replace {server_url, token}
 *   POST   /connections/{id}/verify        check the stored token with Kobo
 *
 * Every route needs qonnect_manage and a valid wp_rest nonce. Tokens are
 * checked with GET /me/ before they are saved and never appear in any
 * response or error. Errors are WP_Error with the stable codes below.
 */
final class ConnectionsController extends RestController {

	/**
	 * Longest connection name.
	 */
	public const NAME_MAX = 100;

	/**
	 * Longest token accepted (Kobo tokens are 40 characters).
	 */
	public const TOKEN_MAX = 255;

	/**
	 * Connection storage.
	 *
	 * @var ConnectionRepository
	 */
	private ConnectionRepository $repository;

	/**
	 * Kobo client factory.
	 *
	 * @var ClientFactory
	 */
	private ClientFactory $clients;

	/**
	 * FR-05 cascade.
	 *
	 * @var ConnectionRemover
	 */
	private ConnectionRemover $remover;

	/**
	 * Constructor.
	 *
	 * @param ConnectionRepository $repository Connection storage.
	 * @param ClientFactory        $clients    Kobo client factory.
	 * @param ServerUrlPolicy      $urls       Server URL guard.
	 * @param ConnectionRemover    $remover    Deletes a connection with its forms and policies.
	 */
	public function __construct( ConnectionRepository $repository, ClientFactory $clients, ServerUrlPolicy $urls, ConnectionRemover $remover ) {
		$this->repository = $repository;
		$this->clients    = $clients;
		$this->urls       = $urls;
		$this->remover    = $remover;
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
	 * Registers the routes. Runs on rest_api_init.
	 */
	public function registerRoutes(): void {
		$id = '(?P<id>\d+)';

		register_rest_route(
			self::NAMESPACE,
			'/connections',
			[
				[
					'methods'             => 'GET',
					'callback'            => [ $this, 'list' ],
					'permission_callback' => [ $this, 'canManage' ],
				],
				[
					'methods'             => 'POST',
					'callback'            => [ $this, 'create' ],
					'permission_callback' => [ $this, 'canManage' ],
					'args'                => self::args( [ 'name', 'server_url', 'token' ] ),
				],
			]
		);
		register_rest_route(
			self::NAMESPACE,
			'/connections/' . $id,
			[
				[
					'methods'             => 'POST, PUT, PATCH',
					'callback'            => [ $this, 'rename' ],
					'permission_callback' => [ $this, 'canManage' ],
					'args'                => self::args( [ 'name' ] ),
				],
				[
					'methods'             => 'DELETE',
					'callback'            => [ $this, 'delete' ],
					'permission_callback' => [ $this, 'canManage' ],
				],
			]
		);
		register_rest_route(
			self::NAMESPACE,
			'/connections/' . $id . '/credentials',
			[
				[
					'methods'             => 'POST, PUT',
					'callback'            => [ $this, 'replaceCredentials' ],
					'permission_callback' => [ $this, 'canManage' ],
					'args'                => self::args( [ 'server_url', 'token' ] ),
				],
			]
		);
		register_rest_route(
			self::NAMESPACE,
			'/connections/' . $id . '/verify',
			[
				[
					'methods'             => 'POST',
					'callback'            => [ $this, 'verify' ],
					'permission_callback' => [ $this, 'canManage' ],
				],
			]
		);
	}

	/**
	 * GET /connections. Re-checks that each stored token still decrypts, so a
	 * salt change shows up as needs_reauth without calling Kobo.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request (no parameters).
	 */
	public function list( \WP_REST_Request $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- REST callback signature.
		$out = [];
		foreach ( $this->repository->all() as $connection ) {
			try {
				$connection = $this->repository->verifyToken( $connection );
			} catch ( CipherUnavailable $e ) {
				unset( $e ); // Shown as stored; the Status page reports the site problem.
			}
			$out[] = self::present( $connection );
		}
		return new \WP_REST_Response( $out, 200 );
	}

	/**
	 * POST /connections: validates the token with Kobo, then saves it encrypted.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create( \WP_REST_Request $request ) {
		$name = self::name( $request->get_param( 'name' ) );
		if ( $name instanceof \WP_Error ) {
			return $name;
		}
		$url = $this->serverUrl( $request->get_param( 'server_url' ) );
		if ( $url instanceof \WP_Error ) {
			return $url;
		}
		$token = self::token( $request->get_param( 'token' ) );
		if ( $token instanceof \WP_Error ) {
			return $token;
		}

		$username = $this->confirmEnteredToken( $name, $url, $token );
		if ( $username instanceof \WP_Error ) {
			return $username;
		}

		try {
			$connection = $this->repository->create( $name, $url, $token, $username );
		} catch ( CipherException $e ) {
			return self::encryptionUnavailable();
		} catch ( ConnectionNotSaved $e ) {
			return self::saveFailed();
		}
		return new \WP_REST_Response( self::present( $connection ), 201 );
	}

	/**
	 * PATCH /connections/{id}: renames.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function rename( \WP_REST_Request $request ) {
		$id = (int) $request->get_param( 'id' );
		if ( null === $this->repository->find( $id ) ) {
			return self::connectionNotFound();
		}
		$name = self::name( $request->get_param( 'name' ) );
		if ( $name instanceof \WP_Error ) {
			return $name;
		}
		try {
			$connection = $this->repository->rename( $id, $name );
		} catch ( ConnectionNotSaved $e ) {
			return self::saveFailed();
		}
		return null === $connection ? self::connectionNotFound() : new \WP_REST_Response( self::present( $connection ), 200 );
	}

	/**
	 * PUT /connections/{id}/credentials: re-entry after needs_reauth or a move
	 * to another server. The new token is checked with Kobo first; on failure
	 * the stored connection is left as it was.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function replaceCredentials( \WP_REST_Request $request ) {
		$id       = (int) $request->get_param( 'id' );
		$existing = $this->repository->find( $id );
		if ( null === $existing ) {
			return self::connectionNotFound();
		}
		$url = $this->serverUrl( $request->get_param( 'server_url' ) );
		if ( $url instanceof \WP_Error ) {
			return $url;
		}
		$token = self::token( $request->get_param( 'token' ) );
		if ( $token instanceof \WP_Error ) {
			return $token;
		}

		$username = $this->confirmEnteredToken( $existing->name(), $url, $token );
		if ( $username instanceof \WP_Error ) {
			return $username;
		}

		try {
			$connection = $this->repository->replaceCredentials( $id, $url, $token, $username );
		} catch ( CipherException $e ) {
			return self::encryptionUnavailable();
		} catch ( ConnectionNotSaved $e ) {
			return self::saveFailed();
		}
		return null === $connection ? self::connectionNotFound() : new \WP_REST_Response( self::present( $connection ), 200 );
	}

	/**
	 * DELETE /connections/{id}: deletes the connection with its forms, field
	 * policies and synced submissions in one transaction, then clears the
	 * forms' cached responses (FR-05).
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete( \WP_REST_Request $request ) {
		$id = (int) $request->get_param( 'id' );
		/**
		 * A connection is about to be deleted, while its token still exists
		 * (another plugin can clean up what it set up elsewhere). Returns
		 * warnings for the admin, as plain text.
		 *
		 * @param string[] $warnings     Warnings so far.
		 * @param int      $connectionId Connection id.
		 */
		$warnings = apply_filters( 'qonnect_connection_deleting', [], $id );
		$warnings = is_array( $warnings ) ? array_values( array_filter( $warnings, 'is_string' ) ) : [];
		try {
			$removed = $this->remover->remove( $id );
		} catch ( ConnectionNotSaved $e ) {
			return self::saveFailed();
		}
		if ( null === $removed ) {
			return self::connectionNotFound();
		}
		return new \WP_REST_Response(
			[
				'deleted'             => true,
				'id'                  => $id,
				'forms_deleted'       => $removed['forms'],
				'policies_deleted'    => $removed['policies'],
				'submissions_deleted' => $removed['submissions'],
				'warnings'            => $warnings,
			],
			200
		);
	}

	/**
	 * POST /connections/{id}/verify: asks Kobo who owns the stored token.
	 * Success refreshes the username and sets active; an unreadable token or
	 * one Kobo rejects leaves the connection needs_reauth.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function verify( \WP_REST_Request $request ) {
		$id         = (int) $request->get_param( 'id' );
		$connection = $this->repository->find( $id );
		if ( null === $connection ) {
			return self::connectionNotFound();
		}
		// DNS may have changed since the URL was saved.
		$url = $this->serverUrl( $connection->serverUrl() );
		if ( $url instanceof \WP_Error ) {
			return $url;
		}

		try {
			$username = $this->clients->make( $connection, $this->repository )->whoAmI();
		} catch ( TokenUnreadableException $e ) {
			$fresh = $this->repository->find( $id ) ?? $connection;
			if ( ! $fresh->needsReauth() ) {
				return self::encryptionUnavailable();
			}
			return self::error(
				self::E_NEEDS_REAUTH,
				__( 'The saved token can no longer be read. Enter the token again.', 'qonnect-for-kobotoolbox' ),
				409,
				[ 'connection' => self::present( $fresh ) ]
			);
		} catch ( AuthException $e ) {
			try {
				$this->repository->markNeedsReauth( $id );
			} catch ( ConnectionNotSaved $notSaved ) {
				unset( $notSaved ); // The error below still tells the admin what to do.
			}
			return self::error(
				self::E_INVALID_TOKEN,
				self::invalidTokenMessage(),
				400,
				[ 'connection' => self::present( $this->repository->find( $id ) ?? $connection ) ]
			);
		} catch ( KoboException $e ) {
			return self::koboError( $e, $connection->serverUrl() );
		} catch ( \InvalidArgumentException $e ) {
			return self::error( self::E_URL_INVALID, __( 'The saved server address is not valid.', 'qonnect-for-kobotoolbox' ), 400 );
		}

		try {
			$updated = $this->repository->confirmUsername( $id, $username );
		} catch ( ConnectionNotSaved $e ) {
			return self::saveFailed();
		}
		return null === $updated ? self::connectionNotFound() : new \WP_REST_Response( self::present( $updated ), 200 );
	}

	/**
	 * Checks an entered token with GET /me/ before anything is saved.
	 *
	 * @param string $name  Connection name.
	 * @param string $url   Canonical server URL.
	 * @param string $token Entered token.
	 * @return string|\WP_Error Kobo username.
	 */
	private function confirmEnteredToken( string $name, string $url, #[\SensitiveParameter] string $token ) {
		$unsaved = new Connection( null, $name, $url, '' );
		return $this->whoAmI( $unsaved, new EnteredTokenSource( $token ) );
	}

	/**
	 * GET /me/ mapped to a username or a WP_Error.
	 *
	 * @param Connection  $connection Connection.
	 * @param TokenSource $tokens     Token source.
	 * @return string|\WP_Error
	 */
	private function whoAmI( Connection $connection, TokenSource $tokens ) {
		try {
			return $this->clients->make( $connection, $tokens )->whoAmI();
		} catch ( KoboException $e ) {
			return self::koboError( $e, $connection->serverUrl() );
		} catch ( \InvalidArgumentException $e ) {
			return self::error( self::E_URL_INVALID, __( 'The server address is not valid.', 'qonnect-for-kobotoolbox' ), 400 );
		}
	}

	/**
	 * Validated, sanitized connection name.
	 *
	 * @param mixed $value Request value.
	 * @return string|\WP_Error
	 */
	private static function name( $value ) {
		$name = is_string( $value ) ? sanitize_text_field( $value ) : '';
		if ( '' === $name ) {
			return self::error( self::E_NAME_REQUIRED, __( 'Enter a name for this connection.', 'qonnect-for-kobotoolbox' ), 400 );
		}
		if ( mb_strlen( $name ) > self::NAME_MAX ) {
			/* translators: %d: maximum number of characters. */
			return self::error( self::E_NAME_TOO_LONG, sprintf( __( 'The name can be at most %d characters.', 'qonnect-for-kobotoolbox' ), self::NAME_MAX ), 400 );
		}
		return $name;
	}

	/**
	 * Validated token: printable ASCII without spaces. Never sanitized in a
	 * way that could change it, and never echoed back.
	 *
	 * @param mixed $value Request value.
	 * @return string|\WP_Error
	 */
	private static function token( #[\SensitiveParameter] $value ) {
		$token = is_string( $value ) ? trim( $value ) : '';
		if ( '' === $token ) {
			return self::error( self::E_TOKEN_REQUIRED, __( 'Paste your Kobo API token.', 'qonnect-for-kobotoolbox' ), 400 );
		}
		if ( strlen( $token ) > self::TOKEN_MAX || 1 === preg_match( '/[^\x21-\x7E]/', $token ) ) {
			return self::error( self::E_TOKEN_MALFORMED, __( 'That does not look like a Kobo API token. Copy it again from your Kobo account settings.', 'qonnect-for-kobotoolbox' ), 400 );
		}
		return $token;
	}

	/**
	 * Public shape of a connection: never the token, its ciphertext or the
	 * other secrets (SEC-02).
	 *
	 * @param Connection $connection Connection.
	 * @return array<string, mixed>
	 */
	public static function present( Connection $connection ): array {
		return [
			'id'            => $connection->id(),
			'name'          => $connection->name(),
			'server_url'    => $connection->serverUrl(),
			'kobo_username' => $connection->koboUsername(),
			'status'        => $connection->status(),
			'created_at'    => self::iso( $connection->createdAt() ),
			'updated_at'    => self::iso( $connection->updatedAt() ),
			// When Kobo last confirmed the token: create, re-entry or verify.
			'verified_at'   => self::iso( $connection->verifiedAt() ),
		];
	}

	/**
	 * Route argument descriptions. Values are validated in the handlers so
	 * every failure carries one of this controller's error codes.
	 *
	 * @param string[] $names Argument names.
	 * @return array<string, array<string, mixed>>
	 */
	private static function args( array $names ): array {
		$all = [
			'name'       => [ 'description' => __( 'Display name for the connection.', 'qonnect-for-kobotoolbox' ) ],
			'server_url' => [ 'description' => __( 'Kobo server address, e.g. https://kf.kobotoolbox.org.', 'qonnect-for-kobotoolbox' ) ],
			'token'      => [ 'description' => __( 'Kobo API token. Stored encrypted and never returned.', 'qonnect-for-kobotoolbox' ) ],
		];
		return array_intersect_key( $all, array_flip( $names ) );
	}
}
