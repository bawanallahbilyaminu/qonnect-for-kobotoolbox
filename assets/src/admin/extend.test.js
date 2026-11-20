/**
 * Extension points of the admin app: without anything registered, each
 * shows the app's own content; registered panels render in order.
 */
import { createElement } from '@wordpress/element';
import { render, screen } from '@testing-library/react';
import { addFilter, removeAllFilters } from '@wordpress/hooks';
import { componentFor, Sections } from './extend';
import { describeError } from './errors';

afterEach( () => {
	removeAllFilters( 'qonnect.admin.sections.test' );
	removeAllFilters( 'qonnect.admin.component.test' );
	removeAllFilters( 'qonnect.admin.messages' );
} );

const Own = () => <p>Own</p>;

describe( 'extension points', () => {
	it( 'shows only the app’s own content when nothing is registered', () => {
		const { container } = render( <Sections screen="test" formId={ 1 } /> );

		expect( container ).toBeEmptyDOMElement();
		expect( componentFor( 'test', Own ) ).toBe( Own );
		expect( describeError( { code: 'qonnect_example' } ).message ).toMatch(
			/Something went wrong \(qonnect_example\)/
		);
	} );

	it( 'renders registered panels in order with the screen’s props', () => {
		addFilter( 'qonnect.admin.sections.test', 'test/a', ( items ) => [
			...items,
			{ name: 'a', Component: ( { formId } ) => <p>A { formId }</p> },
		] );
		addFilter( 'qonnect.admin.sections.test', 'test/b', ( items ) => [
			...items,
			{ name: 'b', Component: () => <p>B</p> },
			{ name: 'broken' },
		] );

		render( <Sections screen="test" formId={ 7 } /> );

		expect(
			screen.getAllByText( /^(A 7|B)$/ ).map( ( p ) => p.textContent )
		).toEqual( [ 'A 7', 'B' ] );
	} );

	it( 'lets a component and error messages be added', () => {
		const Other = () => <p>Other</p>;
		addFilter( 'qonnect.admin.component.test', 'test/c', () => Other );
		addFilter( 'qonnect.admin.messages', 'test/m', ( messages ) => ( {
			...messages,
			qonnect_example: () => 'Example message',
			qonnect_forbidden: () => 'Never used',
		} ) );

		expect( componentFor( 'test', Own ) ).toBe( Other );
		expect( describeError( { code: 'qonnect_example' } ).message ).toBe(
			'Example message'
		);
		expect(
			describeError( { code: 'qonnect_forbidden' } ).message
		).not.toBe( 'Never used' );
	} );
} );
