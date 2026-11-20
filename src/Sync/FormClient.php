<?php
/**
 * The Kobo client for a form's connection, checked before use.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Sync;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Connections\Connection;
use Qonnect\Kobo\Connections\ConnectionNotSaved;
use Qonnect\Kobo\Connections\ConnectionRepository;
use Qonnect\Kobo\Forms\Form;
use Qonnect\Kobo\Kobo\Client;
use Qonnect\Kobo\Kobo\ClientFactory;
use Qonnect\Kobo\Kobo\Exceptions\AuthException;
use Qonnect\Kobo\Kobo\Exceptions\KoboException;
use Qonnect\Kobo\Kobo\Http\BlockedServerUrl;
use Qonnect\Kobo\Kobo\Http\ServerUrlPolicy;

/**
 * Shared by the Puller and the Reconciler: finds the form's connection,
 * re-checks its saved server URL (SEC-13) and builds the client; maps a
 * client failure to SyncFailed, marking the connection needs_reauth when
 * Kobo rejected the token.
 */
final class FormClient {

	/**
	 * Connection storage (also the token source).
	 *
	 * @var ConnectionRepository
	 */
	private ConnectionRepository $connections;

	/**
	 * Kobo client factory.
	 *
	 * @var ClientFactory
	 */
	private ClientFactory $clients;

	/**
	 * Server URL guard.
	 *
	 * @var ServerUrlPolicy
	 */
	private ServerUrlPolicy $urls;

	/**
	 * Constructor.
	 *
	 * @param ConnectionRepository $connections Connection storage.
	 * @param ClientFactory        $clients     Kobo client factory.
	 * @param ServerUrlPolicy      $urls        Server URL guard.
	 */
	public function __construct( ConnectionRepository $connections, ClientFactory $clients, ServerUrlPolicy $urls ) {
		$this->connections = $connections;
		$this->clients     = $clients;
		$this->urls        = $urls;
	}

	/**
	 * The form's connection and a client for it.
	 *
	 * @param Form       $form   Form.
	 * @param PullResult $result Progress, for the failure.
	 * @return array{0: Connection, 1: Client}
	 * @throws SyncFailed When the connection is gone or its URL is refused.
	 */
	public function open( Form $form, PullResult $result ): array {
		$connection = $this->connections->find( $form->connectionId() );
		if ( null === $connection ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a reason code and the run result for the sync runner, never output.
			throw new SyncFailed( SyncFailed::REASON_NO_CONNECTION, 'The form has no connection.', $result );
		}
		try {
			$this->urls->check( $connection->serverUrl() );
			return [ $connection, $this->clients->make( $connection, $this->connections ) ];
		} catch ( BlockedServerUrl | \InvalidArgumentException $e ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a reason code and the run result for the sync runner, never output.
			throw new SyncFailed( SyncFailed::REASON_BLOCKED_URL, 'The saved server address is not allowed or not valid.', $result, null, null, $e );
		}
	}

	/**
	 * A client failure as SyncFailed; a rejected token marks the connection
	 * needs_reauth.
	 *
	 * @param KoboException $e          Client exception.
	 * @param Connection    $connection Connection used.
	 * @param PullResult    $result     Progress so far.
	 */
	public function failure( KoboException $e, Connection $connection, PullResult $result ): SyncFailed {
		if ( $e instanceof AuthException ) {
			try {
				$this->connections->markNeedsReauth( (int) $connection->id() );
			} catch ( ConnectionNotSaved $notSaved ) {
				unset( $notSaved ); // The reason still says the token must be re-entered.
			}
		}
		return SyncFailed::fromKobo( $e, $result );
	}
}
