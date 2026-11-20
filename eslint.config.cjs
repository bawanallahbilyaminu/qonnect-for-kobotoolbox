/**
 * ESLint: the @wordpress/scripts defaults, plus
 * - the plugin's text domain for every translatable string;
 * - classic JSX: `createElement` from `@wordpress/element` is the JSX pragma
 *   (see babel.config.js), so importing it counts as using it;
 * - Jest globals for the admin app's tests (the WordPress test-unit config
 *   now targets Vitest).
 */
const defaults = require( '@wordpress/scripts/config/eslint.config.cjs' );

const jestGlobals = Object.fromEntries(
	[
		'jest',
		'describe',
		'it',
		'test',
		'expect',
		'beforeAll',
		'beforeEach',
		'afterAll',
		'afterEach',
	].map( ( name ) => [ name, 'readonly' ] )
);

module.exports = [
	// Vendored third-party code (Leaflet) is kept unmodified.
	{ ignores: [ 'assets/src/vendor/**' ] },
	...defaults,
	{
		settings: {
			react: {
				version: 'detect',
				pragma: 'createElement',
				fragment: 'Fragment',
			},
		},
		rules: {
			'@wordpress/i18n-text-domain': [
				'error',
				{ allowedTextDomain: 'qonnect-for-kobotoolbox' },
			],
			'react/jsx-uses-react': 'error',
		},
	},
	{
		files: [
			'assets/src/**/*.test.js',
			'assets/src/test-setup.js',
			'assets/src/__mocks__/**',
		],
		languageOptions: { globals: jestGlobals },
	},
];
