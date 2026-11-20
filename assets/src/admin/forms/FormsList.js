/**
 * Forms list (FR-10, FR-11, FR-25): pick a connection, page through
 * its Kobo surveys, import a form or refresh one already imported.
 */
import {
	createElement,
	Fragment,
	useCallback,
	useEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	Notice,
	SelectControl,
	Spinner,
	VisuallyHidden,
} from '@wordpress/components';
import { speak } from '@wordpress/a11y';
import { importForm, listAssets, listConnections } from '../api';
import { describeError } from '../errors';
import { formatCount, formatDateTime } from './format';
import ImportChanges from './ImportChanges';
import LoginWarning, {
	AnonymousHelpLink,
	loginStatus,
	WARNING_NONE,
} from './LoginWarning';

export const PER_PAGE = 25;

const CONNECTIONS_URL = 'admin.php?page=qonnect';

/**
 * Anonymous submissions for display.
 *
 * @param {boolean|null} value From the asset list.
 * @return {string} Text.
 */
function anonymousText( value ) {
	if ( true === value ) {
		return __( 'Allowed', 'qonnect-for-kobotoolbox' );
	}
	return false === value
		? __( 'Not allowed', 'qonnect-for-kobotoolbox' )
		: __( 'Unknown', 'qonnect-for-kobotoolbox' );
}

/**
 * Import button text.
 *
 * @param {boolean} busy     Import running.
 * @param {boolean} imported Already on this site.
 * @return {string} Text.
 */
function importLabel( busy, imported ) {
	if ( busy ) {
		return __( 'Checking with Kobo…', 'qonnect-for-kobotoolbox' );
	}
	return imported
		? __( 'Refresh from Kobo', 'qonnect-for-kobotoolbox' )
		: __( 'Import', 'qonnect-for-kobotoolbox' );
}

/**
 * Error codes that mean the connection's token must be re-entered.
 */
const TOKEN_CODES = [ 'qonnect_needs_reauth', 'qonnect_invalid_token' ];

/**
 * A button whose visible text is short, with the form name for screen
 * readers.
 *
 * @param {Object} props
 * @param {string} props.label Visible text.
 * @param {string} props.name  Form name.
 * @param {Object} props.rest  Other Button props.
 */
function RowButton( { label, name, ...rest } ) {
	return (
		<Button __next40pxDefaultSize variant="secondary" { ...rest }>
			{ label }
			<VisuallyHidden>{ ` ${ name }` }</VisuallyHidden>
		</Button>
	);
}

/**
 * Result of the last import or refresh.
 *
 * @param {Object}     props
 * @param {Object}     props.result   Import response plus the asset name.
 * @param {() => void} props.onOpen   Opens the Field Selector.
 * @param {() => void} props.onRemove Dismisses the panel.
 */
function ImportResult( { result, onOpen, onRemove } ) {
	const title = result.created
		? sprintf(
				/* translators: 1: form name, 2: number of fields. */
				__(
					'Imported %1$s with %2$d fields. Every field is blocked until you choose to share it.',
					'qonnect-for-kobotoolbox'
				),
				result.name,
				result.field_count
			)
		: sprintf(
				/* translators: %s: form name. */
				__( 'Refreshed %s from Kobo.', 'qonnect-for-kobotoolbox' ),
				result.name
			);
	return (
		<Notice
			status="success"
			onRemove={ onRemove }
			spokenMessage={ title }
			className="qonnect-import-result"
		>
			<p>
				<strong>{ title }</strong>
			</p>
			<ImportChanges
				changes={ result.changes }
				created={ result.created }
				formId={ result.id }
			/>
			<LoginWarning
				warning={ result.embed && result.embed.login_warning }
			/>
			<Button __next40pxDefaultSize variant="primary" onClick={ onOpen }>
				{ __( 'Choose fields to share', 'qonnect-for-kobotoolbox' ) }
			</Button>
		</Notice>
	);
}

/**
 * @param {Object}                    props
 * @param {number|null}               props.connectionId Chosen connection.
 * @param {(id: number|null) => void} props.onConnection Chooses a connection.
 * @param {(formId: number) => void}  props.onOpenForm   Opens the Field Selector.
 */
