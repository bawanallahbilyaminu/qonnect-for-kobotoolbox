/**
 * Status page (FR-71): per connection and form, when the last sync
 * ran, when the next one is due, failures in a row and the last problem in
 * plain words, and whether the form is published; "Sync now" and "Delete
 * stored data"; WP-Cron health with the server cron command when
 * DISABLE_WP_CRON is set; how visitors are counted for the rate limit; the
 * environment; and the debug log.
 */
import {
	createElement,
	useCallback,
	useEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button, Notice, Spinner } from '@wordpress/components';
import { getStatus, listConnections, syncNow } from '../api';
import { describeError } from '../errors';
import DeleteDataDialog from '../shared/DeleteDataDialog';
import DebugLogPanel from './DebugLogPanel';
import ProInfoBox from './ProInfoBox';
import { componentFor } from '../extend';
import { cronCommand, cronStale, reasonText, timeText } from './statusText';

/**
 * Groups forms under their connections, in connection order.
 *
 * @param {Object[]} connections Connections.
 * @param {Object[]} forms       Form statuses.
 * @return {Object[]} Groups: connection, forms.
 */
export function groupByConnection( connections, forms ) {
	return connections
		.map( ( connection ) => ( {
			connection,
			forms: forms.filter(
				( form ) => form.connection_id === connection.id
			),
		} ) )
		.filter( ( group ) => group.forms.length > 0 );
}

/**
 * The plain-text system report for support (no tokens, no answers).
 *
 * @param {Object}   status      Status route body.
 * @param {Object[]} connections Connections.
 * @return {string} Report.
 */
export function systemReport( status, connections ) {
	const lines = [
		'Qonnect for KoboToolbox status',
		`Plugin ${ status.environment.plugin }, WordPress ${ status.environment.wordpress }, PHP ${ status.environment.php }, sodium ${ status.environment.sodium ? 'yes' : 'no' }`,
		`WP-Cron disabled: ${ status.cron.wp_cron_disabled ? 'yes' : 'no' }; alternate cron: ${ status.cron.alternate_wp_cron ? 'yes' : 'no' }; last watchdog check: ${ status.cron.watchdog_checked_at || 'never' }; next: ${ status.cron.next_watchdog || 'none' }`,
		`Rate limit: ${ status.rate_limit.limit_per_minute }/min by ${ status.rate_limit.client_address }; trusted proxies ${ status.rate_limit.trusted_proxies } (${ status.rate_limit.invalid_trusted_proxies } invalid)`,
		`Debug log: ${ status.environment.debug_log ? 'on' : 'off' }`,
		`Connections: ${ connections.length }; forms: ${ status.forms.length }`,
	];
	status.forms.forEach( ( form ) => {
		lines.push(
			`Form ${ form.form_id } (connection ${ form.connection_id }): ${ form.sync_status }, published ${ form.published ? 'yes' : 'no' }, ${ form.submissions } stored, failures ${ form.failures }, last error ${ form.last_error ? form.last_error.reason : 'none' }, last sync ${ form.last_synced_at || 'never' }, next ${ form.next_run || 'none' }, interval ${ form.interval }`
		);
	} );
	return lines.join( '\n' );
}

/**
 * One form's row.
 *
 * @param {Object}                 props
 * @param {Object}                 props.form     Form status.
 * @param {boolean}                props.busy     A request is running for it.
 * @param {(form: Object) => void} props.onSync   Sync now.
 * @param {(form: Object) => void} props.onDelete Delete stored data.
 */
