/**
 * Connections page (FR-01–FR-05): list, add, rename, replace
 * credentials, verify and delete. Status changes and errors are announced
 * through notices (spoken by `@wordpress/a11y`).
 */
import {
	createElement,
	useCallback,
	useEffect,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, Notice, Spinner, VisuallyHidden } from '@wordpress/components';
import { listConnections, verifyConnection } from '../api';
import { describeError } from '../errors';
import { hostOf } from '../servers';
import ConnectionForm, { MODES } from './ConnectionForm';
import DeleteConnectionDialog from './DeleteConnectionDialog';

export const STATUS_NEEDS_REAUTH = 'needs_reauth';

/**
 * "Last verified" for display.
 *
 * @param {string|null} iso ISO 8601 time.
 * @return {string} Formatted time, or "Never".
 */
export function formatVerified( iso ) {
	if ( ! iso ) {
		return __( 'Never', 'qonnect-for-kobotoolbox' );
	}
	const date = new Date( iso );
	if ( Number.isNaN( date.getTime() ) ) {
		return iso;
	}
	return new Intl.DateTimeFormat( undefined, {
		dateStyle: 'medium',
		timeStyle: 'short',
	} ).format( date );
}

/**
 * Status label.
 *
 * @param {string} status Connection status.
 * @return {string} Label.
 */
function statusLabel( status ) {
	return STATUS_NEEDS_REAUTH === status
		? __( 'Needs a new token', 'qonnect-for-kobotoolbox' )
		: __( 'Connected', 'qonnect-for-kobotoolbox' );
}

/**
 * A button whose visible text is short, with the connection name for
 * screen readers.
 *
 * @param {Object}     props
 * @param {string}     props.label   Visible text.
 * @param {string}     props.name    Connection name.
 * @param {() => void} props.onClick Handler.
 * @param {Object}     props.rest    Other Button props.
 */
function RowButton( { label, name, onClick, ...rest } ) {
	return (
		<Button
			__next40pxDefaultSize
			variant="secondary"
			onClick={ onClick }
			{ ...rest }
		>
			{ label }
			<VisuallyHidden>{ ` ${ name }` }</VisuallyHidden>
		</Button>
	);
}

