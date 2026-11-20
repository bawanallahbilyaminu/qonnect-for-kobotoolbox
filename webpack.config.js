/**
 * Extends the @wordpress/scripts config: blocks under assets/src/blocks are
 * discovered from block.json automatically; the admin app is an extra entry.
 * Licences of vendored libraries are copied into build/ so they ship in the
 * plugin zip (WordPress.org guidelines). The plugin zip ships this file and
 * assets/src, so `npm ci && npm run build` rebuilds build/ from them.
 */
const path = require( 'path' );
const CopyPlugin = require( 'copy-webpack-plugin' );
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );

const defaultEntry =
	typeof defaultConfig.entry === 'function'
		? defaultConfig.entry()
		: defaultConfig.entry || {};

const GUARD = "defined( 'ABSPATH' ) || exit; ";

/**
 * Starts every generated *.asset.php with the ABSPATH guard, like every
 * other PHP file of the plugin, so none can be loaded directly.
 */
class GuardAssetPhp {
	apply( compiler ) {
		const { Compilation, sources } = compiler.webpack;
		compiler.hooks.thisCompilation.tap(
			'GuardAssetPhp',
			( compilation ) => {
				compilation.hooks.processAssets.tap(
					{
						name: 'GuardAssetPhp',
						stage: Compilation.PROCESS_ASSETS_STAGE_REPORT,
					},
					( assets ) => {
						for ( const name of Object.keys( assets ) ) {
							const source = assets[ name ].source().toString();
							if (
								name.endsWith( '.asset.php' ) &&
								! source.includes( GUARD )
							) {
								compilation.updateAsset(
									name,
									new sources.RawSource(
										source.replace(
											/^<\?php\s*/,
											`<?php ${ GUARD }`
										)
									)
								);
							}
						}
					}
				);
			}
		);
	}
}

module.exports = {
	...defaultConfig,
	entry: {
		...defaultEntry,
		'admin/index': path.resolve( __dirname, 'assets/src/admin/index.js' ),
	},
	plugins: [
		...defaultConfig.plugins,
		new GuardAssetPhp(),
		new CopyPlugin( {
			patterns: [
				{
					from: path.resolve(
						__dirname,
						'assets/src/vendor/leaflet/LICENSE'
					),
					to: 'vendor/leaflet/LICENSE',
					toType: 'file',
				},
			],
		} ),
	],
};
