/**
 * ESLint configuration: the `@wordpress/scripts` defaults, plus the plugin's own ignores.
 *
 * `widget/` holds the vendored widget build, and `tests/e2e/.results/` and
 * `tests/perf/.results/` the output of the end-to-end suite and of the performance measurement; none is linted here.
 */
const defaultConfig = require( '@wordpress/scripts/config/eslint.config.cjs' );

module.exports = [
	{
		ignores: [
			'widget/**',
			'tests/e2e/.results/**',
			'tests/perf/.results/**',
		],
	},
	...defaultConfig,
	{
		// The contract normalizer and the build checks are command-line tools: they report on the console.
		files: [ 'tests/contract/record/**/*.mjs', 'tools/**/*.mjs' ],
		rules: { 'no-console': 'off' },
	},
	{
		// The post editors' scripts use WordPress's own packages, which the build leaves external (the page loads them as
		// `wp.*` scripts, listed in `build/<entry>.asset.php`): they are not installed, and need not be.
		files: [
			'admin-app/src/entries/editor-*.{js,jsx}',
			'admin-app/src/editor/**',
			'blocks/src/**',
		],
		rules: {
			'import/no-unresolved': [ 'error', { ignore: [ '^@wordpress/' ] } ],
			'import/no-extraneous-dependencies': 'off',
		},
	},
	{
		// The front-end and admin app tests run on Node's own runner (`node --test`), with no test framework to install.
		files: [ 'tests/js/**/*.mjs' ],
		rules: { 'vitest/no-import-node-test': 'off' },
	},
];
