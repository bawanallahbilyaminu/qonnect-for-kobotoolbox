<?php
/**
 * REST routes for Kobo form discovery and import.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Rest;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Connections\Connection;
use Qonnect\Kobo\Connections\ConnectionNotSaved;
use Qonnect\Kobo\Connections\ConnectionRepository;
use Qonnect\Kobo\Forms\EmbedAccess;
use Qonnect\Kobo\Forms\Field;
use Qonnect\Kobo\Forms\Form;
use Qonnect\Kobo\Forms\FormImporter;
use Qonnect\Kobo\Forms\FormNotImportable;
use Qonnect\Kobo\Forms\FormNotSaved;
use Qonnect\Kobo\Forms\FormRepository;
use Qonnect\Kobo\Kobo\Client;
use Qonnect\Kobo\Kobo\ClientFactory;
use Qonnect\Kobo\Kobo\Dto\Asset;
use Qonnect\Kobo\Kobo\Exceptions\AuthException;
use Qonnect\Kobo\Kobo\Exceptions\KoboException;
use Qonnect\Kobo\Kobo\Exceptions\NotFoundException;
use Qonnect\Kobo\Kobo\Exceptions\TokenUnreadableException;
use Qonnect\Kobo\Kobo\Http\ServerUrlPolicy;

/**
 * Form discovery and import (FR-10, FR-11, FR-12, FR-14, FR-25).
 *
 *   GET  /connections/{id}/assets?page=&per_page=   the connection's Kobo surveys,
 *                                                   each with its FR-25 login warning
 *   POST /forms {connection_id, asset_uid}          register (or refresh) a form
 *
 * Same rules as the connection routes: qonnect_manage plus a wp_rest nonce,
 * stable error codes, no token in any response. Both routes call Kobo, so
 * they re-check the saved server URL first (SEC-13).
 */
final class FormsController extends RestController {

	public const PER_PAGE_DEFAULT = 25;
	public const PER_PAGE_MAX     = 100;

	public const E_ASSET_UID_INVALID  = 'qonnect_asset_uid_invalid';
	public const E_ASSET_NOT_FOUND    = 'qonnect_asset_not_found';
	public const E_NOT_A_FORM         = 'qonnect_not_a_form';
	public const E_FORM_NOT_DEPLOYED  = 'qonnect_form_not_deployed';
	public const E_CONNECTION_INVALID = 'qonnect_connection_id_invalid';

	/**
	 * Connection storage (also the token source).
	 *
	 * @var ConnectionRepository
	 */
	private ConnectionRepository $connections;

	/**
	 * Form storage.
	 *
	 * @var FormRepository
	 */
	private FormRepository $forms;

	/**
	 * Form importer.
	 *
	 * @var FormImporter
	 */
	private FormImporter $importer;

	/**
	 * Kobo client factory.
	 *
	 * @var ClientFactory
	 */
	private ClientFactory $clients;

	/**
	 * Constructor.
	 *
	 * @param ConnectionRepository $connections Connection storage.
	 * @param FormRepository       $forms       Form storage.
	 * @param FormImporter         $importer    Form importer.
	 * @param ClientFactory        $clients     Kobo client factory.
	 * @param ServerUrlPolicy      $urls        Server URL guard.
	 */
	public function __construct( ConnectionRepository $connections, FormRepository $forms, FormImporter $importer, ClientFactory $clients, ServerUrlPolicy $urls ) {
		$this->connections = $connections;
		$this->forms       = $forms;
		$this->importer    = $importer;
		$this->clients     = $clients;
		$this->urls        = $urls;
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
		register_rest_route(
			self::NAMESPACE,
			'/connections/(?P<id>\d+)/assets',
			[
				[
					'methods'             => 'GET',
					'callback'            => [ $this, 'listAssets' ],
					'permission_callback' => [ $this, 'canManage' ],
					'args'                => [
						'page'     => [ 'description' => __( 'Page number, from 1.', 'qonnect-for-kobotoolbox' ) ],
						'per_page' => [ 'description' => __( 'Forms per page, 1 to 100.', 'qonnect-for-kobotoolbox' ) ],
					],
				],
			]
		);
		register_rest_route(
			self::NAMESPACE,
			'/forms',
			[
				[
					'methods'             => 'POST',
					'callback'            => [ $this, 'import' ],
					'permission_callback' => [ $this, 'canManage' ],
					'args'                => [
						'connection_id' => [ 'description' => __( 'Connection the form belongs to.', 'qonnect-for-kobotoolbox' ) ],
						'asset_uid'     => [ 'description' => __( 'Kobo asset uid of the form.', 'qonnect-for-kobotoolbox' ) ],
					],
				],
			]
		);
	}

