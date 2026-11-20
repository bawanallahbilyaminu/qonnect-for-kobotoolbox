/**
 * Error-code messages for the admin app.
 */
import fs from 'fs';
import path from 'path';
import { describeError, KNOWN_CODES } from './errors';

/**
 * Every qonnect_* code the PHP REST controllers can return.
 */
function phpErrorCodes() {
	const dir = path.resolve( __dirname, '../../../src/Rest' );
	const codes = new Set();
	for ( const file of fs.readdirSync( dir ) ) {
		const source = fs.readFileSync( path.join( dir, file ), 'utf8' );
		for ( const match of source.matchAll(
			/const E_[A-Z_]+\s*=\s*'(qonnect_[a-z_]+)'/g
		) ) {
			codes.add( match[ 1 ] );
		}
	}
	return [ ...codes ].sort();
}

describe( 'describeError', () => {
	it( 'has a plain-language message for every code the REST routes return', () => {
		const codes = phpErrorCodes();

		expect( codes.length ).toBeGreaterThan( 30 );
		expect(
			codes.filter( ( code ) => ! KNOWN_CODES.includes( code ) )
		).toEqual( [] );
	} );

	it( 'tells a connection error apart from an invalid token', () => {
		const unreachable = describeError( {
			code: 'qonnect_server_unreachable',
		} );
		const invalidToken = describeError( { code: 'qonnect_invalid_token' } );

		expect( unreachable.message ).not.toEqual( invalidToken.message );
		expect( unreachable.message ).toMatch( /could not reach/i );
		expect( unreachable.field ).toBeNull();
		expect( invalidToken.message ).toMatch( /did not accept this token/i );
		expect( invalidToken.field ).toBe( 'token' );
	} );

	it( 'names the field a message belongs to', () => {
		expect( describeError( { code: 'qonnect_name_required' } ).field ).toBe(
			'name'
		);
		expect(
			describeError( { code: 'qonnect_server_url_private' } ).field
		).toBe( 'server' );
		expect(
			describeError( { code: 'qonnect_save_failed' } ).field
		).toBeNull();
	} );

	it( 'uses retry_after for rate limits', () => {
		expect(
			describeError( {
				code: 'qonnect_rate_limited',
				data: { retry_after: 42 },
			} ).message
		).toContain( '42 seconds' );
		expect(
			describeError( { code: 'qonnect_rate_limited' } ).message
		).toMatch( /shortly/ );
	} );

	it( 'falls back to a generic message that includes the code', () => {
		const unknown = describeError( {
			code: 'some_new_code',
			message: 'Server text',
		} );

		expect( unknown.message ).toMatch( /Something went wrong/ );
		expect( unknown.message ).toContain( 'some_new_code' );
		expect( unknown.message ).not.toContain( 'Server text' );
		expect( unknown.field ).toBeNull();
	} );

	it( 'handles rejections that are not REST errors', () => {
		expect( describeError( undefined ).code ).toBe( 'unknown' );
		expect( describeError( new Error( 'boom' ) ).message ).toMatch(
			/Something went wrong \(unknown\)/
		);
		expect( describeError( { code: 'fetch_error' } ).message ).toMatch(
			/could not reach this site/
		);
	} );
} );
