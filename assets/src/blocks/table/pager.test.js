/**
 * Data Table front end: the other pages, sorting and search through /data.
 */
import { screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { dataUrl, initTable, pageText } from './pager';

const CONFIG = {
	rest: 'https://site.test/?rest_route=/qonnect/v1/data/12',
	fields: [ '_submission_time', 'household/size' ],
	columns: [
		{ path: '_submission_time', label: 'Submitted', sortable: true },
		{ path: 'household/size', label: 'Household size', sortable: true },
	],
	perPage: 2,
	total: 3,
	pages: 2,
	strings: {
		page: 'Page %1$d of %2$d',
		loading: 'Loading…',
		empty: 'No submissions match.',
		error: 'Could not load.',
		searchUnavailable: 'Search waits for the sync.',
		tooMany: 'Too many requests.',
		sortBy: 'Sorted by %s',
	},
};

function markup( search = true ) {
	document.body.innerHTML = `
		<div class="wp-block-qonnect-table" data-qonnect-table='${ JSON.stringify(
			CONFIG
		) }'>
			${
				search
					? '<form class="qonnect-table__search" hidden><input type="search"><button type="submit">Search</button></form>'
					: ''
			}
			<div class="qonnect-table__sortbar" hidden>
				<label for="t-sort">Sort by</label>
				<select id="t-sort" class="qonnect-table__sort-field">
					<option value="_submission_time" selected>Submitted</option>
					<option value="household/size">Household size</option>
				</select>
				<label for="t-order">Order</label>
				<select id="t-order" class="qonnect-table__sort-order">
					<option value="desc" selected>Descending</option>
					<option value="asc">Ascending</option>
				</select>
			</div>
			<table><thead><tr>
				<th scope="col" aria-sort="descending"><button class="qonnect-table__sort" data-path="_submission_time">Submitted</button></th>
				<th scope="col"><button class="qonnect-table__sort" data-path="household/size">Household size</button></th>
			</tr></thead><tbody><tr><td>first</td><td>3</td></tr></tbody></table>
			<p class="qonnect-table__empty" hidden>No submissions yet.</p>
			<nav class="qonnect-table__pages" hidden>
				<button class="qonnect-table__prev" disabled>Previous</button>
				<span class="qonnect-table__page">Page 1 of 2</span>
				<button class="qonnect-table__next">Next</button>
			</nav>
			<p class="qonnect-table__status" role="status"></p>
		</div>`;
	return document.querySelector( '[data-qonnect-table]' );
}

const ok = ( body ) =>
	Promise.resolve( {
		ok: true,
		status: 200,
		json: () => Promise.resolve( body ),
	} );

const page2 = {
	total: 3,
	total_pages: 2,
	rows: [
		{
			values: {
				_submission_time: '2 Feb 2026',
				'household/size': '<img src=x onerror=alert(1)>',
			},
		},
	],
};

describe( 'Data Table pager', () => {
	it( 'builds the /data URL with display formats and the state', () => {
		const url = new URL(
			dataUrl(
				CONFIG,
				{ page: 2, sort: 'household/size', order: 'asc', search: 'x' },
				'https://site.test/report/'
			)
		);
		expect( url.searchParams.get( 'rest_route' ) ).toBe(
			'/qonnect/v1/data/12'
		);
		expect( url.searchParams.get( 'fields' ) ).toBe(
			'_submission_time,household/size'
		);
		expect( url.searchParams.get( 'display' ) ).toBe( '1' );
		expect( url.searchParams.get( 'page' ) ).toBe( '2' );
		expect( url.searchParams.get( 'per_page' ) ).toBe( '2' );
		expect( url.searchParams.get( 'sort' ) ).toBe( 'household/size' );
		expect( url.searchParams.get( 'order' ) ).toBe( 'asc' );
		expect( url.searchParams.get( 'search' ) ).toBe( 'x' );
		expect( pageText( 'Page %1$d of %2$d', 2, 5 ) ).toBe( 'Page 2 of 5' );
	} );

	it( 'shows the controls and loads the next page as text', async () => {
		const root = markup();
		const fetcher = jest.fn( () => ok( page2 ) );
		initTable( root, fetcher );

		expect( root.querySelector( '.qonnect-table__pages' ).hidden ).toBe(
			false
		);
		expect( root.querySelector( '.qonnect-table__search' ).hidden ).toBe(
			false
		);

		root.querySelector( '.qonnect-table__next' ).click();
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

		const [ url, options ] = fetcher.mock.calls[ 0 ];
		expect( new URL( url ).searchParams.get( 'page' ) ).toBe( '2' );
		expect( options.credentials ).toBe( 'omit' );
		const cells = root.querySelectorAll( 'tbody td' );
		expect( cells[ 1 ].textContent ).toBe( '<img src=x onerror=alert(1)>' );
		expect( root.querySelector( 'tbody img' ) ).toBeNull();
		expect( cells[ 1 ].getAttribute( 'data-label' ) ).toBe(
			'Household size'
		);
		expect( root.querySelector( '.qonnect-table__page' ).textContent ).toBe(
			'Page 2 of 2'
		);
		expect( root.querySelector( '.qonnect-table__next' ).disabled ).toBe(
			true
		);
		expect( root.querySelector( '.qonnect-table__prev' ).disabled ).toBe(
			false
		);
	} );

	it( 'sorts by a column and marks it for screen readers', async () => {
		const root = markup();
		const fetcher = jest.fn( () => ok( page2 ) );
		initTable( root, fetcher );

		root.querySelector( '[data-path="household/size"]' ).click();
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

		const url = new URL( fetcher.mock.calls[ 0 ][ 0 ] );
		expect( url.searchParams.get( 'sort' ) ).toBe( 'household/size' );
		expect( url.searchParams.get( 'order' ) ).toBe( 'asc' );
		const heads = root.querySelectorAll( 'th' );
		expect( heads[ 1 ].getAttribute( 'aria-sort' ) ).toBe( 'ascending' );
		expect( heads[ 0 ].hasAttribute( 'aria-sort' ) ).toBe( false );
		expect(
			root.querySelector( '.qonnect-table__status' ).textContent
		).toBe( 'Page 1 of 2. Sorted by Household size' );
	} );

	it( 'sorts from the narrow-screen Sort by control, by keyboard', async () => {
		const user = userEvent.setup();
		const root = markup();
		const fetcher = jest.fn( () => ok( page2 ) );
		initTable( root, fetcher );

		const bar = root.querySelector( '.qonnect-table__sortbar' );
		expect( bar.hidden ).toBe( false );
		const field = screen.getByLabelText( 'Sort by' );
		const order = screen.getByLabelText( 'Order' );

		// Tab to the control and pick a column with the keyboard.
		field.focus();
		expect( field ).toHaveFocus();
		await user.selectOptions( field, 'household/size' );
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
		let url = new URL( fetcher.mock.calls[ 0 ][ 0 ] );
		expect( url.searchParams.get( 'sort' ) ).toBe( 'household/size' );
		expect( url.searchParams.get( 'order' ) ).toBe( 'desc' );
		expect( url.searchParams.get( 'page' ) ).toBe( '1' );
		expect(
			root.querySelectorAll( 'th' )[ 1 ].getAttribute( 'aria-sort' )
		).toBe( 'descending' );

		await user.tab();
		expect( order ).toHaveFocus();
		await user.selectOptions( order, 'asc' );
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
		url = new URL( fetcher.mock.calls[ 1 ][ 0 ] );
		expect( url.searchParams.get( 'order' ) ).toBe( 'asc' );

		// The column buttons and the control stay in step.
		root.querySelector( '[data-path="_submission_time"]' ).click();
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
		expect( field.value ).toBe( '_submission_time' );
		expect( order.value ).toBe( 'asc' );
	} );

	it( 'says when search waits for a sync or the site is busy', async () => {
		const root = markup();
		const fetcher = jest
			.fn()
			.mockResolvedValueOnce( { ok: false, status: 409 } )
			.mockResolvedValueOnce( { ok: false, status: 429 } );
		initTable( root, fetcher );

		root.querySelector( 'input' ).value = 'Site 3';
		root.querySelector( 'form' ).dispatchEvent(
			new Event( 'submit', { bubbles: true, cancelable: true } )
		);
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
		expect(
			new URL( fetcher.mock.calls[ 0 ][ 0 ] ).searchParams.get( 'search' )
		).toBe( 'Site 3' );
		expect(
			root.querySelector( '.qonnect-table__status' ).textContent
		).toBe( 'Search waits for the sync.' );
		expect( root.querySelector( 'tbody td' ).textContent ).toBe( 'first' );

		root.querySelector( '.qonnect-table__next' ).click();
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
		expect(
			root.querySelector( '.qonnect-table__status' ).textContent
		).toBe( 'Too many requests.' );
	} );

	it( 'ignores a table with an unreadable config', () => {
		document.body.innerHTML =
			'<div data-qonnect-table="not json"><table><tbody></tbody></table></div>';
		expect(
			initTable(
				document.querySelector( '[data-qonnect-table]' ),
				jest.fn()
			)
		).toBeNull();
	} );
} );
