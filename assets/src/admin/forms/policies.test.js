/**
 * Field Selector rules (FR-12, FR-14): default deny, grouping, the summary
 * and sending only what changed.
 */
import {
	ALLOWED,
	BLOCKED,
	changesToSave,
	groupFields,
	policiesOf,
	summarise,
} from './policies';
import { FIELDS } from './fixtures';

describe( 'policiesOf', () => {
	it( 'blocks every value field unless the server says allowed (FR-12)', () => {
		const withUnknown = FIELDS.map( ( field ) =>
			'household/size' === field.path
				? { ...field, policy: undefined }
				: field
		);

		expect( policiesOf( withUnknown ) ).toEqual( {
			district: BLOCKED,
			'household/head_name': BLOCKED,
			'household/size': BLOCKED,
			'household/members/member_age': BLOCKED,
		} );
	} );

	it( 'keeps allowed fields and leaves notes out', () => {
		const fields = FIELDS.map( ( field ) =>
			'district' === field.path ? { ...field, policy: ALLOWED } : field
		);

		const policies = policiesOf( fields );

		expect( policies.district ).toBe( ALLOWED );
		expect( policies ).not.toHaveProperty( 'thanks' );
	} );
} );

describe( 'groupFields', () => {
	it( 'groups by group path in form order, with repeats marked', () => {
		const groups = groupFields( FIELDS );

		expect( groups.map( ( g ) => g.path ) ).toEqual( [
			null,
			'household',
			'household/members',
		] );
		expect( groups[ 1 ].fields.map( ( f ) => f.name ) ).toEqual( [
			'head_name',
			'size',
		] );
		expect( groups[ 1 ].repeat ).toBe( false );
		expect( groups[ 2 ].repeat ).toBe( true );
		expect(
			groups.flatMap( ( g ) => g.fields ).map( ( f ) => f.name )
		).not.toContain( 'thanks' );
	} );
} );

describe( 'summarise', () => {
	it( 'counts shared, blocked and sensitive-but-shared fields', () => {
		const draft = {
			...policiesOf( FIELDS ),
			district: ALLOWED,
			'household/head_name': ALLOWED,
		};

		expect( summarise( FIELDS, draft ) ).toEqual( {
			fields: 4,
			shared: 2,
			blocked: 2,
			sensitiveShared: 1,
		} );
	} );
} );

describe( 'changesToSave', () => {
	const saved = policiesOf( FIELDS );

	it( 'sends only the fields that changed', () => {
		const draft = { ...saved, district: ALLOWED };

		expect( changesToSave( FIELDS, saved, draft ) ).toEqual( {
			policies: { district: ALLOWED },
			confirmSensitive: [],
		} );
	} );

	it( 'confirms each sensitive field being shared (FR-14)', () => {
		const draft = { ...saved, 'household/head_name': ALLOWED };

		expect( changesToSave( FIELDS, saved, draft ) ).toEqual( {
			policies: { 'household/head_name': ALLOWED },
			confirmSensitive: [ 'household/head_name' ],
		} );
	} );

	it( 'sends nothing when a change was undone', () => {
		expect( changesToSave( FIELDS, saved, { ...saved } ) ).toEqual( {
			policies: {},
			confirmSensitive: [],
		} );
	} );

	it( 'blocking a sensitive field needs no confirmation', () => {
		const shared = { ...saved, 'household/head_name': ALLOWED };
		const draft = { ...shared, 'household/head_name': BLOCKED };

		expect( changesToSave( FIELDS, shared, draft ) ).toEqual( {
			policies: { 'household/head_name': BLOCKED },
			confirmSensitive: [],
		} );
	} );
} );
