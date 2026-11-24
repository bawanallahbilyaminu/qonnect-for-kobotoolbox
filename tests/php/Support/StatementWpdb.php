<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Support;

/**
 * Records the statements and values handed to prepare(), as one server.
 */
final class StatementWpdb extends \wpdb {

	/** @var string[] */
	public array $statements = [];

	/** @var array<int, array<int, mixed>> */
	public array $values = [];

	/** How often the server version was asked for. */
	public int $asked = 0;

	private string $server;

	public function __construct( string $server ) {
		$this->server = $server;
	}

	public function db_server_info() {
		++$this->asked;
		return $this->server;
	}

	/**
	 * @param string $query   Statement.
	 * @param mixed  ...$args Values, or one array of them.
	 * @return string
	 */
	public function prepare( $query, ...$args ) {
		$this->statements[] = $query;
		$this->values[]     = isset( $args[0] ) && is_array( $args[0] ) ? array_values( $args[0] ) : array_values( $args );
		return $query;
	}

	public function esc_like( $text ) {
		return addcslashes( $text, '_%\\' );
	}

	/**
	 * @return array<int, mixed>
	 */
	public function get_results( $query = null, $output = OBJECT ) {
		return [];
	}

	/**
	 * @return string
	 */
	public function get_var( $query = null, $x = 0, $y = 0 ) {
		return '0';
	}
}
