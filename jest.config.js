/**
 * Jest for the JS unit tests. Specs live next to sources as *.test.js and
 * run in jsdom with Testing Library's DOM matchers.
 */
module.exports = {
	testEnvironment: 'jsdom',
	roots: [ '<rootDir>/assets/src' ],
	testMatch: [ '**/*.test.js' ],
	testPathIgnorePatterns: [ '/node_modules/', '/build/', '/vendor/' ],
	setupFilesAfterEnv: [ '<rootDir>/assets/src/test-setup.js' ],
	// @wordpress/theme and uuid (pulled in by @wordpress/components) ship only
	// ES modules, so Babel transforms them like the project's own files.
	transform: {
		'^.+\\.[mc]?[jt]sx?$': 'babel-jest',
	},
	transformIgnorePatterns: [ '/node_modules/(?!(@wordpress/theme|uuid)/)' ],
	moduleFileExtensions: [ 'js', 'mjs', 'cjs', 'jsx', 'json' ],
	moduleNameMapper: {
		'\\.(css|scss)$': '<rootDir>/assets/src/__mocks__/style.js',
	},
};