function FormRow( { form, busy, onSync, onDelete } ) {
	const never = __( 'Never', 'qonnect-for-kobotoolbox' );
	let state = __( 'Waiting for its next run', 'qonnect-for-kobotoolbox' );
	if ( form.running ) {
		state = __( 'Syncing now', 'qonnect-for-kobotoolbox' );
	} else if ( 'error' === form.sync_status ) {
		state = __(
			'Stopped after repeated failures. Sync now to try again.',
			'qonnect-for-kobotoolbox'
		);
	}
	return (
		<tr>
			<th
				scope="row"
				data-label={ __( 'Form', 'qonnect-for-kobotoolbox' ) }
			>
				{ form.name }
				<span className="qonnect-row-help">{ state }</span>
			</th>
			<td data-label={ __( 'Published', 'qonnect-for-kobotoolbox' ) }>
				{ form.published
					? __( 'Yes', 'qonnect-for-kobotoolbox' )
					: __( 'No', 'qonnect-for-kobotoolbox' ) }
			</td>
			<td data-label={ __( 'Stored', 'qonnect-for-kobotoolbox' ) }>
				{ new Intl.NumberFormat().format( form.submissions ) }
			</td>
			<td data-label={ __( 'Last run', 'qonnect-for-kobotoolbox' ) }>
				{ timeText( form.last_synced_at, never ) }
			</td>
			<td data-label={ __( 'Next run', 'qonnect-for-kobotoolbox' ) }>
				{ timeText(
					form.next_run,
					__( 'Not scheduled', 'qonnect-for-kobotoolbox' )
				) }
			</td>
			<td
				data-label={ __(
					'Failures in a row',
					'qonnect-for-kobotoolbox'
				) }
			>
				{ form.failures }
			</td>
			<td data-label={ __( 'Last problem', 'qonnect-for-kobotoolbox' ) }>
				{ form.last_error
					? reasonText( form.last_error.reason )
					: __( 'None', 'qonnect-for-kobotoolbox' ) }
			</td>
			<td
				className="qonnect-actions"
				data-label={ __( 'Actions', 'qonnect-for-kobotoolbox' ) }
			>
				<Button
					__next40pxDefaultSize
					variant="secondary"
					isBusy={ busy }
					aria-disabled={ busy }
					onClick={ busy ? undefined : () => onSync( form ) }
				>
					{ __( 'Sync now', 'qonnect-for-kobotoolbox' ) }
					<span className="screen-reader-text"> { form.name }</span>
				</Button>
				<Button
					__next40pxDefaultSize
					variant="tertiary"
					isDestructive
					disabled={ busy }
					onClick={ () => onDelete( form ) }
				>
					{ __( 'Delete stored data', 'qonnect-for-kobotoolbox' ) }
					<span className="screen-reader-text"> { form.name }</span>
				</Button>
			</td>
		</tr>
	);
}

