/**
 * Plain words for the Status page: sync failure reasons (the typed reason
 * codes of Sync\SyncFailed), times, and the server cron command.
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * A sync failure reason in plain words.
 *
 * @param {string|null} reason Reason code from last_error.
 * @return {string} Text.
 */
export function reasonText( reason ) {
	switch ( reason ) {
		case 'auth':
			return __(
				'Kobo did not accept the saved token. Enter a new token on the Connections page.',
				'qonnect-for-kobotoolbox'
			);
		case 'token_unreadable':
			return __(
				'The saved token can no longer be read on this site. Enter the token again on the Connections page.',
				'qonnect-for-kobotoolbox'
			);
		case 'unreachable':
			return __(
				'The Kobo server could not be reached. Check the server address and this site’s internet connection.',
				'qonnect-for-kobotoolbox'
			);
		case 'timeout':
			return __(
				'The Kobo server did not answer in time. The next run tries again.',
				'qonnect-for-kobotoolbox'
			);
		case 'rate_limited':
			return __(
				'Kobo asked this site to slow down. The next run waits as long as Kobo asked.',
				'qonnect-for-kobotoolbox'
			);
		case 'server_error':
			return __(
				'The Kobo server reported an error. The next run tries again.',
				'qonnect-for-kobotoolbox'
			);
		case 'not_found':
			return __(
				'Kobo no longer has this form, or the account cannot see it. Check the form in Kobo.',
				'qonnect-for-kobotoolbox'
			);
		case 'bad_response':
			return __(
				'Kobo sent an answer this site could not read. The next run tries again.',
				'qonnect-for-kobotoolbox'
			);
		case 'refused':
			return __(
				'Kobo refused the request for this form’s data.',
				'qonnect-for-kobotoolbox'
			);
		case 'blocked_url':
			return __(
				'The saved server address is not allowed (for example a private address). Check the connection.',
				'qonnect-for-kobotoolbox'
			);
		case 'no_connection':
			return __(
				'The form’s connection was deleted.',
				'qonnect-for-kobotoolbox'
			);
		case 'storage':
			return __(
				'The submissions could not be saved in this site’s database.',
				'qonnect-for-kobotoolbox'
			);
		case 'interrupted':
			return __(
				'A sync stopped before it finished, for example because the server ended it. The next run continues.',
				'qonnect-for-kobotoolbox'
			);
		case 'internal':
			return __(
				'Something unexpected went wrong during the sync. Turn on the debug log to see more.',
				'qonnect-for-kobotoolbox'
			);
		default:
			return reason
				? sprintf(
						/* translators: %s: reason code. */
						__(
							'The sync failed (%s).',
							'qonnect-for-kobotoolbox'
						),
						reason
					)
				: __( 'None', 'qonnect-for-kobotoolbox' );
	}
}

/**
 * A time for display, or the empty text.
 *
 * @param {string|null} iso   ISO 8601 time.
 * @param {string}      empty Text when there is no time.
 * @return {string} Text.
 */
export function timeText( iso, empty ) {
	if ( ! iso ) {
		return empty;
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
 * The crontab line that runs WordPress's scheduled tasks every five
 * minutes when DISABLE_WP_CRON is set.
 *
 * @param {string} cronUrl This site's wp-cron.php address.
 * @return {string} Command.
 */
export function cronCommand( cronUrl ) {
	return `*/5 * * * * curl -fsS "${ cronUrl }?doing_wp_cron" > /dev/null 2>&1`;
}

/**
 * Whether the watchdog (hourly) has not run for over two hours, which means
 * nothing is triggering WP-Cron.
 *
 * @param {string|null} checkedAt Last watchdog check (ISO 8601).
 * @param {string}      now       Server time (ISO 8601).
 * @return {boolean} Stale.
 */
export function cronStale( checkedAt, now ) {
	if ( ! checkedAt ) {
		return true;
	}
	const last = new Date( checkedAt ).getTime();
	const current = new Date( now || Date.now() ).getTime();
	return Number.isNaN( last ) || current - last > 2 * 60 * 60 * 1000;
}
