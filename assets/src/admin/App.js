/**
 * Admin app shell. Each admin page (Connections, Forms, Privacy, Status) prints the same mount
 * point with a data-page attribute; the shell shows that page's screen.
 */
import { createElement } from '@wordpress/element';
import ConnectionsPage from './connections/ConnectionsPage';
import FormsPage from './forms/FormsPage';
import PrivacyPage from './privacy/PrivacyPage';
import StatusPage from './status/StatusPage';

export const PAGES = {
	connections: ConnectionsPage,
	forms: FormsPage,
	privacy: PrivacyPage,
	status: StatusPage,
};

/**
 * @param {Object} props
 * @param {string} props.page Screen name from data-page.
 */
export default function App( { page } ) {
	const Page = PAGES[ page ] || ConnectionsPage;
	return (
		<div className="qonnect-app">
			<Page />
		</div>
	);
}
