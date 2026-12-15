/**
 * Entry of the wp-admin app: loads the user's language, then renders the app into the root element the admin page
 * printed (src/Admin/AdminPage.php). Replaces the dashboard's `src/index.js`: no router, no global CSS, and
 * `console` is left alone (other plugins share it).
 *
 * SPDX-License-Identifier: MIT
 */
import { createRoot } from '@wordpress/element';
import '../styles/variables.css';
import '../styles/overrides.css';
import '../styles/wp-reset.css';
import { getBootstrap } from '../platform/bootstrap';
import { ROOT_ID } from '../platform/emotion/createScopedCache';
import { initI18n } from '../platform/i18n';
import { isRtlLanguage } from '../platform/i18n/localeMap';
import AdminRoot from '../app/AdminRoot';

/**
 * Starts the app.
 */
async function boot() {
	const container = document.getElementById( ROOT_ID );
	if ( ! container ) {
		return;
	}
	const bootstrap = getBootstrap();
	const { language, dateLocale } = await initI18n( bootstrap.locale );
	const rtl = isRtlLanguage( language );
	container.setAttribute( 'lang', language );
	container.setAttribute( 'dir', rtl ? 'rtl' : 'ltr' );
	createRoot( container ).render(
		<AdminRoot
			bootstrap={ bootstrap }
			rtl={ rtl }
			dateLocale={ dateLocale }
		/>
	);
}

boot();
