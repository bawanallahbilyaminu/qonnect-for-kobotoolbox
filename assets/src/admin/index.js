/**
 * Qonnect admin app entry: mounts into #qonnect-admin-root on the plugin's
 * own admin page (the script is not loaded anywhere else).
 */
import { createElement, createRoot } from '@wordpress/element';
import domReady from '@wordpress/dom-ready';
import App from './App';
import './admin.scss';

export const ROOT_ID = 'qonnect-admin-root';

domReady( () => {
	const root = document.getElementById( ROOT_ID );
	if ( root ) {
		createRoot( root ).render( <App page={ root.dataset.page } /> );
	}
} );
