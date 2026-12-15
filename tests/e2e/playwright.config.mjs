/**
 * Playwright configuration of the end-to-end suite (stage 2, task 2.8): the widget, the loader and the public API
 * together, in Chromium, against a wp-env site.
 *
 * - `QUELORA_E2E_URL`: the site (default: the wp-env tests site, http://localhost:8889).
 * - `QUELORA_E2E_WP_ENV`: the wp-env config of that site, used to run WP-CLI in it (default: .wp-env.tests.json).
 * - `QUELORA_E2E_WORKERS`: how many spec files run at once (default 4).
 *
 * Spec files run in parallel, each in one worker with its tests in order (the scenario is one story told in order by
 * two users). Tests tagged `@global-state` (GLOBAL_STATE in lib/site.mjs) change or read what the whole site shares:
 * site options, the plugin's settings, the job switches, the run's post and the default category's archive. They run
 * in the `global-state` project, one at a time, after every test of the `parallel` project has finished (its
 * dependency; when a test of `parallel` fails, they do not run). Playwright runs a dependency in full, whatever files
 * are given, so `npm run test:e2e:spec -- <files>` adds `--no-deps --workers=1`: only those files, one test at a
 * time. Nothing is retried: a step that passes only on a second attempt hides a defect.
 *
 * Results go to `.results/` for the tests site and `.results-<variant>/` for another wp-env config (`.wp-env.min.json`:
 * `.results-min/`), so the suites of two sites can run at once: Playwright empties its output folder when it starts.
 */
import { defineConfig, devices } from '@playwright/test';

export const SITE_URL = (
	process.env.QUELORA_E2E_URL || 'http://localhost:8889'
).replace( /\/$/, '' );

/** Set by tests/release/run.sh: the site runs the plugin installed from the release zip. */
const RELEASE = process.env.QUELORA_E2E_RELEASE === '1';
const WP_ENV = process.env.QUELORA_E2E_WP_ENV || '.wp-env.tests.json';
const VARIANT = WP_ENV.replace( /^.*\.wp-env\.?/, '' ).replace(
	/\.?json$/,
	''
);

export default defineConfig( {
	testDir: '.',
	testMatch: '*.spec.mjs',
	outputDir:
		VARIANT === 'tests' ? '.results' : `.results-${ VARIANT || 'dev' }`,
	globalSetup: './global-setup.mjs',
	globalTeardown: './global-teardown.mjs',
	fullyParallel: false,
	workers: Number( process.env.QUELORA_E2E_WORKERS ) || 4,
	retries: 0,
	forbidOnly: true,
	timeout: 60 * 1000,
	expect: { timeout: 15 * 1000 },
	reporter: [ [ 'list' ] ],
	use: {
		...devices[ 'Desktop Chrome' ],
		baseURL: SITE_URL,
		viewport: { width: 1280, height: 900 },
		locale: 'en-US',
		trace: 'retain-on-failure',
		screenshot: 'only-on-failure',
	},
	// On a site installed from the release zip (tests/release/run.sh) the tests tagged @kitchen-sink do not run: the
	// zip does not ship the admin app's component catalog they use. A project's own grep takes precedence over the
	// command line's, so the projects carry it.
	projects: [
		{
			name: 'parallel',
			grepInvert: RELEASE
				? /@global-state|@kitchen-sink/
				: /@global-state/,
		},
		{
			name: 'global-state',
			grep: /@global-state/,
			grepInvert: RELEASE ? /@kitchen-sink/ : undefined,
			dependencies: [ 'parallel' ],
			workers: 1,
		},
	],
} );
