/**
 * qonnect/v1 connection and form routes through `@wordpress/api-fetch`. WordPress core
 * sets apiFetch's root URL and wp_rest nonce middleware when wp-api-fetch
 * loads on an admin page, so these calls carry the nonce the routes require.
 *
 * Tokens are passed straight through to the request body; nothing here keeps
 * or logs them.
 */
import apiFetch from '@wordpress/api-fetch';

const BASE = '/qonnect/v1/connections';

export function listConnections() {
	return apiFetch( { path: BASE } );
}

export function createConnection( { name, serverUrl, token } ) {
	return apiFetch( {
		path: BASE,
		method: 'POST',
		data: { name, server_url: serverUrl, token },
	} );
}

export function renameConnection( id, name ) {
	return apiFetch( {
		path: `${ BASE }/${ id }`,
		method: 'PATCH',
		data: { name },
	} );
}

export function replaceCredentials( id, { serverUrl, token } ) {
	return apiFetch( {
		path: `${ BASE }/${ id }/credentials`,
		method: 'PUT',
		data: { server_url: serverUrl, token },
	} );
}

export function verifyConnection( id ) {
	return apiFetch( { path: `${ BASE }/${ id }/verify`, method: 'POST' } );
}

export function deleteConnection( id ) {
	return apiFetch( { path: `${ BASE }/${ id }`, method: 'DELETE' } );
}

const FORMS = '/qonnect/v1/forms';

export function listAssets( connectionId, { page = 1, perPage = 25 } = {} ) {
	return apiFetch( {
		path: `${ BASE }/${ connectionId }/assets?page=${ page }&per_page=${ perPage }`,
	} );
}

export function importForm( connectionId, assetUid ) {
	return apiFetch( {
		path: FORMS,
		method: 'POST',
		data: { connection_id: connectionId, asset_uid: assetUid },
	} );
}

export function getSchema( formId ) {
	return apiFetch( { path: `${ FORMS }/${ formId }/schema` } );
}

export function savePolicies( formId, policies, confirmSensitive ) {
	return apiFetch( {
		path: `${ FORMS }/${ formId }/policies`,
		method: 'PUT',
		data: { policies, confirm_sensitive: confirmSensitive },
	} );
}

export function publishForm( formId, published ) {
	return apiFetch( {
		path: `${ FORMS }/${ formId }/publish`,
		method: 'PUT',
		data: { published },
	} );
}

export function getSettings( formId ) {
	return apiFetch( { path: `${ FORMS }/${ formId }/settings` } );
}

export function saveSettings( formId, changes ) {
	return apiFetch( {
		path: `${ FORMS }/${ formId }/settings`,
		method: 'PUT',
		data: changes,
	} );
}

const API = '/qonnect/v1';

export function getStatus() {
	return apiFetch( { path: `${ API }/status` } );
}

export function syncNow( formId ) {
	return apiFetch( { path: `${ FORMS }/${ formId }/sync`, method: 'POST' } );
}

export function deleteStoredData( formId ) {
	return apiFetch( {
		path: `${ FORMS }/${ formId }/data`,
		method: 'DELETE',
	} );
}

export function getDismissed() {
	return apiFetch( { path: `${ API }/dismissed` } );
}

export function dismiss( id ) {
	return apiFetch( {
		path: `${ API }/dismissed`,
		method: 'POST',
		data: { id },
	} );
}

export function getPrivacy() {
	return apiFetch( { path: `${ API }/privacy` } );
}

export function getLog() {
	return apiFetch( { path: `${ API }/log` } );
}

export function setLogEnabled( enabled ) {
	return apiFetch( {
		path: `${ API }/log`,
		method: 'PUT',
		data: { enabled },
	} );
}

export function clearLog() {
	return apiFetch( { path: `${ API }/log`, method: 'DELETE' } );
}
