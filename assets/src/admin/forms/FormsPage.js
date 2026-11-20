/**
 * Forms screen: the list of a connection's Kobo forms, or the Field
 * Selector of one imported form. Which one is in the URL (`connection` and
 * `form` ids), so Back and reload work.
 */
import { createElement } from '@wordpress/element';
import { useUrlIds } from '../navigation';
import FieldSelector from './FieldSelector';
import FormsList from './FormsList';

export default function FormsPage() {
	const [ ids, go ] = useUrlIds( [ 'connection', 'form' ] );

	if ( ids.form ) {
		return (
			<FieldSelector
				key={ ids.form }
				formId={ ids.form }
				onBack={ () => go( { form: null } ) }
			/>
		);
	}
	return (
		<FormsList
			connectionId={ ids.connection }
			onConnection={ ( id ) => go( { connection: id, form: null } ) }
			onOpenForm={ ( formId ) => go( { form: formId } ) }
		/>
	);
}
