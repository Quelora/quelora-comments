/**
 * The component catalog's page (the Components tab, for the end-to-end tests): set only by the catalog's own build,
 * `build/catalog/admin-catalog.js` (entry `src/entries/admin-catalog.jsx`), which wp-admin loads instead of the app
 * under `WP_DEBUG` when that build is there. The app's own build never references the catalog, and the release zip
 * leaves both the catalog's build and its source out, so the shipped source builds the shipped `build/`.
 *
 * SPDX-License-Identifier: MIT
 */

/** @type {import('react').ComponentType|null} */
let page = null;

/**
 * Sets the catalog's page; called by the catalog's entry before the app starts.
 *
 * @param {import('react').ComponentType} component The page.
 */
export function setCatalogPage( component ) {
	page = component;
}

/**
 * The catalog's page, or null in the app's own build.
 *
 * @return {import('react').ComponentType|null} The page.
 */
export function catalogPage() {
	return page;
}
