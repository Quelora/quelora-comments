/**
 * i18next for the app (decision D60): the dashboard's JSON translations, keys `t('<file>.<key>')` as in the
 * original (`src/i18n.js`). English is bundled; the user's language, when another, is one chunk loaded before the
 * first render, so a page downloads at most one extra language.
 *
 * Interpolated values are not escaped by i18next (`escapeValue: false`, as in the original): React escapes text it
 * renders. A translated string must never be rendered as HTML (specs/admin-ui-porting.md C2).
 *
 * SPDX-License-Identifier: MIT
 */
import i18n from 'i18next';
import { initReactI18next } from 'react-i18next';
import english from '../../locales/en';
import { toAppLanguage } from './localeMap';

/**
 * Loads a language other than English.
 *
 * @param {string} language A code of SUPPORTED_LOCALES.
 * @return {Promise<Object>} Its `{ translation, dateLocale }`.
 */
async function loadLanguage( language ) {
	const module = await import(
		/* webpackChunkName: "locale-[request]" */
		/* webpackExclude: /[\\/]en[\\/]/ */
		`../../locales/${ language }/index.js`
	);
	return module.default;
}

/**
 * Starts i18next in the language of a WordPress locale. Falls back to English when the language chunk cannot be
 * loaded, so the app still renders.
 *
 * @param {string} wpLocale The user's WordPress locale.
 * @return {Promise<{i18n: Object, language: string, dateLocale: Object}>} The instance, its language and the
 *                                                                         date-fns locale for the date pickers
 *                                                                         (undefined for English, their default).
 */
export async function initI18n( wpLocale ) {
	let language = toAppLanguage( wpLocale );
	const resources = { en: { translation: english.translation } };
	let dateLocale;
	if ( language !== 'en' ) {
		try {
			const loaded = await loadLanguage( language );
			resources[ language ] = { translation: loaded.translation };
			dateLocale = loaded.dateLocale;
		} catch {
			language = 'en';
		}
	}
	await i18n.use( initReactI18next ).init( {
		resources,
		lng: language,
		fallbackLng: 'en',
		interpolation: { escapeValue: false },
		returnNull: false,
	} );
	return { i18n, language, dateLocale };
}
