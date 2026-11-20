/**
 * Extension points of the admin app, through @wordpress/hooks filters
 * named `qonnect.admin.<name>`. Another script loaded after this app (on
 * the plugin's screens) can add panels before the app renders on DOM
 * ready; without one, each point shows only the app's own content.
 *
 *   sections.<screen>  panels added to a screen: an array of
 *                      { name, Component }, each rendered with the
 *                      screen's context as props
 *   component.<name>   a component that replaces one of the app's own
 *   messages           more error messages by code: { code: (data, message) => string }
 */
import { createElement, Fragment } from '@wordpress/element';
import { applyFilters } from '@wordpress/hooks';

/**
 * The filtered value of an extension point.
 *
 * @param {string} name    Extension point.
 * @param {*}      value   The app's own value.
 * @param {Object} context What the screen passes along.
 * @return {*} Value.
 */
export function extended( name, value, context = {} ) {
	return applyFilters( `qonnect.admin.${ name }`, value, context );
}

/**
 * Panels added to a screen.
 *
 * @param {string} screen  Screen, such as "formScreen".
 * @param {Object} context Props for each panel.
 * @return {Array<{name: string, Component: Function}>} Entries.
 */
export function sectionsFor( screen, context = {} ) {
	const items = extended( `sections.${ screen }`, [], context );
	return Array.isArray( items )
		? items.filter(
				( item ) =>
					item &&
					'string' === typeof item.name &&
					'function' === typeof item.Component
			)
		: [];
}

/**
 * Renders the panels added to a screen, in order.
 *
 * @param {Object} props
 * @param {string} props.screen Screen.
 */
export function Sections( { screen, ...context } ) {
	const items = sectionsFor( screen, context );
	return (
		<Fragment>
			{ items.map( ( { name, Component } ) => (
				<Component key={ name } { ...context } />
			) ) }
		</Fragment>
	);
}

/**
 * A component of the app, or the one that replaces it.
 *
 * @param {string}   name     Component name.
 * @param {Function} Fallback The app's own component.
 * @return {Function} Component.
 */
export function componentFor( name, Fallback ) {
	const Component = extended( `component.${ name }`, Fallback );
	return 'function' === typeof Component ? Component : Fallback;
}
