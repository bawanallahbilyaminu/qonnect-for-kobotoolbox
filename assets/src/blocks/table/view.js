/**
 * Data Table front end: enhances every server-rendered table on the page.
 */
import { initTable } from './pager';

const start = () =>
	document
		.querySelectorAll( '[data-qonnect-table]' )
		.forEach( ( root ) => initTable( root ) );

if ( 'loading' === document.readyState ) {
	document.addEventListener( 'DOMContentLoaded', start );
} else {
	start();
}
