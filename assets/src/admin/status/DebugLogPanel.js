/**
 * Debug log on the Status page (NFR-12): off by default; when on, it keeps
 * sync events and error reasons, never tokens, answers or response bodies.
 * Shows the newest 200 entries, with Refresh and Clear log.
 */
import {
	createElement,
	Fragment,
	useEffect,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button, Notice, Spinner, ToggleControl } from '@wordpress/components';
import { clearLog, getLog, setLogEnabled } from '../api';
import { describeError } from '../errors';
import { timeText } from './statusText';

export default function DebugLogPanel() {
	const [ log, setLog ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ notice, setNotice ] = useState( null );

	const run = async ( action, success ) => {
		setBusy( true );
		setNotice( null );
		try {
			setLog( await action() );
			if ( success ) {
				setNotice( { status: 'success', message: success } );
			}
		} catch ( error ) {
			setNotice( {
				status: 'error',
				message: describeError( error ).message,
			} );
		} finally {
			setBusy( false );
		}
	};

	useEffect( () => {
		run( getLog );
	}, [] );

	return (
		<section
			className="qonnect-panel qonnect-debug-log"
			aria-labelledby="qonnect-debug-log-title"
		>
			<h2 id="qonnect-debug-log-title">
				{ __( 'Debug log', 'qonnect-for-kobotoolbox' ) }
			</h2>
			<p className="qonnect-help">
				{ __(
					'Off unless you need it. When on, it keeps sync events and the reasons for errors, with form numbers and counts. It never keeps tokens, survey answers or Kobo’s responses. It holds the newest entries only, up to the limit below.',
					'qonnect-for-kobotoolbox'
				) }
			</p>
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
			{ ! log && <Spinner /> }
			{ log && (
				<>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __(
							'Record sync events and errors',
							'qonnect-for-kobotoolbox'
						) }
						checked={ !! log.enabled }
						disabled={ busy }
						onChange={ ( enabled ) =>
							run(
								() => setLogEnabled( enabled ),
								enabled
									? __(
											'The debug log is on.',
											'qonnect-for-kobotoolbox'
										)
									: __(
											'The debug log is off.',
											'qonnect-for-kobotoolbox'
										)
							)
						}
					/>
					<p>
						{ sprintf(
							/* translators: 1: number of entries, 2: the most kept. */
							_n(
								'%1$d entry (the newest %2$d are kept).',
								'%1$d entries (the newest %2$d are kept).',
								log.count,
								'qonnect-for-kobotoolbox'
							),
							log.count,
							log.max
						) }
					</p>
					<div className="qonnect-modal__actions">
						<Button
							__next40pxDefaultSize
							variant="secondary"
							disabled={ busy }
							onClick={ () => run( getLog ) }
						>
							{ __( 'Refresh', 'qonnect-for-kobotoolbox' ) }
						</Button>
						<Button
							__next40pxDefaultSize
							variant="secondary"
							isDestructive
							disabled={ busy || ! log.count }
							onClick={ () =>
								run(
									clearLog,
									__(
										'The debug log is empty.',
										'qonnect-for-kobotoolbox'
									)
								)
							}
						>
							{ __( 'Clear log', 'qonnect-for-kobotoolbox' ) }
						</Button>
					</div>
					{ log.entries.length > 0 ? (
						<div className="qonnect-table-scroll">
							<table className="widefat striped qonnect-log-table">
								<caption className="screen-reader-text">
									{ __(
										'Debug log, newest first',
										'qonnect-for-kobotoolbox'
									) }
								</caption>
								<thead>
									<tr>
										<th scope="col">
											{ __(
												'Time',
												'qonnect-for-kobotoolbox'
											) }
										</th>
										<th scope="col">
											{ __(
												'Level',
												'qonnect-for-kobotoolbox'
											) }
										</th>
										<th scope="col">
											{ __(
												'Area',
												'qonnect-for-kobotoolbox'
											) }
										</th>
										<th scope="col">
											{ __(
												'Message',
												'qonnect-for-kobotoolbox'
											) }
										</th>
									</tr>
								</thead>
								<tbody>
									{ log.entries.map( ( entry ) => (
										<tr key={ entry.id }>
											<td>
												{ timeText(
													entry.created_at,
													''
												) }
											</td>
											<td>{ entry.level }</td>
											<td>{ entry.context }</td>
											<td>{ entry.message }</td>
										</tr>
									) ) }
								</tbody>
							</table>
						</div>
					) : (
						<p>
							{ __( 'No entries.', 'qonnect-for-kobotoolbox' ) }
						</p>
					) }
				</>
			) }
		</section>
	);
}