	/**
	 * GET /connections/{id}/assets: one page of the connection's surveys, as
	 * Kobo pages them (limit/offset with q=asset_type:survey). Reads /me/ once
	 * per page for the account's require_auth, so each item carries the same
	 * FR-25 login warning an import would store.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function listAssets( \WP_REST_Request $request ) {
		$connection = $this->usableConnection( $request->get_param( 'id' ) );
		if ( $connection instanceof \WP_Error ) {
			return $connection;
		}
		$page    = self::intParam( $request->get_param( 'page' ), 1, 1, PHP_INT_MAX );
		$perPage = self::intParam( $request->get_param( 'per_page' ), self::PER_PAGE_DEFAULT, 1, self::PER_PAGE_MAX );

		$fetched = $this->withKobo(
			$connection,
			static fn( Client $client ): array => [ $client->account(), $client->listSurveys( $perPage, ( $page - 1 ) * $perPage ) ]
		);
		if ( $fetched instanceof \WP_Error ) {
			return $fetched;
		}
		[ $account, $surveys ] = $fetched;

		$imported = $this->forms->idsByAsset( (int) $connection->id() );
		$items    = array_map(
			static fn( Asset $asset ): array => self::presentAsset( $asset, $imported[ $asset->uid() ] ?? null, EmbedAccess::fromKobo( $account, $asset ) ),
			$surveys->assets()
		);
		return new \WP_REST_Response(
			[
				'connection_id'          => $connection->id(),
				'account_requires_login' => $account->requireAuth(),
				'page'                   => $page,
				'per_page'               => $perPage,
				'total'                  => $surveys->count(),
				'total_pages'            => (int) max( 1, ceil( $surveys->count() / $perPage ) ),
				'items'                  => $items,
			],
			200
		);
	}

	/**
	 * POST /forms: registers a deployed survey, or refreshes the snapshot of
	 * one already registered (201 when created, 200 when refreshed). The body
	 * reports `changes`: added, removed and changed fields, policies newly
	 * marked orphaned, and shared fields set back to Blocked.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function import( \WP_REST_Request $request ) {
		$uid = $request->get_param( 'asset_uid' );
		if ( ! is_string( $uid ) || 1 !== preg_match( '/^[A-Za-z0-9]{1,64}$/', $uid ) ) {
			return self::error( self::E_ASSET_UID_INVALID, __( 'Choose a form from the list.', 'qonnect-for-kobotoolbox' ), 400 );
		}
		$connection = $this->usableConnection( $request->get_param( 'connection_id' ) );
		if ( $connection instanceof \WP_Error ) {
			return $connection;
		}

		try {
			$result = $this->withKobo(
				$connection,
				fn( Client $client ) => $this->importer->import( $connection, $client, $uid ),
				true
			);
		} catch ( FormNotImportable $e ) {
			return FormNotImportable::REASON_NOT_DEPLOYED === $e->reason()
				? self::error( self::E_FORM_NOT_DEPLOYED, __( "This form isn't deployed in Kobo yet. Deploy it in Kobo, then import it again.", 'qonnect-for-kobotoolbox' ), 400 )
				: self::error( self::E_NOT_A_FORM, __( 'This Kobo item is a library item, not a form.', 'qonnect-for-kobotoolbox' ), 400 );
		} catch ( FormNotSaved $e ) {
			return self::saveFailed();
		}
		if ( $result instanceof \WP_Error ) {
			return $result;
		}

		$body = self::presentForm( $result->form() ) + [
			'created' => $result->created(),
			'changes' => $result->changes(),
		];
		return new \WP_REST_Response( $body, $result->created() ? 201 : 200 );
	}

	/**
	 * A saved connection whose URL is allowed. Its token is checked on use:
	 * the repository re-tries decryption each time and corrects the stored
	 * status, so a stale needs_reauth does not block a working connection.
	 *
	 * @param mixed $id Request value.
	 * @return Connection|\WP_Error
	 */
	private function usableConnection( $id ) {
		$id = is_numeric( $id ) ? (int) $id : 0;
		if ( $id < 1 ) {
			return self::error( self::E_CONNECTION_INVALID, __( 'Choose a connection.', 'qonnect-for-kobotoolbox' ), 400 );
		}
		$connection = $this->connections->find( $id );
		if ( null === $connection ) {
			return self::connectionNotFound();
		}
		$url = $this->serverUrl( $connection->serverUrl() );
		return $url instanceof \WP_Error ? $url : $connection;
	}

