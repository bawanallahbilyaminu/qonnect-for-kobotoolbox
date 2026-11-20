/**
 * Submissions Map block (FR-42): container and text alternative rendered on
 * the server (src/Blocks/Renderers/MapRenderer.php), map drawn by view.js.
 */
import { registerBlockType } from '@wordpress/blocks';
import metadata from './block.json';
import Edit from './edit';
import './style.scss';

registerBlockType( metadata.name, {
	edit: Edit,
	save: () => null,
} );
