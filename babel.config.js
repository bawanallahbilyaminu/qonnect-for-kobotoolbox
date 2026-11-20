/**
 * Babel for the webpack build and Jest.
 *
 * Classic JSX (createElement from @wordpress/element) instead of the
 * automatic runtime: the automatic runtime makes scripts depend on the
 * react-jsx-runtime handle, which WordPress only registers from 6.6, and the
 * plugin supports WordPress 6.5. The named plugin runs before the preset's
 * own JSX transform, so that one finds no JSX left.
 */
module.exports = ( api ) => {
	api.cache( true );
	return {
		presets: [ require.resolve( '@wordpress/babel-preset-default' ) ],
		plugins: [
			[
				require.resolve( '@babel/plugin-transform-react-jsx' ),
				{
					runtime: 'classic',
					pragma: 'createElement',
					pragmaFrag: 'Fragment',
				},
				'qonnect-classic-jsx',
			],
		],
	};
};
