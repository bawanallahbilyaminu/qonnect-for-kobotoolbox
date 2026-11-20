/**
 * Field Selector state helpers: grouping, the summary and the changes to
 * send. Pure functions, so the rules are easy to test.
 */

export const ALLOWED = 'allowed';
export const BLOCKED = 'blocked';

/**
 * Fields that store an answer (notes have none and no policy).
 *
 * @param {Object[]} fields Schema fields.
 * @return {Object[]} Value fields.
 */
export function valueFields( fields ) {
	return fields.filter( ( field ) => field.has_value );
}

/**
 * Policy by path, Blocked unless the server says otherwise (default deny).
 *
 * @param {Object[]} fields Schema fields.
 * @return {Object<string, string>} Policy by path.
 */
export function policiesOf( fields ) {
	return Object.fromEntries(
		valueFields( fields ).map( ( field ) => [
			field.path,
			ALLOWED === field.policy ? ALLOWED : BLOCKED,
		] )
	);
}

/**
 * Value fields grouped by their group, in form order. Fields outside any
 * group come first under a null group.
 *
 * @param {Object[]} fields Schema fields.
 * @return {Array<{path: (string|null), repeat: boolean, fields: Object[]}>} Groups.
 */
export function groupFields( fields ) {
	const groups = new Map();
	valueFields( fields ).forEach( ( field ) => {
		const path = field.group_path || null;
		if ( ! groups.has( path ) ) {
			groups.set( path, {
				path,
				repeat: !! field.repeat_path,
				fields: [],
			} );
		}
		groups.get( path ).fields.push( field );
	} );
	const list = [ ...groups.values() ];
	return [
		...list.filter( ( group ) => null === group.path ),
		...list.filter( ( group ) => null !== group.path ),
	];
}

/**
 * Counts for the summary.
 *
 * @param {Object[]}               fields Schema fields.
 * @param {Object<string, string>} draft  Policy by path.
 * @return {{fields: number, shared: number, blocked: number, sensitiveShared: number}} Counts.
 */
export function summarise( fields, draft ) {
	const values = valueFields( fields );
	const shared = values.filter(
		( field ) => ALLOWED === draft[ field.path ]
	);
	return {
		fields: values.length,
		shared: shared.length,
		blocked: values.length - shared.length,
		sensitiveShared: shared.filter( ( field ) => field.needs_confirmation )
			.length,
	};
}

/**
 * What to send: only the fields whose policy changed, and the changed
 * sensitive fields being shared (each one confirmed in the UI).
 *
 * @param {Object[]}               fields Schema fields.
 * @param {Object<string, string>} saved  Saved policy by path.
 * @param {Object<string, string>} draft  Edited policy by path.
 * @return {{policies: Object<string, string>, confirmSensitive: string[]}} Request body parts.
 */
export function changesToSave( fields, saved, draft ) {
	const policies = {};
	const confirmSensitive = [];
	valueFields( fields ).forEach( ( field ) => {
		const next = draft[ field.path ];
		if ( next === saved[ field.path ] ) {
			return;
		}
		policies[ field.path ] = next;
		if ( ALLOWED === next && field.needs_confirmation ) {
			confirmSensitive.push( field.path );
		}
	} );
	return { policies, confirmSensitive };
}
