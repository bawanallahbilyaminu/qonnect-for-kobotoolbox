<?php
/**
 * HTTP response value object.
 *
 * @package Qonnect\Kobo
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Kobo\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Status, lower-cased headers and raw body.
 */
final class HttpResponse {

	/**
	 * HTTP status code.
	 *
	 * @var int
	 */
	private int $status;

	/**
	 * Headers keyed by lower-case name.
	 *
	 * @var array<string, string>
	 */
	private array $headers;

	/**
	 * Raw body.
	 *
	 * @var string
	 */
	private string $body;

	/**
	 * Constructor.
	 *
	 * @param int                   $status  HTTP status.
	 * @param array<string, string> $headers Headers (any case).
	 * @param string                $body    Raw body.
	 */
	public function __construct( int $status, array $headers, string $body ) {
		$this->status  = $status;
		$this->headers = array_change_key_case( $headers, CASE_LOWER );
		$this->body    = $body;
	}

	/**
	 * HTTP status code.
	 */
	public function status(): int {
		return $this->status;
	}

	/**
	 * A header value, or null.
	 *
	 * @param string $name Header name, any case.
	 */
	public function header( string $name ): ?string {
		return $this->headers[ strtolower( $name ) ] ?? null;
	}

	/**
	 * Raw body.
	 */
	public function body(): string {
		return $this->body;
	}
}