export default function FormsList( {
	connectionId,
	onConnection,
	onOpenForm,
} ) {
	const [ connections, setConnections ] = useState( null );
	const [ paging, setPaging ] = useState( { id: null, page: 1 } );
	const [ assets, setAssets ] = useState( null );
	const [ loading, setLoading ] = useState( false );
	const [ error, setError ] = useState( null );
	const [ importing, setImporting ] = useState( null );
	const [ result, setResult ] = useState( null );

	useEffect( () => {
		listConnections()
			.then( setConnections )
			.catch( ( e ) => {
				setConnections( [] );
				setError( describeError( e ) );
			} );
	}, [] );

	// One connection needs no choosing.
	const chosen =
		connectionId ||
		( connections && 1 === connections.length
			? connections[ 0 ].id
			: null );
	const connection = ( connections || [] ).find( ( c ) => c.id === chosen );
	// The page belongs to a connection: choosing another starts at page 1.
	const page = paging.id === chosen ? paging.page : 1;

	// Only the latest request may update the list.
	const latest = useRef( 0 );
	const load = useCallback( async ( id, pageNumber ) => {
		const request = ++latest.current;
		setLoading( true );
		setError( null );
		try {
			const response = await listAssets( id, {
				page: pageNumber,
				perPage: PER_PAGE,
			} );
			if ( request === latest.current ) {
				setAssets( response );
			}
		} catch ( e ) {
			if ( request === latest.current ) {
				setAssets( null );
				setError( describeError( e ) );
			}
		} finally {
			if ( request === latest.current ) {
				setLoading( false );
			}
		}
	}, [] );

	useEffect( () => {
		if ( chosen && connection ) {
			load( chosen, page );
		}
	}, [ chosen, connection, page, load ] );

	const goToPage = ( next ) => {
		setPaging( { id: chosen, page: next } );
		speak(
			sprintf(
				/* translators: %d: page number. */
				__( 'Page %d', 'qonnect-for-kobotoolbox' ),
				next
			)
		);
	};

	const runImport = async ( item ) => {
		setImporting( item.uid );
		setResult( null );
		setError( null );
		try {
			const response = await importForm( chosen, item.uid );
			setResult( { ...response, name: response.name || item.name } );
			setAssets( ( current ) =>
				current
					? {
							...current,
							items: current.items.map( ( i ) =>
								i.uid === item.uid
									? {
											...i,
											form_id: response.id,
											login_warning:
												response.embed.login_warning,
										}
									: i
							),
						}
					: current
			);
		} catch ( e ) {
			const described = describeError( e );
			setError( {
				...described,
				message: sprintf(
					/* translators: 1: connection or form name, 2: what went wrong. */
					__( '%1$s: %2$s', 'qonnect-for-kobotoolbox' ),
					item.name,
					described.message
				),
			} );
		} finally {
			setImporting( null );
		}
	};

	if ( null === connections ) {
		return <Spinner />;
	}

	if ( ! connections.length ) {
		return (
			<div className="qonnect-forms">
				<FormsHeader />
				{ error ? (
					<Notice status="error" isDismissible={ false }>
						{ error.message }
					</Notice>
				) : (
					<p>
						{ __(
							'Add a Kobo connection first, then come back to import its forms.',
							'qonnect-for-kobotoolbox'
						) }{ ' ' }
						<a href={ CONNECTIONS_URL }>
							{ __(
								'Go to Connections',
								'qonnect-for-kobotoolbox'
							) }
						</a>
					</p>
				) }
			</div>
		);
	}

	// Results of a connection that is no longer chosen are not shown.
	const shown = assets && assets.connection_id === chosen ? assets : null;
	const items = shown ? shown.items : [];
	const shownResult =
		result && result.connection_id === chosen ? result : null;

	return (
		<div className="qonnect-forms">
			<FormsHeader />
			{ connections.length > 1 && (
				<div className="qonnect-forms__picker">
					<SelectControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __(
							'Kobo connection',
							'qonnect-for-kobotoolbox'
						) }
						value={ chosen ? String( chosen ) : '' }
						options={ [
							{
								label: __(
									'Choose a connection',
									'qonnect-for-kobotoolbox'
								),
								value: '',
							},
							...connections.map( ( c ) => ( {
								label: c.kobo_username
									? `${ c.name } (${ c.kobo_username })`
									: c.name,
								value: String( c.id ),
							} ) ),
						] }
						onChange={ ( value ) =>
							onConnection( value ? Number( value ) : null )
						}
					/>
				</div>
			) }
			{ connections.length === 1 && connection && (
				<p>
					{ sprintf(
						/* translators: %s: connection name. */
						__( 'Forms in %s', 'qonnect-for-kobotoolbox' ),
						connection.name
					) }
				</p>
			) }

			<div className="qonnect-notices">
				{ error && (
					<Notice
						status="error"
						politeness="assertive"
						onRemove={ () => setError( null ) }
					>
						{ error.message }
						{ TOKEN_CODES.includes( error.code ) && (
							<>
								{ ' ' }
								<a href={ CONNECTIONS_URL }>
									{ __(
										'Go to Connections',
										'qonnect-for-kobotoolbox'
									) }
								</a>
							</>
						) }
					</Notice>
				) }
				{ shownResult && (
					<ImportResult
						result={ shownResult }
						onOpen={ () => onOpenForm( shownResult.id ) }
						onRemove={ () => setResult( null ) }
					/>
				) }
			</div>

			{ ! chosen && (
				<p>
					{ __(
						'Choose a connection to see its forms.',
						'qonnect-for-kobotoolbox'
					) }
				</p>
			) }
			{ chosen && loading && <Spinner /> }
			{ chosen && ! loading && shown && ! items.length && (
				<p>
					{ __(
						'No forms found in this Kobo account.',
						'qonnect-for-kobotoolbox'
					) }
				</p>
			) }
			{ chosen && shown && items.length > 0 && (
				<>
					<table className="widefat striped qonnect-table qonnect-forms-table">
						<caption className="screen-reader-text">
							{ sprintf(
								/* translators: 1: page number, 2: number of pages. */
								__(
									'Kobo forms, page %1$d of %2$d',
									'qonnect-for-kobotoolbox'
								),
								shown.page,
								shown.total_pages
							) }
						</caption>
						<thead>
							<tr>
								<th scope="col">
									{ __( 'Form', 'qonnect-for-kobotoolbox' ) }
								</th>
								<th scope="col">
									{ __(
										'Deployed',
										'qonnect-for-kobotoolbox'
									) }
								</th>
								<th scope="col">
									{ __(
										'Submissions',
										'qonnect-for-kobotoolbox'
									) }
								</th>
								<th scope="col">
									{ __(
										'Last submission',
										'qonnect-for-kobotoolbox'
									) }
								</th>
								<th scope="col">
									{ __(
										'Anonymous submissions',
										'qonnect-for-kobotoolbox'
									) }
								</th>
								<th scope="col">
									{ __(
										'Embedded form',
										'qonnect-for-kobotoolbox'
									) }
								</th>
								<th scope="col">
									{ __(
										'On this site',
										'qonnect-for-kobotoolbox'
									) }
								</th>
								<th scope="col">
									{ __(
										'Actions',
										'qonnect-for-kobotoolbox'
									) }
								</th>
							</tr>
						</thead>
						<tbody>
							{ items.map( ( item ) => (
								<AssetRow
									key={ item.uid }
									item={ item }
									busy={ importing === item.uid }
									disabled={ null !== importing }
									onImport={ () => runImport( item ) }
									onOpen={ () => onOpenForm( item.form_id ) }
								/>
							) ) }
						</tbody>
					</table>
					<Paging
						page={ shown.page }
						totalPages={ shown.total_pages }
						total={ shown.total }
						onPage={ goToPage }
					/>
				</>
			) }
		</div>
	);
}

