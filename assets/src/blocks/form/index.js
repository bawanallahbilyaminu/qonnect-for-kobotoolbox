/**
 * Kobo Form block (FR-20): rendered on the server; see
 * src/Blocks/Renderers/FormRenderer.php.
 */
import { registerBlockType } from '@wordpress/blocks';
import metadata from './block.json';
import Edit from './edit';
import './style.scss';

registerBlockType( metadata.name, {
	edit: Edit,
	save: () => null,
} );
