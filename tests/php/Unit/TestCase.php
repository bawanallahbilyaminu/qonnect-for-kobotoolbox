<?php
/**
 * Base class for unit tests using Brain Monkey.
 *
 * @package Qonnect\Kobo\Tests
 */

declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase as PhpUnitTestCase;

abstract class TestCase extends PhpUnitTestCase {
	use MockeryPHPUnitIntegration;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		Functions\stubs(
			[
				'wp_json_encode' => static fn( $data, $flags = 0 ) => json_encode( $data, $flags ),
				'wp_parse_url'   => static fn( $url, $component = -1 ) => parse_url( $url, $component ),
			]
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Absolute path to a file under tests/fixtures.
	 */
	protected static function fixturePath( string $relative ): string {
		return dirname( __DIR__, 2 ) . '/fixtures/' . $relative;
	}

	/**
	 * Decoded JSON fixture.
	 *
	 * @return array<mixed>
	 */
	protected static function fixture( string $relative ): array {
		$data = json_decode( (string) file_get_contents( self::fixturePath( $relative ) ), true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $data );
		return $data;
	}
}
