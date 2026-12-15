/**
 * Playwright configuration of the performance measurement (stage 6.1, docs/performance.md): Core Web Vitals of a
 * post page with and without the plugin, in Chromium, against the end-to-end site. It reuses the end-to-end suite's
 * global setup and teardown (its must-use plugin holds the switches the measurement uses).
 *
 * - `QUELORA_E2E_URL`, `QUELORA_E2E_WP_ENV`: as for the end-to-end suite (tests/e2e/playwright.config.mjs).
 * - `QUELORA_PERF_RUNS`: page loads per profile and variant (default 7); the report gives their medians.
 *
 * Not part of the end-to-end suite: it measures rather than checks, and takes a few minutes.
 */
import { defineConfig, devices } from '@playwright/test';
import { SITE_URL } from '../e2e/playwright.config.mjs';

export default defineConfig( {
	testDir: '.',
	testMatch: '*.spec.mjs',
	outputDir: '.results/output',
	globalSetup: '../e2e/global-setup.mjs',
	globalTeardown: '../e2e/global-teardown.mjs',
	fullyParallel: false,
	workers: 1,
	retries: 0,
	forbidOnly: true,
	timeout: 30 * 60 * 1000,
	expect: { timeout: 30 * 1000 },
	reporter: [ [ 'list' ] ],
	use: {
		...devices[ 'Desktop Chrome' ],
		baseURL: SITE_URL,
		locale: 'en-US',
	},
	projects: [ { name: 'chromium' } ],
} );
