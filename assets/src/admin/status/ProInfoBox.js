/**
 * A plain information box about Qonnect Pro, a separate paid plugin, at
 * the end of the Status page: what it adds and one link. Each user can
 * dismiss it for good (saved in their user meta, POST /dismissed). Every
 * feature of this plugin works without it.
 */
import { createElement, useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button, ExternalLink } from '@wordpress/components';
import { dismiss, getDismissed } from '../api';

export const PRO_INFO_URL = 'https://qonnect.halalnumeriq.com.ng/pro/';

export const BOX_ID = 'info-box';

export default function ProInfoBox() {
	// Hidden until we know it was not dismissed, so it never flashes.
	const [ shown, setShown ] = useState( false );

	useEffect( () => {
		let live = true;
		Promise.resolve( getDismissed() )
			.then( ( body ) => {
				const dismissed = ( body && body.dismissed ) || [];
				if ( live ) {
					setShown( ! dismissed.includes( BOX_ID ) );
				}
			} )
			.catch( () => {} ); // Optional box: the page works without it.
		return () => {
			live = false;
		};
	}, [] );

	if ( ! shown ) {
		return null;
	}

	const close = () => {
		setShown( false );
		Promise.resolve( dismiss( BOX_ID ) ).catch( () => {} );
	};

	return (
		<section
			className="qonnect-panel qonnect-pro-info"
			aria-labelledby="qonnect-pro-info-title"
		>
			<div className="qonnect-pro-info__header">
				<h2 id="qonnect-pro-info-title">
					{ __( 'Qonnect Pro', 'qonnect-for-kobotoolbox' ) }
				</h2>
				<Button
					__next40pxDefaultSize
					variant="tertiary"
					onClick={ close }
				>
					{ __( 'Dismiss', 'qonnect-for-kobotoolbox' ) }
				</Button>
			</div>
			<p className="qonnect-help">
				{ __(
					'Qonnect Pro is a separate plugin with more ways to show your results, such as:',
					'qonnect-for-kobotoolbox'
				) }
			</p>
			<ul className="qonnect-pro-info__features">
				<li>{ __( 'Charts', 'qonnect-for-kobotoolbox' ) }</li>
				<li>
					{ __(
						'Instant sync of new submissions',
						'qonnect-for-kobotoolbox'
					) }
				</li>
				<li>
					{ __(
						'Forms that open with the visitor’s details filled in',
						'qonnect-for-kobotoolbox'
					) }
				</li>
			</ul>
			<p>
				<ExternalLink href={ PRO_INFO_URL }>
					{ __( 'About Qonnect Pro', 'qonnect-for-kobotoolbox' ) }
				</ExternalLink>
			</p>
		</section>
	);
}