function FormsHeader() {
	return (
		<div className="qonnect-page-header">
			<h1 className="wp-heading-inline">
				{ __( 'Kobo forms', 'qonnect-for-kobotoolbox' ) }
			</h1>
		</div>
	);
}

/**
 * One survey.
 *
 * @param {Object}     props
 * @param {Object}     props.item     Asset list item.
 * @param {boolean}    props.busy     Import running for this item.
 * @param {boolean}    props.disabled Another import is running.
 * @param {() => void} props.onImport Imports or refreshes.
 * @param {() => void} props.onOpen   Opens the Field Selector.
 */
function AssetRow( { item, busy, disabled, onImport, onOpen } ) {
	const imported = null !== item.form_id && undefined !== item.form_id;
	const label = ( text ) => ( { 'data-label': text } );
	return (
		<tr>
			<th
				scope="row"
				{ ...label( __( 'Form', 'qonnect-for-kobotoolbox' ) ) }
			>
				{ item.name }
			</th>
			<td { ...label( __( 'Deployed', 'qonnect-for-kobotoolbox' ) ) }>
				{ item.deployed
					? __( 'Yes', 'qonnect-for-kobotoolbox' )
					: __( 'No, draft only', 'qonnect-for-kobotoolbox' ) }
			</td>
			<td { ...label( __( 'Submissions', 'qonnect-for-kobotoolbox' ) ) }>
				{ formatCount( item.submission_count ) }
			</td>
			<td
				{ ...label(
					__( 'Last submission', 'qonnect-for-kobotoolbox' )
				) }
			>
				{ formatDateTime(
					item.last_submission_time,
					__( 'None yet', 'qonnect-for-kobotoolbox' )
				) }
			</td>
			<td
				{ ...label(
					__( 'Anonymous submissions', 'qonnect-for-kobotoolbox' )
				) }
			>
				{ anonymousText( item.anonymous_submissions ) }
			</td>
			<td
				{ ...label( __( 'Embedded form', 'qonnect-for-kobotoolbox' ) ) }
			>
				<span
					className={
						WARNING_NONE === item.login_warning
							? ''
							: 'qonnect-warning-text'
					}
				>
					{ loginStatus( item.login_warning ) }
				</span>
				{ WARNING_NONE !== item.login_warning && (
					<div className="qonnect-help">
						<AnonymousHelpLink />
					</div>
				) }
			</td>
			<td { ...label( __( 'On this site', 'qonnect-for-kobotoolbox' ) ) }>
				{ imported
					? __( 'Imported', 'qonnect-for-kobotoolbox' )
					: __( 'Not imported', 'qonnect-for-kobotoolbox' ) }
			</td>
			<td
				className="qonnect-actions"
				{ ...label( __( 'Actions', 'qonnect-for-kobotoolbox' ) ) }
			>
				{ ! item.deployed && ! imported && (
					<span className="qonnect-help">
						{ __(
							'Deploy it in Kobo to import it.',
							'qonnect-for-kobotoolbox'
						) }
					</span>
				) }
				{ ( item.deployed || imported ) && (
					<RowButton
						label={ importLabel( busy, imported ) }
						name={ item.name }
						variant={ imported ? 'secondary' : 'primary' }
						isBusy={ busy }
						aria-disabled={ disabled }
						onClick={ disabled ? undefined : onImport }
					/>
				) }
				{ imported && (
					<RowButton
						label={ __(
							'Choose fields',
							'qonnect-for-kobotoolbox'
						) }
						name={ item.name }
						onClick={ onOpen }
					/>
				) }
			</td>
		</tr>
	);
}

