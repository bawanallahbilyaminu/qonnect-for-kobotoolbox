/**
 * Jest setup: DOM matchers, and a guard that fails any test which writes to
 * the console (the admin app must never log, and tokens must never appear).
 */
import '@testing-library/jest-dom';

const fail = ( method ) =>
	jest.spyOn( console, method ).mockImplementation( ( ...args ) => {
		throw new Error( `console.${ method } called: ${ args.join( ' ' ) }` );
	} );

beforeEach( () => {
	fail( 'log' );
	fail( 'info' );
	fail( 'error' );
} );

afterEach( () => {
	jest.restoreAllMocks();
} );

// jsdom has no ResizeObserver; @wordpress/components' Placeholder uses one.
if ( 'undefined' === typeof window.ResizeObserver ) {
	window.ResizeObserver = class {
		observe() {}
		unobserve() {}
		disconnect() {}
	};
}
