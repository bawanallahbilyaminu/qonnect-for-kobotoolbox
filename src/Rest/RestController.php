<?php
/**
 * Shared behaviour of the admin REST controllers.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Rest;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Kobo\Exceptions\AuthException;
use Qonnect\Kobo\Kobo\Exceptions\InvalidResponseException;
use Qonnect\Kobo\Kobo\Exceptions\KoboException;
use Qonnect\Kobo\Kobo\Exceptions\NotFoundException;
use Qonnect\Kobo\Kobo\Exceptions\RateLimitException;
use Qonnect\Kobo\Kobo\Exceptions\TokenUnreadableException;
use Qonnect\Kobo\Kobo\Exceptions\TransportException;
use Qonnect\Kobo\Kobo\Http\BlockedServerUrl;
use Qonnect\Kobo\Kobo\Http\ServerUrlPolicy;
use Qonnect\Kobo\Support\Capabilities;

/**
 * Permission check (capability plus wp_rest nonce), stable error codes and
 * the mapping of Kobo client failures, shared by every qonnect/v1 admin
 * controller (SEC-08, SEC-13).
 */
abstract class RestController {

	public const NAMESPACE = 'qonnect/v1';

	public const E_FORBIDDEN              = 'qonnect_forbidden';
	public const E_BAD_NONCE              = 'qonnect_bad_nonce';
	public const E_NOT_FOUND              = 'qonnect_connection_not_found';
	public const E_NAME_REQUIRED          = 'qonnect_name_required';
	public const E_NAME_TOO_LONG          = 'qonnect_name_too_long';
	public const E_TOKEN_REQUIRED         = 'qonnect_token_required';
	public const E_TOKEN_MALFORMED        = 'qonnect_token_malformed';
	public const E_URL_INVALID            = 'qonnect_server_url_invalid';
	public const E_URL_INSECURE           = 'qonnect_server_url_insecure';
	public const E_URL_PRIVATE            = 'qonnect_server_url_private';
	public const E_URL_PORT               = 'qonnect_server_url_port';
	public const E_URL_UNRESOLVABLE       = 'qonnect_server_unresolvable';
	public const E_INVALID_TOKEN          = 'qonnect_invalid_token';
	public const E_UNREACHABLE            = 'qonnect_server_unreachable';
	public const E_TIMEOUT                = 'qonnect_server_timeout';
	public const E_SERVER_ERROR           = 'qonnect_server_error';
	public const E_NOT_KOBO               = 'qonnect_not_kobo';
	public const E_RATE_LIMITED           = 'qonnect_rate_limited';
	public const E_KOBO_ERROR             = 'qonnect_kobo_error';
	public const E_NEEDS_REAUTH           = 'qonnect_needs_reauth';
	public const E_ENCRYPTION_UNAVAILABLE = 'qonnect_encryption_unavailable';
	public const E_SAVE_FAILED            = 'qonnect_save_failed';

	/**
	 * Server URL guard.
	 *
	 * @var ServerUrlPolicy
	 */
	protected ServerUrlPolicy $urls;

	/**
	 * Registers the controller's routes. Runs on rest_api_init.
	 */
	abstract public function registerRoutes(): void;

	/**
	 * Error for a user without the needed capability.
	 */
	protected static function forbidden(): \WP_Error {
		return self::error( self::E_FORBIDDEN, __( 'You are not allowed to manage Kobo connections.', 'qonnect-for-kobotoolbox' ), rest_authorization_required_code() );
	}

	/**
	 * Error when the request has no valid wp_rest nonce; null when it has one.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 */
	protected static function nonceError( \WP_REST_Request $request ): ?\WP_Error {
		$nonce = $request->get_header( 'X-WP-Nonce' );
		if ( null === $nonce ) {
			$nonce = $request->get_param( '_wpnonce' );
		}
		if ( ! is_string( $nonce ) || '' === $nonce || false === wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return self::error( self::E_BAD_NONCE, __( 'Your session has expired. Reload the page and try again.', 'qonnect-for-kobotoolbox' ), 403 );
		}
		return null;
	}

	/**
	 * Validated, canonical server URL (SEC-13).
	 *
	 * @param mixed $value Request value or stored URL.
	 * @return string|\WP_Error
	 */
	protected function serverUrl( $value ) {
		try {
			return $this->urls->check( is_string( $value ) ? $value : '' );
		} catch ( BlockedServerUrl $e ) {
			$codes    = [
				BlockedServerUrl::REASON_INSECURE     => self::E_URL_INSECURE,
				BlockedServerUrl::REASON_PRIVATE      => self::E_URL_PRIVATE,
				BlockedServerUrl::REASON_PORT         => self::E_URL_PORT,
				BlockedServerUrl::REASON_UNRESOLVABLE => self::E_URL_UNRESOLVABLE,
			];
			$messages = [
				BlockedServerUrl::REASON_INSECURE     => __( 'The server address must start with https://.', 'qonnect-for-kobotoolbox' ),
				BlockedServerUrl::REASON_PRIVATE      => __( 'This server address points to a local or private network, which is not allowed. For a self-hosted Kobo server on a private network, add QONNECT_ALLOW_PRIVATE_SERVERS to wp-config.php.', 'qonnect-for-kobotoolbox' ),
				BlockedServerUrl::REASON_PORT         => __( 'Public Kobo servers must use the standard https port.', 'qonnect-for-kobotoolbox' ),
				BlockedServerUrl::REASON_UNRESOLVABLE => __( 'The server name could not be found. Check the address.', 'qonnect-for-kobotoolbox' ),
			];
			return self::error(
				$codes[ $e->reason() ] ?? self::E_URL_INVALID,
				$messages[ $e->reason() ] ?? __( 'Enter the server address, for example https://kf.kobotoolbox.org.', 'qonnect-for-kobotoolbox' ),
				400
			);
		}
	}

