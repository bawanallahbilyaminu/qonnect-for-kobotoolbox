<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Blocks;

use Brain\Monkey\Functions;
use Qonnect\Kobo\Forms\Form;
use Qonnect\Kobo\Sync\SyncRunner;
use Qonnect\Kobo\Tests\Support\InMemoryTransients;
use Qonnect\Kobo\Tests\Unit\Sync\SyncTestCase;

/**
 * Block renderers over a real sync of the synthetic fixtures. WordPress's
 * escaping and URL helpers are stubbed with PHP equivalents that keep the
 * escaping visible (htmlspecialchars), so the tests can check it.
 */
abstract class BlockTestCase extends SyncTestCase {

	use InMemoryTransients;

	protected const WRAPPER = 'class="wp-block-test"';

	protected function setUp(): void {
		parent::setUp();
		$this->stubTransients( $this->wpdb );
		$escape = static fn( $text ): string => htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
		Functions\when( 'esc_html' )->alias( $escape );
		Functions\when( 'esc_attr' )->alias( $escape );
		Functions\when( 'esc_html__' )->alias( $escape );
		Functions\when( 'esc_url' )->alias( static fn( $url ): string => htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' ) );
		Functions\when( 'esc_url_raw' )->alias(
			static function ( $url, $protocols = null ): string {
				$scheme = parse_url( (string) $url, PHP_URL_SCHEME );
				return is_string( $scheme ) && in_array( strtolower( $scheme ), (array) $protocols, true ) ? (string) $url : '';
			}
		);
		Functions\when( 'add_query_arg' )->alias(
			static function ( array $args, string $url ): string {
				$pairs = [];
				foreach ( $args as $key => $value ) {
					$pairs[] = $key . '=' . $value;
				}
				return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . implode( '&', $pairs );
			}
		);
		Functions\when( 'number_format_i18n' )->alias( static fn( $n, $decimals = 0 ): string => number_format( (float) $n, (int) $decimals ) );
		Functions\when( 'wp_date' )->alias(
			static function ( string $format, int $time, ?\DateTimeZone $zone = null ): string {
				return ( new \DateTimeImmutable( '@' . $time ) )->setTimezone( $zone ?? new \DateTimeZone( 'UTC' ) )->format( $format );
			}
		);
		Functions\when( 'rest_url' )->alias( static fn( string $path ): string => 'https://site.test/wp-json/' . $path );
		Functions\when( 'wp_kses' )->returnArg();
		Functions\when( 'sanitize_html_class' )->alias( static fn( $c ): string => (string) preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $c ) );
		$this->options['date_format'] = 'j F Y';
		$this->options['time_format'] = 'H:i';
	}

	/**
	 * Registers a fixture form, shares paths, syncs it and publishes it.
	 *
	 * @param string[] $shared Shared paths.
	 */
	protected function publishedForm( string $uid, array $shared, bool $published = true, bool $withFormUrl = true ): Form {
		$form = $this->register( $uid, $shared );
		// A deployed form with an Enketo link, as an import stores it.
		$row                = &$this->wpdb->rows['wp_qonnect_forms'][ $form->id() ];
		$row['enketo_url']  = 'https://ee.mock-kobo.test/i/' . substr( md5( $uid ), 0, 8 );
		$schema             = (array) json_decode( (string) $row['schema_json'], true );
		$schema['deployed'] = true;
		if ( $withFormUrl ) {
			$schema['form_url'] = 'https://ee.mock-kobo.test/' . substr( md5( $uid ), 0, 8 );
		}
		$schema['languages'] = ( new \Qonnect\Kobo\Kobo\SchemaParser() )->languages( (array) \Qonnect\Kobo\Tests\Support\FixtureForms::json( 'assets/' . $uid . '.json' )['content'] );
		$row['schema_json']  = (string) json_encode( $schema );
		unset( $row );
		self::assertSame( SyncRunner::SYNCED, $this->runner()->manual( $form->id() ) );
		if ( $published ) {
			$this->forms->setPublished( $form->id(), true );
		}
		$found = $this->forms->find( $form->id() );
		self::assertNotNull( $found );
		return $found;
	}
}