export default function ConnectionsPage() {
	const [ connections, setConnections ] = useState( null );
	const [ loadError, setLoadError ] = useState( null );
	const [ notice, setNotice ] = useState( null );
	const [ dialog, setDialog ] = useState( null );
	const [ verifying, setVerifying ] = useState( null );

	const load = useCallback( async () => {
		setLoadError( null );
		try {
			setConnections( await listConnections() );
		} catch ( error ) {
			setLoadError( describeError( error ).message );
			setConnections( [] );
		}
	}, [] );

	useEffect( () => {
		load();
	}, [ load ] );

	const upsert = ( connection ) =>
		setConnections( ( current ) => {
			const list = current || [];
			return list.some( ( c ) => c.id === connection.id )
				? list.map( ( c ) =>
						c.id === connection.id ? connection : c
					)
				: [ ...list, connection ];
		} );

	const saved = ( mode ) => ( connection ) => {
		upsert( connection );
		setDialog( null );
		const messages = {
			[ MODES.add ]: sprintf(
				/* translators: %s: Kobo username. */
				__( 'Connected as %s.', 'qonnect-for-kobotoolbox' ),
				connection.kobo_username || connection.name
			),
			[ MODES.rename ]: __( 'Name saved.', 'qonnect-for-kobotoolbox' ),
			[ MODES.credentials ]: sprintf(
				/* translators: %s: Kobo username. */
				__(
					'Credentials replaced. Connected as %s.',
					'qonnect-for-kobotoolbox'
				),
				connection.kobo_username || connection.name
			),
		};
		setNotice( { status: 'success', message: messages[ mode ] } );
	};

	const verify = async ( connection ) => {
		setVerifying( connection.id );
		setNotice( null );
		try {
			const result = await verifyConnection( connection.id );
			upsert( result );
			setNotice( {
				status: 'success',
				message: sprintf(
					/* translators: 1: connection name, 2: Kobo username. */
					__(
						'%1$s works. Connected as %2$s.',
						'qonnect-for-kobotoolbox'
					),
					result.name,
					result.kobo_username
				),
			} );
		} catch ( error ) {
			if ( error && error.data && error.data.connection ) {
				upsert( error.data.connection );
			}
			setNotice( {
				status: 'error',
				message: sprintf(
					/* translators: 1: connection or form name, 2: what went wrong. */
					__( '%1$s: %2$s', 'qonnect-for-kobotoolbox' ),
					connection.name,
					describeError( error ).message
				),
			} );
		} finally {
			setVerifying( null );
		}
	};

	const deleted = ( connection ) => ( response ) => {
		setConnections( ( current ) =>
			( current || [] ).filter( ( c ) => c.id !== connection.id )
		);
		setDialog( null );
		// Anything the server could not clean up elsewhere, such as in KoboToolbox.
		const warnings = ( response && response.warnings ) || [];
		setNotice( {
			status: warnings.length ? 'warning' : 'success',
			message: [
				sprintf(
					/* translators: %s: connection name. */
					__( 'Deleted %s.', 'qonnect-for-kobotoolbox' ),
					connection.name
				),
				...warnings,
			].join( ' ' ),
		} );
	};

	const needsReauth = ( connections || [] ).filter(
		( c ) => STATUS_NEEDS_REAUTH === c.status
	);

	return (
		<div className="qonnect-connections">
			<div className="qonnect-page-header">
				<h1 className="wp-heading-inline">
					{ __( 'Kobo connections', 'qonnect-for-kobotoolbox' ) }
				</h1>
				<Button
					__next40pxDefaultSize
					variant="primary"
					onClick={ () => setDialog( { mode: MODES.add } ) }
				>
					{ __( 'Add connection', 'qonnect-for-kobotoolbox' ) }
				</Button>
			</div>

			<div className="qonnect-notices">
				{ notice && (
					<Notice
						status={ notice.status }
						politeness={
							'error' === notice.status ? 'assertive' : 'polite'
						}
						onRemove={ () => setNotice( null ) }
					>
						{ notice.message }
					</Notice>
				) }
				{ loadError && (
					<Notice status="error" isDismissible={ false }>
						{ loadError }
					</Notice>
				) }
				{ needsReauth.map( ( connection ) => (
					<Notice
						key={ connection.id }
						status="warning"
						isDismissible={ false }
						className="qonnect-reauth-notice"
						actions={ [
							{
								// Names the connection so several notices'
								// buttons stay distinguishable by ear.
								label: sprintf(
									/* translators: %s: connection name. */
									__(
										'Re-enter token for %s',
										'qonnect-for-kobotoolbox'
									),
									connection.name
								),
								onClick: () =>
									setDialog( {
										mode: MODES.credentials,
										connection,
									} ),
								variant: 'primary',
							},
						] }
					>
						{ sprintf(
							/* translators: %s: connection name. */
							__(
								'%s: Your token needs to be re-entered. The saved token can no longer be read, for example because the site’s security keys changed.',
								'qonnect-for-kobotoolbox'
							),
							connection.name
						) }
					</Notice>
				) ) }
			</div>

			{ null === connections && (
				<p className="qonnect-loading">
					<Spinner />
					{ __( 'Loading connections…', 'qonnect-for-kobotoolbox' ) }
				</p>
			) }

			{ connections && 0 === connections.length && ! loadError && (
				<p className="qonnect-empty">
					{ __(
						'No connections yet. Add your Kobo account to get started.',
						'qonnect-for-kobotoolbox'
					) }
				</p>
			) }

			{ connections && connections.length > 0 && (
				<table className="widefat striped qonnect-table">
					<caption className="screen-reader-text">
						{ __( 'Kobo connections', 'qonnect-for-kobotoolbox' ) }
					</caption>
					<thead>
						<tr>
							<th scope="col">
								{ __( 'Name', 'qonnect-for-kobotoolbox' ) }
							</th>
							<th scope="col">
								{ __( 'Server', 'qonnect-for-kobotoolbox' ) }
							</th>
							<th scope="col">
								{ __(
									'Kobo username',
									'qonnect-for-kobotoolbox'
								) }
							</th>
							<th scope="col">
								{ __( 'Status', 'qonnect-for-kobotoolbox' ) }
							</th>
							<th scope="col">
								{ __(
									'Last verified',
									'qonnect-for-kobotoolbox'
								) }
							</th>
							<th scope="col">
								{ __( 'Actions', 'qonnect-for-kobotoolbox' ) }
							</th>
						</tr>
					</thead>
					<tbody>
						{ connections.map( ( connection ) => (
							<tr key={ connection.id }>
								<th
									scope="row"
									data-label={ __(
										'Name',
										'qonnect-for-kobotoolbox'
									) }
								>
									{ connection.name }
								</th>
								<td
									data-label={ __(
										'Server',
										'qonnect-for-kobotoolbox'
									) }
								>
									{ hostOf( connection.server_url ) }
								</td>
								<td
									data-label={ __(
										'Kobo username',
										'qonnect-for-kobotoolbox'
									) }
								>
									{ connection.kobo_username || '—' }
								</td>
								<td
									data-label={ __(
										'Status',
										'qonnect-for-kobotoolbox'
									) }
								>
									<span
										className={ `qonnect-status is-${ connection.status }` }
									>
										{ statusLabel( connection.status ) }
									</span>
								</td>
								<td
									data-label={ __(
										'Last verified',
										'qonnect-for-kobotoolbox'
									) }
								>
									{ connection.verified_at ? (
										<time
											dateTime={ connection.verified_at }
										>
											{ formatVerified(
												connection.verified_at
											) }
										</time>
									) : (
										formatVerified( null )
									) }
								</td>
								<td
									className="qonnect-actions"
									data-label={ __(
										'Actions',
										'qonnect-for-kobotoolbox'
									) }
								>
									<RowButton
										label={
											verifying === connection.id
												? __(
														'Checking…',
														'qonnect-for-kobotoolbox'
													)
												: __(
														'Verify',
														'qonnect-for-kobotoolbox'
													)
										}
										name={ connection.name }
										isBusy={ verifying === connection.id }
										aria-disabled={ null !== verifying }
										onClick={
											null === verifying
												? () => verify( connection )
												: undefined
										}
									/>
									<RowButton
										label={ __(
											'Rename',
											'qonnect-for-kobotoolbox'
										) }
										name={ connection.name }
										onClick={ () =>
											setDialog( {
												mode: MODES.rename,
												connection,
											} )
										}
									/>
									<RowButton
										label={ __(
											'Replace credentials',
											'qonnect-for-kobotoolbox'
										) }
										name={ connection.name }
										onClick={ () =>
											setDialog( {
												mode: MODES.credentials,
												connection,
											} )
										}
									/>
									<RowButton
										label={ __(
											'Delete',
											'qonnect-for-kobotoolbox'
										) }
										name={ connection.name }
										isDestructive
										onClick={ () =>
											setDialog( {
												mode: 'delete',
												connection,
											} )
										}
									/>
								</td>
							</tr>
						) ) }
					</tbody>
				</table>
			) }

			{ dialog && 'delete' === dialog.mode && (
				<DeleteConnectionDialog
					connection={ dialog.connection }
					onDeleted={ deleted( dialog.connection ) }
					onClose={ () => setDialog( null ) }
				/>
			) }
			{ dialog && 'delete' !== dialog.mode && (
				<ConnectionForm
					mode={ dialog.mode }
					connection={ dialog.connection || null }
					onSaved={ saved( dialog.mode ) }
					onClose={ () => setDialog( null ) }
				/>
			) }
		</div>
	);
}
