<?php
/**
 * Minimal WordPress class doubles for unit tests. Excluded from PHPStan, which
 * uses the real WordPress stubs instead. Signatures match WordPress core.
 *
 * @package Qonnect\Kobo\Tests
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound, PEAR.NamingConventions.ValidClassName, Squiz.Classes.ValidClassName, Squiz.Commenting, Generic.Commenting, Generic.CodeAnalysis.UnusedFunctionParameter

if ( ! class_exists( 'wpdb', false ) ) {
	class wpdb {
		/** @var string */
		public $prefix = 'wp_';
		/** @var string */
		public $options = 'wp_options';
		/** @var int */
		public $insert_id = 0;

		public function get_charset_collate() {
			return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
		}

		public function prepare( $query, ...$args ) {
			return $query;
		}

		public function query( $query ) {
			return 0;
		}

		public function esc_like( $text ) {
			return addcslashes( $text, '_%\\' );
		}
	}
}

if ( ! class_exists( 'WP_Site', false ) ) {
	class WP_Site {
		/** @var string */
		public $blog_id = '1';
	}
}

if ( ! class_exists( 'WP_Role', false ) ) {
	class WP_Role {
		/** @var string */
		public $name;
		/** @var array<string, bool> */
		public $capabilities = [];

		public function __construct( $role, $capabilities ) {
			$this->name         = $role;
			$this->capabilities = $capabilities;
		}

		public function has_cap( $cap ) {
			return ! empty( $this->capabilities[ $cap ] );
		}

		public function add_cap( $cap, $grant = true ) {
			$this->capabilities[ $cap ] = $grant;
		}

		public function remove_cap( $cap ) {
			unset( $this->capabilities[ $cap ] );
		}
	}
}

if ( ! class_exists( 'WP_Error', false ) ) {
	class WP_Error {
		/** @var string */
		private $code;
		/** @var string */
		private $message;
		/** @var mixed */
		private $data;

		public function __construct( $code = '', $message = '', $data = '' ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}

		public function get_error_code() {
			return $this->code;
		}

		public function get_error_message( $code = '' ) {
			return $this->message;
		}

		public function get_error_data( $code = '' ) {
			return '' === $this->data ? null : $this->data;
		}
	}
}

if ( ! class_exists( 'WP_REST_Request', false ) ) {
	class WP_REST_Request {
		/** @var string */
		private $method;
		/** @var string */
		private $route;
		/** @var array<string, mixed> */
		private $params = [];
		/** @var array<string, string> */
		private $headers = [];

		public function __construct( $method = '', $route = '', $attributes = [] ) {
			$this->method = $method;
			$this->route  = $route;
		}

		public function get_method() {
			return $this->method;
		}

		public function get_route() {
			return $this->route;
		}

		public function get_param( $key ) {
			return $this->params[ $key ] ?? null;
		}

		public function set_param( $key, $value ) {
			$this->params[ $key ] = $value;
		}

		public function get_params() {
			return $this->params;
		}

		/** Same canonical form as core: lower case, dashes as underscores. */
		public static function canonicalize_header_name( $key ) {
			return str_replace( '-', '_', strtolower( $key ) );
		}

		public function get_header( $key ) {
			return $this->headers[ self::canonicalize_header_name( $key ) ] ?? null;
		}

		public function set_header( $key, $value ) {
			$this->headers[ self::canonicalize_header_name( $key ) ] = $value;
		}
	}
}

if ( ! class_exists( 'WP_REST_Response', false ) ) {
	class WP_REST_Response {
		/** @var mixed */
		public $data;
		/** @var int */
		public $status;
		/** @var array<string, string> */
		public $headers = [];

		public function __construct( $data = null, $status = 200, $headers = [] ) {
			$this->data    = $data;
			$this->status  = $status;
			$this->headers = $headers;
		}

		public function header( $key, $value, $replace = true ) {
			$this->headers[ $key ] = $value;
		}

		public function get_headers() {
			return $this->headers;
		}

		public function get_data() {
			return $this->data;
		}

		public function get_status() {
			return $this->status;
		}
	}
}

if ( ! class_exists( 'WP_Post', false ) ) {
	class WP_Post {
		/** @var int */
		public $ID = 0;

		public function __construct( $post ) {
			foreach ( get_object_vars( $post ) as $key => $value ) {
				$this->$key = $value;
			}
		}
	}
}

if ( ! class_exists( 'WP_User', false ) ) {
	class WP_User {
		/** @var int */
		public $ID = 0;

		/** @var string */
		public $display_name = '';

		/** @var string */
		public $user_email = '';
	}
}

if ( ! class_exists( 'WP_Block_Type_Registry', false ) ) {
	class WP_Block_Type_Registry {
		public static function get_instance(): self {
			return new self();
		}

		/**
		 * @return object|null
		 */
		public function get_registered( string $name ) {
			return \Qonnect\Kobo\Tests\Support\BlockTypes::$types[ $name ] ?? null;
		}
	}
}
