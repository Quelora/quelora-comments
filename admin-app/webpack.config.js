/**
 * Build of the wp-admin app: the `@wordpress/scripts` webpack configuration with the app's entries (the admin page,
 * the block editor's panel, the classic editor's meta box and the editor script of the plugin's blocks), output in the plugin's `build/` folder and the
 * dashboard's legacy CSS scoped to the app's root element.
 *
 * - React, ReactDOM, the JSX runtime and `@wordpress/*` stay external: WordPress (6.6 or newer, decision D62)
 *   provides them, and `build/admin-app.asset.php` lists their script handles.
 * - CSS imported by the app goes through `postcss-prefix-selector`, so every rule only matches inside
 *   `#quelora-comments-root` (specs/admin-ui-porting.md §4.5). MUI's own styles are scoped at run time by the emotion
 *   cache (`src/platform/emotion/`).
 * - The plugin's PHP lives in `src/` at the repository root, which `@wordpress/scripts` would otherwise treat as its
 *   source folder: its block.json and PHP copy steps are removed, as the app has neither.
 * - No `-rtl.css` copy: the app's direction follows its own language, not wp-admin's, so its one stylesheet uses
 *   logical properties and `[dir="rtl"]` rules instead (src/styles/overrides.css).
 * - Every build lists the npm packages it bundled in `node_modules/.cache/quelora-comments/bundled-packages.json`,
 *   from which tools/third-party-notices.mjs writes THIRD-PARTY-NOTICES.txt.
 *
 * SPDX-License-Identifier: MIT
 */
const fs = require( 'fs' );
const path = require( 'path' );
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );
const postcssPlugins = require( '@wordpress/postcss-plugins-preset' );
const prefixSelector = require( 'postcss-prefix-selector' );

/**
 * The element the app renders into; also the scope of every style rule.
 */
const ROOT_SELECTOR = '#quelora-comments-root';

const isProduction = process.env.NODE_ENV === 'production';

/**
 * Scopes a selector of the legacy CSS to the root element. Document-level selectors (`:root`, `html`, `body`, `*`)
 * become the root itself, and the dark theme and direction attributes are read from the root, where the app sets
 * them.
 *
 * @param {string} prefix   The root selector.
 * @param {string} selector The rule's selector.
 * @param {string} prefixed The selector with the prefix and a space.
 * @return {string} The scoped selector.
 */
