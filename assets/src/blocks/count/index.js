/**
 * Submission Count block (FR-40): rendered on the server from the local
 * tables; see src/Blocks/Renderers/CountRenderer.php.
 */
import { registerBlockType } from '@wordpress/blocks';
import metadata from './block.json';
import Edit from './edit';
import './style.scss';

registerBlockType( metadata.name, {
	edit: Edit,
	save: () => null,
} );
