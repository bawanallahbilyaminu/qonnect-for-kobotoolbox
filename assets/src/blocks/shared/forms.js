/**
 * Forms for the block editor: the published ones (FR-16), and a form's
 * schema as editors may read it (shared fields in full).
 */
import { useEffect, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';

/**
 * Published forms, for a picker. Managers get every form from the route;
 * blocks only offer published ones.
 *
 * @return {Promise<Object[]>} Forms: id, name, published, deployed, embeddable, languages, login_warning.
 */
export function fetchPublishedForms() {
	return apiFetch( { path: '/qonnect/v1/forms' } ).then( ( forms ) =>
		( Array.isArray( forms ) ? forms : [] ).filter(
			( form ) => form.published
		)
	);
}

/**
 * A form's schema (only shared fields have types and choices).
 *
 * @param {number} formId Form id.
 * @return {Promise<Object>} Schema.
 */
export function fetchSchema( formId ) {
	return apiFetch( { path: `/qonnect/v1/forms/${ formId }/schema` } );
}

/**
 * Loads the published forms once per editor mount.
 *
 * @return {{forms: Object[]|null, error: Object|null}} State; forms is null while loading.
 */
export function usePublishedForms() {
	const [ state, setState ] = useState( { forms: null, error: null } );
	useEffect( () => {
		let current = true;
		fetchPublishedForms()
			.then( ( forms ) => current && setState( { forms, error: null } ) )
			.catch( ( error ) => current && setState( { forms: [], error } ) );
		return () => {
			current = false;
		};
	}, [] );
	return state;
}

/**
 * Loads a form's schema when the id changes.
 *
 * @param {number} formId Form id (0 for none).
 * @return {{schema: Object|null, error: Object|null}} State.
 */
export function useSchema( formId ) {
	const [ state, setState ] = useState( { schema: null, error: null } );
	useEffect( () => {
		let current = true;
		setState( { schema: null, error: null } );
		if ( formId ) {
			fetchSchema( formId )
				.then(
					( schema ) => current && setState( { schema, error: null } )
				)
				.catch(
					( error ) => current && setState( { schema: null, error } )
				);
		}
		return () => {
			current = false;
		};
	}, [ formId ] );
	return state;
}

/**
 * Shared fields a count can filter on: choice, number and date questions
 * outside repeats (the indexed fields, as on the server).
 *
 * @param {Object|null} schema Schema.
 * @return {Object[]} Fields.
 */
export function filterableFields( schema ) {
	const types = [ 'select_one', 'integer', 'decimal', 'date' ];
	return ( ( schema && schema.fields ) || [] ).filter(
		( field ) =>
			'allowed' === field.policy &&
			! field.repeat_path &&
			types.includes( field.type )
	);
}
