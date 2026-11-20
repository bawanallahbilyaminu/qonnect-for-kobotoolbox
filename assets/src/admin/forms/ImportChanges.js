/**
 * What an import changed (FR-12): new fields start Blocked; removed fields
 * keep their setting, marked orphaned; a shared field that gained a privacy
 * warning is set back to Blocked.
 */
import { createElement, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import { savePolicies } from '../api';
import { describeError } from '../errors';

/**
 * Plain words for one kind of change to a field.
 *
 * @param {string} what Change code from the server.
 * @return {string} Description.
 */
export function changeName( what ) {
	switch ( what ) {
		case 'type':
		case 'kobo_type':
			return __( 'question type', 'qonnect-for-kobotoolbox' );
		case 'repeat':
			return __( 'repeat group', 'qonnect-for-kobotoolbox' );
		case 'choices':
			return __( 'choices', 'qonnect-for-kobotoolbox' );
		case 'labels':
			return __( 'labels', 'qonnect-for-kobotoolbox' );
		default:
			return what;
	}
}

/**
 * Whether an import reported any change.
 *
 * @param {Object} changes `changes` from POST /forms.
 * @return {boolean} Any change.
 */
export function hasChanges( changes ) {
	return [ 'added', 'removed', 'changed', 'reblocked' ].some(
		( key ) => changes && ( changes[ key ] || [] ).length > 0
	);
}

/**
 * One titled list of paths, or nothing when empty.
 *
 * @param {Object}   props
 * @param {string}   props.title      Heading.
 * @param {string}   props.note       Explanation under the heading.
 * @param {string[]} props.items      Lines.
 * @param {Object}   [props.children] Shown instead of the plain list.
 */
function Section( { title, note, items, children } ) {
	if ( ! items.length ) {
		return null;
	}
	return (
		<div className="qonnect-changes__section">
			<h4>{ title }</h4>
			{ note && <p className="qonnect-help">{ note }</p> }
			{ children || (
				<ul>
					{ items.map( ( item ) => (
						<li key={ item }>
							<code>{ item }</code>
						</li>
					) ) }
				</ul>
			) }
		</div>
	);
}

/**
 * New fields after a re-import, each still blocked, with a one-click
 * "Share". A field that may contain personal data still needs its
 * confirmation when the server requires one (it answers
 * qonnect_sensitive_unconfirmed; share it under Choose fields), and
 * otherwise only its warning.
 *
 * @param {Object}   props
 * @param {number}   props.formId Form id.
 * @param {string[]} props.paths  New field paths.
 */
function AddedFields( { formId, paths } ) {
	const [ shared, setShared ] = useState( {} );
	const [ errors, setErrors ] = useState( {} );
	const share = async ( path ) => {
		setErrors( ( current ) => ( { ...current, [ path ]: null } ) );
		try {
			await savePolicies( formId, { [ path ]: 'allowed' }, [] );
			setShared( ( current ) => ( { ...current, [ path ]: true } ) );
		} catch ( error ) {
			setErrors( ( current ) => ( {
				...current,
				[ path ]: describeError( error ).message,
			} ) );
		}
	};
	return (
		<ul className="qonnect-changes__added">
			{ paths.map( ( path ) => (
				<li key={ path }>
					<code>{ path }</code>{ ' ' }
					{ shared[ path ] ? (
						<span className="qonnect-changes__shared">
							{ __( 'Shared', 'qonnect-for-kobotoolbox' ) }
						</span>
					) : (
						<Button
							variant="link"
							onClick={ () => share( path ) }
							aria-label={ sprintf(
								/* translators: %s: field path. */
								__( 'Share %s', 'qonnect-for-kobotoolbox' ),
								path
							) }
						>
							{ __( 'Share', 'qonnect-for-kobotoolbox' ) }
						</Button>
					) }
					{ errors[ path ] && (
						<span className="qonnect-changes__error" role="alert">
							{ ' ' }
							{ errors[ path ] }
						</span>
					) }
				</li>
			) ) }
		</ul>
	);
}

/**
 * @param {Object}  props
 * @param {Object}  props.changes  `changes` from POST /forms.
 * @param {boolean} props.created  Whether the form was new.
 * @param {number}  [props.formId] Form id (adds "Share" to new fields).
 */
export default function ImportChanges( { changes, created, formId } ) {
	if ( created ) {
		return null;
	}
	if ( ! hasChanges( changes ) ) {
		return (
			<p>
				{ __(
					'No fields changed since the last import.',
					'qonnect-for-kobotoolbox'
				) }
			</p>
		);
	}
	const added = changes.added || [];
	const removed = changes.removed || [];
	const changed = ( changes.changed || [] ).map(
		( { path, what } ) =>
			`${ path }: ${ what.map( changeName ).join( ', ' ) }`
	);
	const reblocked = changes.reblocked || [];

	return (
		<div className="qonnect-changes">
			<Section
				title={ sprintf(
					/* translators: %d: number of fields. */
					_n(
						'%d new field',
						'%d new fields',
						added.length,
						'qonnect-for-kobotoolbox'
					),
					added.length
				) }
				note={ __(
					'New fields are blocked until you choose to share them.',
					'qonnect-for-kobotoolbox'
				) }
				items={ added }
			>
				{ formId ? (
					<AddedFields formId={ formId } paths={ added } />
				) : null }
			</Section>
			<Section
				title={ sprintf(
					/* translators: %d: number of fields. */
					_n(
						'%d field removed from the form',
						'%d fields removed from the form',
						removed.length,
						'qonnect-for-kobotoolbox'
					),
					removed.length
				) }
				note={ __(
					'Their settings are kept in case they come back, but they are never shared.',
					'qonnect-for-kobotoolbox'
				) }
				items={ removed }
			/>
			<Section
				title={ sprintf(
					/* translators: %d: number of fields. */
					_n(
						'%d field changed',
						'%d fields changed',
						changed.length,
						'qonnect-for-kobotoolbox'
					),
					changed.length
				) }
				items={ changed }
			/>
			<Section
				title={ sprintf(
					/* translators: %d: number of fields. */
					_n(
						'%d field blocked again',
						'%d fields blocked again',
						reblocked.length,
						'qonnect-for-kobotoolbox'
					),
					reblocked.length
				) }
				note={ __(
					'These shared fields may now contain personal data, so they were set back to blocked. Check them and confirm again if you still want to share them.',
					'qonnect-for-kobotoolbox'
				) }
				items={ reblocked }
			/>
		</div>
	);
}
