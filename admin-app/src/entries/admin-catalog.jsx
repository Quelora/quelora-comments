/**
 * Entry of the wp-admin app with the component catalog (the Components tab, for the end-to-end tests): the catalog's
 * page, then the app itself. Built into `build/catalog/` only when this file is there (admin-app/webpack.config.js);
 * the release zip leaves it out, with the catalog's source and build.
 *
 * SPDX-License-Identifier: MIT
 */
import './catalog-page';
import './admin';
