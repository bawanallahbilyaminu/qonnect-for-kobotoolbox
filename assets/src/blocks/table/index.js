/**
 * Data Table block (FR-41): first page rendered on the server (see
 * src/Blocks/Renderers/TableRenderer.php), the other pages by view.js.
 */
import { registerBlockType } from '@wordpress/blocks';
import metadata from './block.json';
import Edit from './edit';
import './style.scss';

registerBlockType( metadata.name, {
	edit: Edit,
	save: () => null,
} );
