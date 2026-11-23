<?php
/**
 * A sync run stopped.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Sync;

defined( 'ABSPATH' ) || exit;

use Qonnect\Kobo\Kobo\Exceptions\ApiException;
use Qonnect\Kobo\Kobo\Exceptions\AuthException;
use Qonnect\Kobo\Kobo\Exceptions\InvalidResponseException;
use Qonnect\Kobo\Kobo\Exceptions\KoboException;
use Qonnect\Kobo\Kobo\Exceptions\NotFoundException;
use Qonnect\Kobo\Kobo\Exceptions\RateLimitException;
use Qonnect\Kobo\Kobo\Exceptions\TokenUnreadableException;
use Qonnect\Kobo\Kobo\Exceptions\TransportException;

/**
 * Typed sync failure: reason() is one of the REASON_* codes, which the
 * Status page and the scheduler map to messages and retry rules. Batches
 * stored before the failure stay stored (each was its own transaction);
 * partial() says how far the run got. Messages are fixed text: never an
 * answer, never a token.
 */
final class SyncFailed extends \RuntimeException {

	/** Kobo rejected the token (401/403); the connection is now needs_reauth. */
	public const REASON_AUTH = 'auth';

	/** The saved token cannot be decrypted; the connection is needs_reauth. */
	public const REASON_TOKEN_UNREADABLE = 'token_unreadable';

	/** No HTTP response at all (DNS, TLS, refused): "HTTP 0". */
	public const REASON_UNREACHABLE = 'unreachable';

	/** The request timed out. */
	public const REASON_TIMEOUT = 'timeout';

	/** Kobo answered 429; retryAfter() says when to try again. */
	public const REASON_RATE_LIMITED = 'rate_limited';

	/** Kobo answered 5xx. */
	public const REASON_SERVER_ERROR = 'server_error';

	/** The form is gone from Kobo, or this account cannot see it (404). */
	public const REASON_NOT_FOUND = 'not_found';

	/** Kobo answered something unexpected (redirect, non-JSON, bad record). */
	public const REASON_BAD_RESPONSE = 'bad_response';

	/** Kobo refused the request for another reason (4xx). */
	public const REASON_REFUSED = 'refused';

	/** The saved server URL is refused by the SSRF guard or invalid (SEC-13). */
	public const REASON_BLOCKED_URL = 'blocked_url';

	/** The form's connection no longer exists. */
	public const REASON_NO_CONNECTION = 'no_connection';

	/** A run died holding its lock (found expired by the watchdog). */
	public const REASON_INTERRUPTED = 'interrupted';

	/** An unexpected error (a bug); only its class is logged. */
	public const REASON_INTERNAL = 'internal';

	/** A database write failed (that batch was rolled back). */
	public const REASON_STORAGE = 'storage';

	/**
	 * Reason code.
	 *
	 * @var string
	 */
	private string $reason;

	/**
	 * HTTP status when there was one.
	 *
	 * @var int|null
	 */
	private ?int $httpStatus;

	/**
	 * Seconds to wait before retrying (rate limits).
	 *
	 * @var int|null
	 */
	private ?int $retryAfter;

	/**
	 * What the run did before it stopped.
	 *
	 * @var PullResult
	 */
	private PullResult $partial;

	/**
	 * Constructor.
	 *
	 * @param string          $reason     REASON_* code.
	 * @param string          $message    Fixed message.
	 * @param PullResult      $partial    Progress before the failure.
	 * @param int|null        $httpStatus HTTP status.
	 * @param int|null        $retryAfter Seconds to wait.
	 * @param \Throwable|null $previous   Cause.
	 */
	public function __construct( string $reason, string $message, PullResult $partial, ?int $httpStatus = null, ?int $retryAfter = null, ?\Throwable $previous = null ) {
		parent::__construct( $message, 0, $previous );
		$this->reason     = $reason;
		$this->httpStatus = $httpStatus;
		$this->retryAfter = $retryAfter;
		$this->partial    = $partial;
	}

	/**
	 * Maps a Kobo client exception to a typed failure.
	 *
	 * @param KoboException $e       Client exception.
	 * @param PullResult    $partial Progress so far.
	 */
	public static function fromKobo( KoboException $e, PullResult $partial ): self {
		if ( $e instanceof TokenUnreadableException ) {
			return new self( esc_html( self::REASON_TOKEN_UNREADABLE ), esc_html( 'The saved Kobo token cannot be read; it must be re-entered.' ), $partial, null, null, $e );
		}
		if ( $e instanceof AuthException ) {
			return new self( esc_html( self::REASON_AUTH ), esc_html( 'Kobo rejected the token; it must be re-entered.' ), $partial, self::status( $e ), null, $e );
		}
		if ( $e instanceof RateLimitException ) {
			return new self( esc_html( self::REASON_RATE_LIMITED ), esc_html( 'Kobo asked us to slow down.' ), $partial, 429, $e->retryAfter(), $e );
		}
		if ( $e instanceof NotFoundException ) {
			return new self( esc_html( self::REASON_NOT_FOUND ), esc_html( 'The form was not found in Kobo.' ), $partial, 404, null, $e );
		}
		if ( $e instanceof TransportException ) {
			if ( $e->timedOut() ) {
				return new self( esc_html( self::REASON_TIMEOUT ), esc_html( 'The Kobo server did not answer in time.' ), $partial, null, null, $e );
			}
			if ( ( self::status( $e ) ?? 0 ) >= 500 ) {
				return new self( esc_html( self::REASON_SERVER_ERROR ), esc_html( 'The Kobo server had an error.' ), $partial, self::status( $e ), null, $e );
			}
			return new self( esc_html( self::REASON_UNREACHABLE ), esc_html( 'The Kobo server could not be reached.' ), $partial, null, null, $e );
		}
		if ( $e instanceof InvalidResponseException ) {
			return new self( esc_html( self::REASON_BAD_RESPONSE ), esc_html( 'Kobo sent a response the sync cannot read.' ), $partial, self::status( $e ), null, $e );
		}
		if ( $e instanceof ApiException ) {
			return new self( esc_html( self::REASON_REFUSED ), esc_html( 'Kobo refused the request.' ), $partial, self::status( $e ), null, $e );
		}
		return new self( esc_html( self::REASON_BAD_RESPONSE ), esc_html( 'The Kobo request failed.' ), $partial, self::status( $e ), null, $e );
	}

	/**
	 * HTTP status carried by a client exception (its code), or null.
	 *
	 * @param KoboException $e Client exception.
	 */
	private static function status( KoboException $e ): ?int {
		$code = (int) $e->getCode();
		return $code > 0 ? $code : null;
	}

	/**
	 * REASON_* code.
	 */
	public function reason(): string {
		return $this->reason;
	}

	/**
	 * HTTP status, when there was a response.
	 */
	public function httpStatus(): ?int {
		return $this->httpStatus;
	}

	/**
	 * Seconds to wait before retrying, for rate limits.
	 */
	public function retryAfter(): ?int {
		return $this->retryAfter;
	}

	/**
	 * Whether the admin must re-enter the token before syncing again.
	 */
	public function needsReauth(): bool {
		return self::REASON_AUTH === $this->reason || self::REASON_TOKEN_UNREADABLE === $this->reason;
	}

	/**
	 * Progress before the failure.
	 */
	public function partial(): PullResult {
		return $this->partial;
	}
}
