/**
 * Playwright configuration of the WordPress.org screenshots (tools/screenshots.sh): one spec that seeds a site with
 * synthetic posts, members and comments, and saves the screenshots to .wordpress-org/. It reuses the end-to-end
 * suite's global setup and helpers (tests/e2e/), on the site QUELORA_E2E_URL and QUELORA_E2E_WP_ENV name.
 *
 * SPDX-License-Identifier: MIT
 */
import { defineConfig, devices } from '@playwright/test';

export default defineConfig( {
	testDir: '.',
	testMatch: 'screenshots.spec.mjs',
	outputDir: '../../tests/e2e/.results/screenshots',
	globalSetup: '../../tests/e2e/global-setup.mjs',
	globalTeardown: '../../tests/e2e/global-teardown.mjs',
	fullyParallel: false,
	workers: 1,
	retries: 0,
	forbidOnly: true,
	timeout: 3 * 60 * 1000,
	expect: { timeout: 15 * 1000 },
	reporter: [ [ 'list' ] ],
	use: {
		...devices[ 'Desktop Chrome' ],
		baseURL: (
			process.env.QUELORA_E2E_URL || 'http://localhost:8893'
		).replace( /\/$/, '' ),
		viewport: { width: 1280, height: 800 },
		deviceScaleFactor: 1,
		locale: 'en-US',
		colorScheme: 'light',
		trace: 'retain-on-failure',
		screenshot: 'only-on-failure',
	},
	projects: [ { name: 'chromium' } ],
} );