	/**
	 * Runs Kobo calls for a saved connection and maps failures. A token that
	 * no longer decrypts, or one Kobo rejects, leaves the connection
	 * needs_reauth, as verify does.
	 *
	 * @template T
	 * @param Connection          $connection Saved connection.
	 * @param callable(Client): T $work       Kobo calls.
	 * @param bool                $assetCall  Whether a 404 means the asset is missing.
	 * @return T|\WP_Error
	 */
	private function withKobo( Connection $connection, callable $work, bool $assetCall = false ) {
		$id = (int) $connection->id();
		try {
			return $work( $this->clients->make( $connection, $this->connections ) );
		} catch ( TokenUnreadableException $e ) {
			$fresh = $this->connections->find( $id ) ?? $connection;
			return $fresh->needsReauth()
				? self::needsReauth( [ 'connection' => ConnectionsController::present( $fresh ) ] )
				: self::encryptionUnavailable();
		} catch ( AuthException $e ) {
			try {
				$this->connections->markNeedsReauth( $id );
			} catch ( ConnectionNotSaved $notSaved ) {
				unset( $notSaved ); // The error below still tells the admin what to do.
			}
			return self::error( self::E_INVALID_TOKEN, self::invalidTokenMessage(), 400, [ 'connection' => ConnectionsController::present( $this->connections->find( $id ) ?? $connection ) ] );
		} catch ( NotFoundException $e ) {
			return $assetCall
				? self::error( self::E_ASSET_NOT_FOUND, __( 'That form was not found in Kobo. It may have been deleted, or this account cannot see it.', 'qonnect-for-kobotoolbox' ), 404 )
				: self::koboError( $e, $connection->serverUrl() );
		} catch ( KoboException $e ) {
			return self::koboError( $e, $connection->serverUrl() );
		} catch ( \InvalidArgumentException $e ) {
			return self::error( self::E_URL_INVALID, __( 'The saved server address is not valid.', 'qonnect-for-kobotoolbox' ), 400 );
		}
	}

	/**
	 * List item for one Kobo survey.
	 *
	 * @param Asset       $asset  Asset from the list.
	 * @param int|null    $formId Registered form id, if any.
	 * @param EmbedAccess $embed  FR-25 rule for this asset.
	 * @return array<string, mixed>
	 */
	private static function presentAsset( Asset $asset, ?int $formId, EmbedAccess $embed ): array {
		return [
			'uid'                   => $asset->uid(),
			'name'                  => $asset->name(),
			'deployed'              => $asset->isDeployed(),
			'deployment_status'     => $asset->deploymentStatus(),
			'submission_count'      => $asset->submissionCount(),
			'last_submission_time'  => $asset->lastSubmissionTime(),
			'anonymous_submissions' => $asset->allowsAnonymousSubmissions(),
			'login_warning'         => $embed->loginWarning(),
			'form_id'               => $formId,
		];
	}

	/**
	 * Public shape of a registered form: the parsed fields with their privacy
	 * warnings (FR-12, FR-14) and the embed access (FR-25). The raw Kobo
	 * content stays server-side.
	 *
	 * @param Form $form Form.
	 * @return array<string, mixed>
	 */
	public static function presentForm( Form $form ): array {
		$fields = $form->fields();
		return [
			'id'              => $form->id(),
			'connection_id'   => $form->connectionId(),
			'asset_uid'       => $form->assetUid(),
			'name'            => $form->name(),
			'xform_id_string' => $form->xformIdString(),
			'enketo_url'      => $form->enketoUrl(),
			'schema_version'  => $form->schemaVersion(),
			'deployed'        => $form->deployed(),
			'languages'       => $form->languages(),
			'embed'           => $form->embedAccess()->toArray(),
			'field_count'     => count( array_filter( $fields, static fn( Field $f ): bool => $f->hasValue() ) ),
			'fields'          => array_map(
				static fn( Field $f ): array => [
					'name'             => $f->name(),
					'path'             => $f->path(),
					'type'             => $f->type(),
					'kobo_type'        => $f->koboType(),
					'labels'           => $f->labels(),
					'choices'          => array_map( static fn( $c ) => $c->toArray(), $f->choices() ),
					'repeat_path'      => $f->repeatPath(),
					'has_value'        => $f->hasValue(),
					'privacy_warnings' => $f->privacyWarnings(),
				],
				$fields
			),
			'created_at'      => self::iso( $form->createdAt() ),
			'updated_at'      => self::iso( $form->updatedAt() ),
		];
	}

	/**
	 * Integer request parameter, clamped; the default when not numeric.
	 *
	 * @param mixed $value    Request value.
	 * @param int   $fallback Default.
	 * @param int   $min      Minimum.
	 * @param int   $max      Maximum.
	 */
	private static function intParam( $value, int $fallback, int $min, int $max ): int {
		if ( ! is_numeric( $value ) ) {
			return $fallback;
		}
		return max( $min, min( $max, (int) $value ) );
	}
}
