/**
 * Synthetic REST responses for the Forms tests (no real Kobo data).
 */

export const LANGUAGES = [ 'English (en)', 'Hausa (ha)' ];

const field = ( overrides ) => ( {
	group_path: null,
	repeat_path: null,
	kobo_type: overrides.type,
	choices: [],
	has_value: true,
	privacy_warnings: [],
	needs_confirmation: false,
	policy: 'blocked',
	...overrides,
} );

export const FIELDS = [
	field( {
		name: 'district',
		path: 'district',
		type: 'select_one',
		labels: { 'English (en)': 'District', 'Hausa (ha)': 'Gunduma' },
	} ),
	field( {
		name: 'head_name',
		path: 'household/head_name',
		group_path: 'household',
		type: 'text',
		labels: {
			'English (en)': 'Name of household head',
			'Hausa (ha)': 'Sunan maigida',
		},
		privacy_warnings: [ 'free_text', 'identifier_name' ],
		needs_confirmation: true,
	} ),
	field( {
		name: 'size',
		path: 'household/size',
		group_path: 'household',
		type: 'integer',
		labels: {
			'English (en)': 'Household size',
			'Hausa (ha)': 'Yawan iyali',
		},
	} ),
	field( {
		name: 'member_age',
		path: 'household/members/member_age',
		group_path: 'household/members',
		repeat_path: 'household/members',
		type: 'integer',
		labels: { 'English (en)': 'Age', 'Hausa (ha)': 'Shekaru' },
	} ),
	field( {
		name: 'thanks',
		path: 'thanks',
		type: 'note',
		labels: { 'English (en)': 'Thank you' },
		has_value: false,
		policy: null,
	} ),
];

export function schema( overrides = {} ) {
	return {
		form_id: 12,
		name: 'Household survey',
		languages: LANGUAGES,
		fields: FIELDS,
		embed: {
			anonymous_submissions: true,
			account_requires_login: true,
			login_warning: 'none',
		},
		orphaned_policies: [],
		summary: { fields: 4, shared: 0, sensitive_shared: 0 },
		published: false,
		published_at: null,
		...overrides,
	};
}

export function settings( overrides = {} ) {
	return {
		form_id: 12,
		settings: {
			label_language: null,
			date_format: 'site',
			number_format: 'site',
			min_group_size: 5,
			aggregate_only: false,
			sync_interval: 'hourly',
			...overrides,
		},
		options: {
			label_language: LANGUAGES,
			date_format: [ 'site', 'Y-m-d', 'd/m/Y', 'm/d/Y', 'j F Y' ],
			number_format: [
				'site',
				'plain',
				'comma_dot',
				'dot_comma',
				'space_comma',
			],
			min_group_size: { min: 5, max: 100, default: 5 },
			sync_interval: [
				'qonnect_15min',
				'qonnect_30min',
				'hourly',
				'qonnect_6h',
				'twicedaily',
				'daily',
			],
		},
	};
}

export const CONNECTION = {
	id: 3,
	name: 'Field team',
	server_url: 'https://kf.kobotoolbox.org',
	kobo_username: 'synthetic_user',
	status: 'active',
	created_at: '2026-11-10T12:00:00Z',
	updated_at: '2026-11-10T12:00:00Z',
	verified_at: '2026-11-10T12:00:00Z',
};

export function asset( overrides = {} ) {
	return {
		uid: 'aSynthetic000000000001',
		name: 'Household survey',
		deployed: true,
		deployment_status: 'deployed',
		submission_count: 1200,
		last_submission_time: '2026-11-09T08:30:00Z',
		anonymous_submissions: true,
		login_warning: 'none',
		form_id: null,
		...overrides,
	};
}

export function assetPage( items, overrides = {} ) {
	return {
		connection_id: 3,
		account_requires_login: true,
		page: 1,
		per_page: 25,
		total: items.length,
		total_pages: 1,
		items,
		...overrides,
	};
}