export default function StatusPage() {
	// The information box, or what replaces it (extend.js, component.statusInfo).
	const InfoPanel = componentFor( 'statusInfo', ProInfoBox );
	const [ status, setStatus ] = useState( null );
	const [ connections, setConnections ] = useState( [] );
	const [ loadError, setLoadError ] = useState( null );
	const [ busyForm, setBusyForm ] = useState( null );
	const [ deleting, setDeleting ] = useState( null );
	const [ notice, setNotice ] = useState( null );
	const heading = useRef();

	const load = useCallback( async () => {
		try {
			const [ statusResponse, connectionList ] = await Promise.all( [
				getStatus(),
				listConnections(),
			] );
			setStatus( statusResponse );
			setConnections( connectionList );
			setLoadError( null );
		} catch ( error ) {
			setLoadError( describeError( error ).message );
		}
	}, [] );

	useEffect( () => {
		load();
	}, [ load ] );

	const onSync = async ( form ) => {
		setBusyForm( form.form_id );
		setNotice( null );
		try {
			await syncNow( form.form_id );
			setNotice( {
				status: 'success',
				message: sprintf(
					/* translators: %s: form name. */
					__(
						'Sync of %s started. It runs in the background; refresh this page in a minute to see the result.',
						'qonnect-for-kobotoolbox'
					),
					form.name
				),
			} );
			await load();
		} catch ( error ) {
			setNotice( {
				status: 'error',
				message: describeError( error ).message,
			} );
		} finally {
			setBusyForm( null );
		}
	};

	const copyReport = async () => {
		try {
			await window.navigator.clipboard.writeText(
				systemReport( status, connections )
			);
			setNotice( {
				status: 'success',
				message: __(
					'System report copied. It has no tokens and no survey answers.',
					'qonnect-for-kobotoolbox'
				),
			} );
		} catch {
			setNotice( {
				status: 'error',
				message: __(
					'The report could not be copied. Your browser may not allow it on this page.',
					'qonnect-for-kobotoolbox'
				),
			} );
		}
	};

	if ( loadError ) {
		return (
			<Notice status="error" isDismissible={ false }>
				{ loadError }
			</Notice>
		);
	}
	if ( ! status ) {
		return <Spinner />;
	}

	const groups = groupByConnection( connections, status.forms );
	const cron = status.cron;
	const stale = cronStale( cron.watchdog_checked_at, cron.now );
	const proxies = status.rate_limit;

	return (
		<div className="qonnect-status-page">
			<div className="qonnect-page-header">
				<h1
					className="wp-heading-inline"
					tabIndex={ -1 }
					ref={ heading }
				>
					{ __( 'Status', 'qonnect-for-kobotoolbox' ) }
				</h1>
				<Button
					__next40pxDefaultSize
					variant="secondary"
					onClick={ copyReport }
				>
					{ __( 'Copy system report', 'qonnect-for-kobotoolbox' ) }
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
			</div>

			<section
				className="qonnect-panel"
				aria-labelledby="qonnect-status-forms"
			>
				<h2 id="qonnect-status-forms">
					{ __( 'Forms', 'qonnect-for-kobotoolbox' ) }
				</h2>
				{ ! groups.length && (
					<p>
						{ __(
							'No forms are registered yet. Add a connection, then import a form under Forms.',
							'qonnect-for-kobotoolbox'
						) }
					</p>
				) }
				{ groups.map( ( { connection, forms } ) => (
					<div
						key={ connection.id }
						className="qonnect-status-connection"
					>
						<h3>
							{ connection.name }
							{ 'needs_reauth' === connection.status && (
								<span className="qonnect-badge qonnect-badge--warning">
									{ __(
										'Needs a new token',
										'qonnect-for-kobotoolbox'
									) }
								</span>
							) }
						</h3>
						<table className="widefat striped qonnect-table">
							<caption className="screen-reader-text">
								{ sprintf(
									/* translators: %s: connection name. */
									__(
										'Sync status of the forms of %s',
										'qonnect-for-kobotoolbox'
									),
									connection.name
								) }
							</caption>
							<thead>
								<tr>
									<th scope="col">
										{ __(
											'Form',
											'qonnect-for-kobotoolbox'
										) }
									</th>
									<th scope="col">
										{ __(
											'Published',
											'qonnect-for-kobotoolbox'
										) }
									</th>
									<th scope="col">
										{ __(
											'Stored',
											'qonnect-for-kobotoolbox'
										) }
									</th>
									<th scope="col">
										{ __(
											'Last run',
											'qonnect-for-kobotoolbox'
										) }
									</th>
									<th scope="col">
										{ __(
											'Next run',
											'qonnect-for-kobotoolbox'
										) }
									</th>
									<th scope="col">
										{ __(
											'Failures in a row',
											'qonnect-for-kobotoolbox'
										) }
									</th>
									<th scope="col">
										{ __(
											'Last problem',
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
								{ forms.map( ( form ) => (
									<FormRow
										key={ form.form_id }
										form={ form }
										busy={ busyForm === form.form_id }
										onSync={ onSync }
										onDelete={ setDeleting }
									/>
								) ) }
							</tbody>
						</table>
					</div>
				) ) }
			</section>

			<section
				className="qonnect-panel"
				aria-labelledby="qonnect-status-cron"
			>
				<h2 id="qonnect-status-cron">
					{ __( 'Scheduled syncs', 'qonnect-for-kobotoolbox' ) }
				</h2>
				<p>
					{ sprintf(
						/* translators: 1: time, 2: time. */
						__(
							'Last check of the schedule: %1$s. Next check: %2$s.',
							'qonnect-for-kobotoolbox'
						),
						timeText(
							cron.watchdog_checked_at,
							__( 'never', 'qonnect-for-kobotoolbox' )
						),
						timeText(
							cron.next_watchdog,
							__( 'not scheduled', 'qonnect-for-kobotoolbox' )
						)
					) }
				</p>
				{ cron.wp_cron_disabled && (
					<Notice status="warning" isDismissible={ false }>
						<p>
							{ __(
								'WP-Cron is turned off on this site (DISABLE_WP_CRON), so syncs run only when your server runs WordPress’s scheduled tasks. Add this line to your server’s crontab (crontab -e), or ask your host to:',
								'qonnect-for-kobotoolbox'
							) }
						</p>
						<pre className="qonnect-code">
							<code>{ cronCommand( cron.cron_url ) }</code>
						</pre>
						<p>
							{ __(
								'It asks WordPress to run due tasks every five minutes. With WP-CLI you can use “wp cron event run --due-now” instead.',
								'qonnect-for-kobotoolbox'
							) }
						</p>
					</Notice>
				) }
				{ ! cron.wp_cron_disabled && stale && (
					<Notice status="warning" isDismissible={ false }>
						{ __(
							'WP-Cron has not run for over two hours. It runs when someone visits the site, so a quiet site syncs late. A server cron job makes syncs regular.',
							'qonnect-for-kobotoolbox'
						) }
					</Notice>
				) }
				{ ! cron.wp_cron_disabled && ! stale && (
					<p>
						{ __(
							'WP-Cron is running. Syncs run when visitors load pages; a server cron job makes them more regular on quiet sites.',
							'qonnect-for-kobotoolbox'
						) }
					</p>
				) }
			</section>

			<section
				className="qonnect-panel"
				aria-labelledby="qonnect-status-visitors"
			>
				<h2 id="qonnect-status-visitors">
					{ __( 'Visitor requests', 'qonnect-for-kobotoolbox' ) }
				</h2>
				<p>
					{ sprintf(
						/* translators: %d: requests per minute. */
						__(
							'Each visitor may make %d requests a minute for survey data.',
							'qonnect-for-kobotoolbox'
						),
						proxies.limit_per_minute
					) }{ ' ' }
					{ 'remote_addr' === proxies.client_address
						? __(
								'Visitors are counted by their IP address.',
								'qonnect-for-kobotoolbox'
							)
						: sprintf(
								/* translators: %d: number of trusted proxy ranges. */
								_n(
									'Visitors are counted by the address forwarded by %d trusted proxy range.',
									'Visitors are counted by the address forwarded by %d trusted proxy ranges.',
									proxies.trusted_proxies,
									'qonnect-for-kobotoolbox'
								),
								proxies.trusted_proxies
							) }
				</p>
				{ proxies.invalid_trusted_proxies > 0 && (
					<Notice status="warning" isDismissible={ false }>
						{ sprintf(
							/* translators: %d: number of entries. */
							_n(
								'%d entry in QONNECT_TRUSTED_PROXIES is not a valid address or range and is ignored.',
								'%d entries in QONNECT_TRUSTED_PROXIES are not valid addresses or ranges and are ignored.',
								proxies.invalid_trusted_proxies,
								'qonnect-for-kobotoolbox'
							),
							proxies.invalid_trusted_proxies
						) }
					</Notice>
				) }
				{ 'remote_addr' === proxies.client_address && (
					<p className="qonnect-help">
						{ __(
							'If this site is behind a proxy or CDN, every visitor shares the proxy’s address and its limit. List the proxy’s addresses in the QONNECT_TRUSTED_PROXIES constant in wp-config.php so visitors are counted one by one.',
							'qonnect-for-kobotoolbox'
						) }
					</p>
				) }
			</section>

			<section
				className="qonnect-panel"
				aria-labelledby="qonnect-status-environment"
			>
				<h2 id="qonnect-status-environment">
					{ __( 'Environment', 'qonnect-for-kobotoolbox' ) }
				</h2>
				<ul>
					<li>
						{ sprintf(
							/* translators: %s: version. */
							__( 'Plugin %s', 'qonnect-for-kobotoolbox' ),
							status.environment.plugin
						) }
					</li>
					<li>
						{ sprintf(
							/* translators: %s: version. */
							__( 'WordPress %s', 'qonnect-for-kobotoolbox' ),
							status.environment.wordpress
						) }
					</li>
					<li>
						{ sprintf(
							/* translators: %s: version. */
							__( 'PHP %s', 'qonnect-for-kobotoolbox' ),
							status.environment.php
						) }
					</li>
					<li>
						{ status.environment.sodium
							? __(
									'Token encryption (sodium) is available.',
									'qonnect-for-kobotoolbox'
								)
							: __(
									'Token encryption (sodium) is missing. Ask your host to enable the sodium PHP extension.',
									'qonnect-for-kobotoolbox'
								) }
					</li>
				</ul>
			</section>

			<InfoPanel />
			<DebugLogPanel />

			{ deleting && (
				<DeleteDataDialog
					form={ deleting }
					onClose={ () => setDeleting( null ) }
					onDeleted={ async ( response ) => {
						setDeleting( null );
						setNotice( {
							status: 'success',
							message: sprintf(
								/* translators: 1: number of submissions, 2: form name. */
								_n(
									'Deleted %1$d stored submission of %2$s. Nothing was deleted in Kobo.',
									'Deleted %1$d stored submissions of %2$s. Nothing was deleted in Kobo.',
									response.submissions_deleted,
									'qonnect-for-kobotoolbox'
								),
								response.submissions_deleted,
								deleting.name
							),
						} );
						await load();
					} }
				/>
			) }
		</div>
	);
}
