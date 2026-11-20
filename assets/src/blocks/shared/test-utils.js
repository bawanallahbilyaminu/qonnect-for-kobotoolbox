/**
 * Renders a block's Edit component with real attribute state, the way the
 * editor does.
 */
import { createElement, useState } from '@wordpress/element';
import { render } from '@testing-library/react';

export const PUBLISHED_GROUPED = {
	id: 12,
	name: 'Household survey',
	published: true,
	deployed: true,
	embeddable: true,
	languages: [ 'English (en)', 'Hausa (ha)' ],
	login_warning: 'none',
};

export const PUBLISHED_GEO = {
	id: 14,
	name: 'Water points',
	published: true,
	deployed: true,
	embeddable: true,
	languages: [ 'default' ],
	login_warning: 'login_required',
};

export const UNPUBLISHED = {
	id: 13,
	name: 'Staff only survey',
	published: false,
	deployed: true,
	embeddable: true,
	languages: [ 'default' ],
	login_warning: 'none',
};

/**
 * @param {(props: Object) => Object} Edit       Block edit component.
 * @param {Object}                    attributes Initial attributes.
 * @return {{attributes: () => Object}} The current attributes.
 */
export function renderEdit( Edit, attributes ) {
	let current = attributes;
	function Harness() {
		const [ state, setState ] = useState( attributes );
		current = state;
		return (
			<Edit
				attributes={ state }
				setAttributes={ ( changes ) =>
					setState( ( previous ) => ( { ...previous, ...changes } ) )
				}
			/>
		);
	}
	render( <Harness /> );
	return { attributes: () => current };
}
