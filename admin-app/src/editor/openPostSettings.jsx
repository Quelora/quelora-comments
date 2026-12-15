/**
 * The comment settings dialog of the post editors (specs/admin-ui-porting.md §4.7, T20), loaded on demand
 * (./loadPostSettings.js). Everything the admin app's post form needs comes with it: MUI, the scoped styles, the
 * translations in the user's language.
 *
 * The dialog renders in a React root of its own on `div#quelora-comments-root`, appended to `<body>`: the element
 * every style of the admin app is scoped to (§4.5), outside the editor's React tree, so neither the editor's contexts
 * nor its event handlers reach the dialog, and the dialog's styles reach nothing else. React itself is WordPress's,
 * the editor's own copy (`wp.element`), so hooks work in both.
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
import PostSettingsDialog from './PostSettingsDialog';

/** The root, once ready: `{ root, bootstrap, rtl, dateLocale }`. */
let ready = null;

/** Count of openings, which gives each one a fresh form. */
let openings = 0;

/**
 * Loads the user's language and creates the root, once.
 *
 * @return {Promise<Object>} The root and what the dialog needs.
 */
function prepare() {
	if ( ! ready ) {
		ready = ( async () => {
			const bootstrap = getBootstrap();
			const { language, dateLocale } = await initI18n( bootstrap.locale );
			const rtl = isRtlLanguage( language );
			let host = document.getElementById( ROOT_ID );
			if ( ! host ) {
				host = document.createElement( 'div' );
				host.id = ROOT_ID;
				document.body.appendChild( host );
			}
			host.setAttribute( 'lang', language );
			host.setAttribute( 'dir', rtl ? 'rtl' : 'ltr' );
			return { root: createRoot( host ), bootstrap, rtl, dateLocale };
		} )().catch( ( error ) => {
			ready = null;
			throw error;
		} );
	}
	return ready;
}

/**
 * Opens the dialog for a post.
 *
 * @param {Object}                 options
 * @param {string}                 options.entity  The post's entity.
 * @param {Object}                 options.config  Its effective comment settings, the form's start when the post
 *                                                 has no Quelora post yet (a draft).
 * @param {boolean}                options.stored  Whether it has a Quelora post, which the form then loads (P2).
 * @param {(post: Object) => void} options.onSaved Called with the saved post (P3's `post`).
 * @return {Promise<void>} Resolves once the dialog is shown.
 */
export async function openPostSettings( { entity, config, stored, onSaved } ) {
	const { root, bootstrap, rtl, dateLocale } = await prepare();
	openings += 1;
	root.render(
		<PostSettingsDialog
			key={ openings }
			bootstrap={ bootstrap }
			rtl={ rtl }
			dateLocale={ dateLocale }
			entity={ entity }
			config={ config }
			stored={ stored }
			onSaved={ onSaved }
		/>
	);
}