	/**
	 * Kobo client failure to a stable WP_Error with a code and a message the
	 * admin screens show.
	 *
	 * @param KoboException $e         Failure.
	 * @param string        $serverUrl Server URL, for the message.
	 */
	protected static function koboError( KoboException $e, string $serverUrl ): \WP_Error {
		$host = (string) wp_parse_url( $serverUrl, PHP_URL_HOST );

		if ( $e instanceof AuthException ) {
			return self::error( self::E_INVALID_TOKEN, self::invalidTokenMessage(), 400 );
		}
		if ( $e instanceof TransportException ) {
			if ( $e->getCode() >= 500 ) {
				/* translators: %s: Kobo server host. */
				return self::error( self::E_SERVER_ERROR, sprintf( __( '%s reported a problem. Try again in a few minutes.', 'qonnect-for-kobotoolbox' ), $host ), 502 );
			}
			if ( $e->timedOut() ) {
				/* translators: %s: Kobo server host. */
				return self::error( self::E_TIMEOUT, sprintf( __( '%s did not answer in time. Try again in a minute.', 'qonnect-for-kobotoolbox' ), $host ), 504 );
			}
			/* translators: %s: Kobo server host. */
			return self::error( self::E_UNREACHABLE, sprintf( __( "We couldn't reach %s. Check the URL or try again in a minute.", 'qonnect-for-kobotoolbox' ), $host ), 502 );
		}
		if ( $e instanceof InvalidResponseException || $e instanceof NotFoundException ) {
			return self::error( self::E_NOT_KOBO, __( "This URL doesn't look like a KoboToolbox server.", 'qonnect-for-kobotoolbox' ), 400 );
		}
		if ( $e instanceof RateLimitException ) {
			return self::error( self::E_RATE_LIMITED, __( 'Kobo asked us to slow down. Try again shortly.', 'qonnect-for-kobotoolbox' ), 429, [ 'retry_after' => $e->retryAfter() ] );
		}
		if ( $e instanceof TokenUnreadableException ) {
			return self::needsReauth();
		}
		return self::error( self::E_KOBO_ERROR, __( 'Kobo returned an unexpected error.', 'qonnect-for-kobotoolbox' ), 502 );
	}

	/**
	 * Catalogue message for auth_failed.
	 */
	protected static function invalidTokenMessage(): string {
		return __( 'Kobo did not accept this token. Regenerate it under Account Settings → Security in Kobo and paste the new one.', 'qonnect-for-kobotoolbox' );
	}

	/**
	 * Error for a connection whose stored token no longer decrypts.
	 *
	 * @param array<string, mixed> $extra Extra error data.
	 */
	protected static function needsReauth( array $extra = [] ): \WP_Error {
		return self::error( self::E_NEEDS_REAUTH, __( 'The saved token can no longer be read. Enter the token again.', 'qonnect-for-kobotoolbox' ), 409, $extra );
	}

	/**
	 * Error when tokens cannot be encrypted on this site.
	 */
	protected static function encryptionUnavailable(): \WP_Error {
		return self::error( self::E_ENCRYPTION_UNAVAILABLE, __( 'Tokens cannot be encrypted on this site. Check that AUTH_KEY and SECURE_AUTH_SALT (or QONNECT_ENCRYPTION_KEY) are set in wp-config.php.', 'qonnect-for-kobotoolbox' ), 500 );
	}

	/**
	 * Error when a database write fails.
	 */
	protected static function saveFailed(): \WP_Error {
		return self::error( self::E_SAVE_FAILED, __( 'The change could not be saved. Try again.', 'qonnect-for-kobotoolbox' ), 500 );
	}

	/**
	 * Error for an unknown connection id.
	 */
	protected static function connectionNotFound(): \WP_Error {
		return self::error( self::E_NOT_FOUND, __( 'That connection no longer exists.', 'qonnect-for-kobotoolbox' ), 404 );
	}

	/**
	 * A WP_Error with an HTTP status.
	 *
	 * @param string               $code    Stable error code.
	 * @param string               $message Message for the admin.
	 * @param int                  $status  HTTP status.
	 * @param array<string, mixed> $extra   Extra error data (never a token).
	 */
	protected static function error( string $code, string $message, int $status, array $extra = [] ): \WP_Error {
		return new \WP_Error( $code, $message, [ 'status' => $status ] + $extra );
	}

	/**
	 * "Y-m-d H:i:s" (UTC) to ISO 8601 with Z.
	 *
	 * @param string|null $mysql Stored time.
	 */
	protected static function iso( ?string $mysql ): ?string {
		return null === $mysql || '' === $mysql ? null : str_replace( ' ', 'T', $mysql ) . 'Z';
	}

	/**
	 * Unix time to ISO 8601 with Z, like iso().
	 *
	 * @param int|null $time Unix time.
	 */
	protected static function isoTime( ?int $time ): ?string {
		return null === $time ? null : gmdate( 'Y-m-d\TH:i:s\Z', $time );
	}
}