/**
 * Previous / next page.
 *
 * @param {Object}                 props
 * @param {number}                 props.page       Current page.
 * @param {number}                 props.totalPages Number of pages.
 * @param {number}                 props.total      Number of forms.
 * @param {(page: number) => void} props.onPage     Changes page.
 */
function Paging( { page, totalPages, total, onPage } ) {
	return (
		<nav
			className="qonnect-paging"
			aria-label={ __( 'Form list pages', 'qonnect-for-kobotoolbox' ) }
		>
			<Button
				__next40pxDefaultSize
				variant="secondary"
				aria-disabled={ page <= 1 }
				onClick={ () => page > 1 && onPage( page - 1 ) }
			>
				{ __( 'Previous page', 'qonnect-for-kobotoolbox' ) }
			</Button>
			<span>
				{ sprintf(
					/* translators: 1: page number, 2: number of pages, 3: number of forms. */
					__(
						'Page %1$d of %2$d (%3$d forms)',
						'qonnect-for-kobotoolbox'
					),
					page,
					totalPages,
					total
				) }
			</span>
			<Button
				__next40pxDefaultSize
				variant="secondary"
				aria-disabled={ page >= totalPages }
				onClick={ () => page < totalPages && onPage( page + 1 ) }
			>
				{ __( 'Next page', 'qonnect-for-kobotoolbox' ) }
			</Button>
		</nav>
	);
}
