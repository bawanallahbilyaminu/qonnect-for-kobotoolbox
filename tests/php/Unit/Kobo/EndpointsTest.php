<?php
declare(strict_types=1);

namespace Qonnect\Kobo\Tests\Unit\Kobo;

use Qonnect\Kobo\Kobo\Endpoints;
use Qonnect\Kobo\Tests\Unit\TestCase;

final class EndpointsTest extends TestCase {

	public function test_normalises_trailing_slash_and_whitespace(): void {
		$e = new Endpoints( "  https://kf.example.org/  \n" );

		self::assertSame( 'https://kf.example.org', $e->base() );
		self::assertSame( 'https://kf.example.org/me/', $e->me() );
	}

	public function test_supports_self_hosted_path_prefix(): void {
		$e = new Endpoints( 'https://data.example.org/kobo' );

		self::assertSame( 'https://data.example.org/kobo/api/v2/assets/abc/?format=json', $e->asset( 'abc' ) );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function badUrls(): array {
		return [
			'no scheme'   => [ 'kf.example.org' ],
			'ftp'         => [ 'ftp://kf.example.org' ],
			'javascript'  => [ 'javascript:alert(1)' ],
			'credentials' => [ 'https://user:pass@kf.example.org' ],
			'query'       => [ 'https://kf.example.org/?x=1' ],
			'empty'       => [ '' ],
		];
	}

	/**
	 * @dataProvider badUrls
	 */
	public function test_rejects_bad_server_urls( string $url ): void {
		$this->expectException( \InvalidArgumentException::class );
		new Endpoints( $url );
	}

	public function test_assets_url(): void {
		self::assertSame(
			'https://kf.example.org/api/v2/assets/?format=json&limit=100&offset=200',
			( new Endpoints( 'https://kf.example.org' ) )->assets( 100, 200 )
		);
	}

	public function test_fr31_data_url_encodes_query_fields_and_sort_as_json(): void {
		$url = ( new Endpoints( 'https://kf.example.org' ) )->data(
			'aUid123',
			[ '_submission_time' => [ '$gt' => '2026-01-01T00:00:00' ] ],
			500,
			250,
			[ '_id', 'household/size' ],
			[ '_submission_time' => 1 ]
		);

		self::assertStringStartsWith( 'https://kf.example.org/api/v2/assets/aUid123/data/?', $url );
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $q );
		self::assertSame( '500', $q['start'] );
		self::assertSame( '250', $q['limit'] );
		self::assertSame( '{"_submission_time":{"$gt":"2026-01-01T00:00:00"}}', $q['query'] );
		self::assertSame( '["_id","household\/size"]', $q['fields'] );
		self::assertSame( '{"_submission_time":1}', $q['sort'] );
		self::assertStringNotContainsString( '+', $url, 'RFC 3986 encoding' );
	}

	public function test_data_url_omits_empty_optional_params(): void {
		$url = ( new Endpoints( 'https://kf.example.org' ) )->data( 'aUid123' );

		self::assertStringNotContainsString( 'query=', $url );
		self::assertStringNotContainsString( 'fields=', $url );
		self::assertStringNotContainsString( 'sort=', $url );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function badUids(): array {
		return [
			'traversal' => [ '../me' ],
			'slash'     => [ 'a/b' ],
			'query'     => [ 'a?x=1' ],
			'empty'     => [ '' ],
			'too long'  => [ str_repeat( 'a', 65 ) ],
		];
	}

	/**
	 * @dataProvider badUids
	 */
	public function test_rejects_malformed_uids( string $uid ): void {
		$this->expectException( \InvalidArgumentException::class );
		( new Endpoints( 'https://kf.example.org' ) )->asset( $uid );
	}

	public function test_is_same_server_requires_exact_base_and_path_boundary(): void {
		$e = new Endpoints( 'https://kf.example.org' );

		self::assertTrue( $e->isSameServer( 'https://kf.example.org/api/v2/assets/' ) );
		self::assertFalse( $e->isSameServer( 'https://kf.example.org.evil.test/api/' ) );
		self::assertFalse( $e->isSameServer( 'http://kf.example.org/api/' ) );
		self::assertFalse( $e->isSameServer( 'https://other.example.org/api/' ) );
	}
}