function scopeSelector( prefix, selector, prefixed ) {
	if ( selector.startsWith( prefix ) ) {
		return selector;
	}
	if ( [ ':root', 'html', 'body', '*' ].includes( selector ) ) {
		return prefix;
	}
	if ( /^\[(data-theme|dir)\b/.test( selector ) ) {
		return `${ prefix }${ selector }`;
	}
	return prefixed;
}

const postcssOptions = {
	ident: 'postcss',
	sourceMap: ! isProduction,
	plugins: [
		prefixSelector( { prefix: ROOT_SELECTOR, transform: scopeSelector } ),
		...postcssPlugins,
		...( isProduction
			? [
					require( 'cssnano' )( {
						preset: [
							'default',
							{ discardComments: { removeAll: true } },
						],
					} ),
				]
			: [] ),
	],
};

/**
 * The CSS rules with the scoping PostCSS options in place of the default ones.
 *
 * @param {Object[]} rules Webpack module rules.
 * @return {Object[]} The rules.
 */
function withScopedCss( rules ) {
	return rules.map( ( rule ) => {
		if ( ! Array.isArray( rule.use ) ) {
			return rule;
		}
		return {
			...rule,
			use: rule.use.map( ( loader ) =>
				typeof loader === 'object' &&
				String( loader.loader ).includes( 'postcss-loader' )
					? { ...loader, options: { postcssOptions } }
					: loader
			),
		};
	} );
}

/**
 * The package-lock.json keys (`node_modules/<name>`, nested ones included) of the npm packages a build bundled.
 */
const BUNDLED_PACKAGES = path.resolve(
	__dirname,
	'../node_modules/.cache/quelora-comments/bundled-packages.json'
);

/**
 * Writes BUNDLED_PACKAGES after each build: the packages of every module in the output's chunks, concatenated
 * modules included. Externals (React, `@wordpress/*`) are not modules of the output, so they are not listed.
 */
class BundledPackagesPlugin {
	apply( compiler ) {
		const root = path.resolve( __dirname, '..' );
		compiler.hooks.afterEmit.tap(
			'BundledPackagesPlugin',
			( compilation ) => {
				const keys = new Set();
				const visit = ( module ) => {
					( module.modules || [] ).forEach( visit );
					const file = ( module.resource || '' ).split( '?' )[ 0 ];
					const marker = `${ path.sep }node_modules${ path.sep }`;
					const at = file.lastIndexOf( marker );
					if ( at < 0 ) {
						return;
					}
					const [ scope, name ] = file
						.slice( at + marker.length )
						.split( path.sep );
					const dir = file.slice( 0, at + marker.length );
					keys.add(
						path
							.relative(
								root,
								dir +
									( scope.startsWith( '@' )
										? `${ scope }/${ name }`
										: scope )
							)
							.split( path.sep )
							.join( '/' )
					);
				};
				// The modules in the output's chunks: CSS extraction also runs modules at build time (css-loader's
				// runtime), which are in the compilation but in no chunk.
				for ( const chunk of compilation.chunks ) {
					for ( const module of compilation.chunkGraph.getChunkModulesIterable(
						chunk
					) ) {
						visit( module );
					}
				}
				fs.mkdirSync( path.dirname( BUNDLED_PACKAGES ), {
					recursive: true,
				} );
				fs.writeFileSync(
					BUNDLED_PACKAGES,
					JSON.stringify( [ ...keys ].sort(), null, '\t' ) + '\n'
				);
			}
		);
	}
}

/**
 * The entry of the app with the component catalog (the Components tab, for the end-to-end tests). The release zip
 * leaves it out with the catalog's source, so the shipped source builds only the first configuration below: the
 * shipped `build/`.
 */
const CATALOG_ENTRY = path.resolve(
	__dirname,
	'src/entries/admin-catalog.jsx'
);

const appConfig = {
	...defaultConfig,
	entry: {
		'admin-app': path.resolve( __dirname, 'src/entries/admin.jsx' ),
		// The post editors (specs/admin-ui-porting.md §4.7): small scripts that load the dialog on demand.
		'editor-panel': path.resolve(
			__dirname,
			'src/entries/editor-panel.jsx'
		),
		'editor-metabox': path.resolve(
			__dirname,
			'src/entries/editor-metabox.js'
		),
		// The WordPress blocks' editor script (specs/blocks.md §9); their block.json and stylesheet stay in blocks/.
		blocks: path.resolve( __dirname, '../blocks/src/index.js' ),
	},
	output: {
		...defaultConfig.output,
		path: path.resolve( __dirname, '../build' ),
		// The catalog's build, written by its own configuration below.
		clean: { keep: /^catalog[\\/]/ },
	},
	module: {
		...defaultConfig.module,
		rules: withScopedCss( defaultConfig.module.rules ),
	},
	plugins: [
		...defaultConfig.plugins.filter(
			( plugin ) =>
				! [
					'CopyPlugin',
					'PhpFilePathsPlugin',
					'RtlCssPlugin',
				].includes( plugin.constructor.name )
		),
		new BundledPackagesPlugin(),
	],
	performance: {
		// webpack's warnings on minified sizes; the gzip budgets of the scripts the plugin enqueues are checked by
		// tools/check-bundle-budget.mjs (`npm run build:budget`).
		maxEntrypointSize: 1200 * 1024,
		maxAssetSize: 1200 * 1024,
	},
};

/**
 * The app with the component catalog, in its own compilation and folder (`build/catalog/`), so the app's own build
 * never references the catalog. wp-admin loads it instead of the app under `WP_DEBUG` when it is there
 * (src/Admin/App/AdminAssets.php). Its packages are those of the app plus the catalog's, so it does not write the
 * bundled packages' list, which THIRD-PARTY-NOTICES.txt reads for the shipped build.
 */
const catalogConfig = {
	...appConfig,
	name: 'catalog',
	entry: { 'admin-catalog': CATALOG_ENTRY },
	output: {
		...appConfig.output,
		path: path.resolve( __dirname, '../build/catalog' ),
		clean: true,
		uniqueName: 'quelora-comments-catalog',
	},
	plugins: appConfig.plugins.filter(
		( plugin ) => ! ( plugin instanceof BundledPackagesPlugin )
	),
};

module.exports = fs.existsSync( CATALOG_ENTRY )
	? [ appConfig, catalogConfig ]
	: appConfig;
