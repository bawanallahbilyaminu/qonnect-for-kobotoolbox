/**
 * "Publish data" (FR-16): whether visitors may see this form's shared
 * fields. Off by default; while off, the site's public data routes and
 * blocks treat the form as if it did not exist. The switch saves at once.
 */
import { createElement, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Notice, Spinner, ToggleControl } from '@wordpress/components';
import { publishForm } from '../api';
import { describeError } from '../errors';
import { formatDateTime } from './format';

/**
 * @param {Object}                        props
 * @param {number}                        props.formId      Form id.
 * @param {boolean}                       props.published   Saved state.
 * @param {?string}                       props.publishedAt Saved time (ISO 8601) or null.
 * @param {number}                        props.shared      Fields saved as shared.
 * @param {(published: boolean) => void=} props.onChange    Called after a save.
 */
export default function PublishSwitch( {
	formId,
	published: initial,
	publishedAt: initialAt,
	shared,
	onChange,
} ) {
	const [ published, setPublished ] = useState( !! initial );
	const [ publishedAt, setPublishedAt ] = useState( initialAt || null );
	const [ busy, setBusy ] = useState( false );
	const [ notice, setNotice ] = useState( null );

	const toggle = async ( next ) => {
		if ( busy ) {
			return;
		}
		setBusy( true );
		setNotice( null );
		try {
			const response = await publishForm( formId, next );
			setPublished( response.published );
			setPublishedAt( response.published_at );
			setNotice( {
				status: 'success',
				message: response.published
					? __(
							'Published. The shared fields of this form are now public.',
							'qonnect-for-kobotoolbox'
						)
					: __(
							'Unpublished. Visitors can no longer see this form’s data.',
							'qonnect-for-kobotoolbox'
						),
			} );
			if ( onChange ) {
				onChange( response.published );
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

	return (
		<section
			className="qonnect-panel qonnect-publish"
			aria-labelledby="qonnect-publish-title"
		>
			<h2 id="qonnect-publish-title">
				{ __( 'Publish data', 'qonnect-for-kobotoolbox' ) }
			</h2>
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
			<div className="qonnect-publish__control">
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __(
						'Publish this form’s shared fields on this site',
						'qonnect-for-kobotoolbox'
					) }
					help={ __(
						'Once published, every shared field is public: anyone can read it on pages with a Qonnect block or through this site’s data API, without logging in. Fields you have not shared are never published. Turning this off hides the data again at once.',
						'qonnect-for-kobotoolbox'
					) }
					checked={ published }
					disabled={ busy }
					onChange={ toggle }
				/>
				{ busy && <Spinner /> }
			</div>
			<p className="qonnect-help" aria-live="polite">
				{ published
					? sprintf(
							/* translators: 1: number of shared fields, 2: date. */
							_n(
								'Published: %1$d shared field is public (since %2$s).',
								'Published: %1$d shared fields are public (since %2$s).',
								shared,
								'qonnect-for-kobotoolbox'
							),
							shared,
							formatDateTime(
								publishedAt,
								__( 'unknown', 'qonnect-for-kobotoolbox' )
							)
						)
					: __(
							'Not published: blocks and the data API show nothing from this form.',
							'qonnect-for-kobotoolbox'
						) }
			</p>
		</section>
	);
}
