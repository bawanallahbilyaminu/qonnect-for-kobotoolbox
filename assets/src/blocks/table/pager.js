/**
 * Data Table front end (FR-41): paging, sorting and search on a table the
 * server rendered, with the other pages from `/qonnect/v1/data/{form}?display=1`
 * (values arrive as text in the form's display formats, so pages look the
 * same as the first). Plain DOM, no dependencies; every value is set with
 * textContent, never as HTML.
 */

/**
 * The /data URL for a state.
 *
 * @param {Object} config Block config from data-qonnect-table.
 * @param {Object} state  page, sort, order, search.
 * @param {string} base   Page URL to resolve against.
 * @return {string} URL.
 */
export function dataUrl( config, state, base ) {
	const url = new URL( config.rest, base );
	url.searchParams.set( 'fields', config.fields.join( ',' ) );
	url.searchParams.set( 'display', '1' );
	url.searchParams.set( 'page', String( state.page ) );
	url.searchParams.set( 'per_page', String( config.perPage ) );
	url.searchParams.set( 'sort', state.sort );
	url.searchParams.set( 'order', state.order );
	if ( state.search ) {
		url.searchParams.set( 'search', state.search );
	}
	return url.toString();
}

/**
 * "Page %1$d of %2$d" with the numbers.
 *
 * @param {string} template Translated template.
 * @param {number} page     Page.
 * @param {number} pages    Pages.
 * @return {string} Text.
 */
export function pageText( template, page, pages ) {
	return template
		.replace( '%1$d', String( page ) )
		.replace( '%2$d', String( pages ) );
}

/**
 * Replaces the body rows.
 *
 * @param {HTMLElement} tbody   Table body.
 * @param {Object[]}    columns Column specs: path, label.
 * @param {Object[]}    rows    Rows from /data: values by path.
 */
export function renderRows( tbody, columns, rows ) {
	const doc = tbody.ownerDocument;
	while ( tbody.firstChild ) {
		tbody.removeChild( tbody.firstChild );
	}
	rows.forEach( ( row ) => {
		const tr = doc.createElement( 'tr' );
		columns.forEach( ( column ) => {
			const td = doc.createElement( 'td' );
			td.setAttribute( 'data-label', column.label );
			const value = row.values ? row.values[ column.path ] : '';
			td.textContent =
				null === value || undefined === value ? '' : String( value );
			tr.appendChild( td );
		} );
		tbody.appendChild( tr );
	} );
}

/**
 * Wires one server-rendered table.
 *
 * @param {HTMLElement}   root    Block wrapper with data-qonnect-table.
 * @param {typeof fetch=} fetcher fetch (tests pass a double).
 * @return {Object|null} Controller with load(), for tests; null when the config is unreadable.
 */
export function initTable( root, fetcher = window.fetch.bind( window ) ) {
	let config;
	try {
		config = JSON.parse( root.getAttribute( 'data-qonnect-table' ) || '' );
	} catch {
		return null;
	}
	const strings = config.strings || {};
	const state = {
		page: 1,
		pages: config.pages || 1,
		sort: '_submission_time',
		order: 'desc',
		search: '',
	};
	const tbody = root.querySelector( 'tbody' );
	const nav = root.querySelector( '.qonnect-table__pages' );
	const prev = root.querySelector( '.qonnect-table__prev' );
	const next = root.querySelector( '.qonnect-table__next' );
	const pageLabel = root.querySelector( '.qonnect-table__page' );
	const status = root.querySelector( '.qonnect-table__status' );
	const empty = root.querySelector( '.qonnect-table__empty' );
	const search = root.querySelector( '.qonnect-table__search' );
	const table = root.querySelector( 'table' );
	const sortBar = root.querySelector( '.qonnect-table__sortbar' );
	const sortField = root.querySelector( '.qonnect-table__sort-field' );
	const sortOrder = root.querySelector( '.qonnect-table__sort-order' );

	const updateControls = () => {
		if ( nav ) {
			nav.hidden = state.pages <= 1;
		}
		if ( prev ) {
			prev.disabled = state.page <= 1;
		}
		if ( next ) {
			next.disabled = state.page >= state.pages;
		}
		if ( pageLabel ) {
			pageLabel.textContent = pageText(
				strings.page || '%1$d / %2$d',
				state.page,
				state.pages
			);
		}
		if ( sortField && sortField.value !== state.sort ) {
			sortField.value = state.sort;
		}
		if ( sortOrder && sortOrder.value !== state.order ) {
			sortOrder.value = state.order;
		}
		root.querySelectorAll( 'th' ).forEach( ( th ) => {
			const button = th.querySelector( '.qonnect-table__sort' );
			const path = button ? button.getAttribute( 'data-path' ) : null;
			if ( path && path === state.sort ) {
				th.setAttribute(
					'aria-sort',
					'asc' === state.order ? 'ascending' : 'descending'
				);
			} else {
				th.removeAttribute( 'aria-sort' );
			}
		} );
	};

	const load = async () => {
		if ( status ) {
			status.textContent = strings.loading || '';
		}
		root.setAttribute( 'aria-busy', 'true' );
		try {
			const response = await fetcher(
				dataUrl( config, state, window.location.href ),
				{ credentials: 'omit', headers: { Accept: 'application/json' } }
			);
			if ( ! response.ok ) {
				let message = strings.error;
				if ( 409 === response.status ) {
					message = strings.searchUnavailable;
				} else if ( 429 === response.status ) {
					message = strings.tooMany;
				}
				if ( status ) {
					status.textContent = message || '';
				}
				return;
			}
			const body = await response.json();
			renderRows( tbody, config.columns, body.rows || [] );
			state.pages = body.total_pages || 1;
			if ( empty ) {
				empty.textContent = strings.empty || empty.textContent;
				empty.hidden = ( body.rows || [] ).length > 0;
			}
			updateControls();
			if ( status ) {
				const sorted = config.columns.find(
					( column ) => column.path === state.sort
				);
				status.textContent = [
					pageText( strings.page || '', state.page, state.pages ),
					sorted && strings.sortBy
						? strings.sortBy.replace( '%s', sorted.label )
						: '',
				]
					.filter( Boolean )
					.join( '. ' );
			}
		} catch {
			if ( status ) {
				status.textContent = strings.error || '';
			}
		} finally {
			root.removeAttribute( 'aria-busy' );
		}
	};

	if ( prev ) {
		prev.addEventListener( 'click', () => {
			if ( state.page > 1 ) {
				state.page -= 1;
				load();
			}
		} );
	}
	if ( next ) {
		next.addEventListener( 'click', () => {
			if ( state.page < state.pages ) {
				state.page += 1;
				load();
			}
		} );
	}
	root.querySelectorAll( '.qonnect-table__sort' ).forEach( ( button ) => {
		button.addEventListener( 'click', () => {
			const path = button.getAttribute( 'data-path' );
			if ( path === state.sort ) {
				state.order = 'asc' === state.order ? 'desc' : 'asc';
			} else {
				state.sort = path;
				state.order = 'asc';
			}
			state.page = 1;
			load();
		} );
	} );
	if ( sortBar && sortField && sortOrder ) {
		// Narrow screens: the same sort as the column buttons, from two
		// labelled selects (keyboard and screen readers work natively).
		sortBar.hidden = false;
		const onSort = () => {
			state.sort = sortField.value;
			state.order = 'asc' === sortOrder.value ? 'asc' : 'desc';
			state.page = 1;
			load();
		};
		sortField.addEventListener( 'change', onSort );
		sortOrder.addEventListener( 'change', onSort );
	}
	if ( search ) {
		search.hidden = false;
		search.addEventListener( 'submit', ( event ) => {
			event.preventDefault();
			const input = search.querySelector( 'input' );
			state.search = input ? input.value.trim() : '';
			state.page = 1;
			load();
		} );
	}
	if ( table ) {
		table.classList.add( 'is-enhanced' );
	}
	updateControls();
	return { load, state };
}
