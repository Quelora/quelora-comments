/**
 * WordPress locales to the app's languages (specs/admin-ui-porting.md §4.6). Ported from quelora-dashboard
 * (`src/i18n.js`, `SUPPORTED_LOCALES`).
 *
 * SPDX-License-Identifier: MIT
 */

/**
 * The languages the dashboard ships, with their names.
 */
export const SUPPORTED_LOCALES = [
	{ code: 'en', label: 'English', native: 'English' },
	{ code: 'es', label: 'Spanish', native: 'Español' },
	{ code: 'pt', label: 'Portuguese', native: 'Português' },
	{ code: 'fr', label: 'French', native: 'Français' },
	{ code: 'de', label: 'German', native: 'Deutsch' },
	{ code: 'it', label: 'Italian', native: 'Italiano' },
	{ code: 'ru', label: 'Russian', native: 'Русский' },
	{ code: 'zh', label: 'Chinese', native: '中文' },
	{ code: 'ja', label: 'Japanese', native: '日本語' },
	{ code: 'ar', label: 'Arabic', native: 'العربية' },
	{ code: 'hi', label: 'Hindi', native: 'हिन्दी' },
	{ code: 'he', label: 'Hebrew', native: 'עברית' },
];

/**
 * The app language of a WordPress locale: its language part (`pt_BR` → `pt`, `zh_TW` → `zh`, `he_IL` → `he`) when
 * the app ships it, English otherwise.
 *
 * @param {string} wpLocale A WordPress locale, e.g. `es_ES`.
 * @return {string} A code of SUPPORTED_LOCALES.
 */
export function toAppLanguage( wpLocale ) {
	const language = String( wpLocale || '' )
		.split( /[_-]/ )[ 0 ]
		.toLowerCase();
	return SUPPORTED_LOCALES.some( ( locale ) => locale.code === language )
		? language
		: 'en';
}

/**
 * Languages written right to left.
 */
const RTL_LANGUAGES = [ 'ar', 'he' ];

/**
 * Whether an app language is written right to left. The app's direction follows its own language, not wp-admin's:
 * WordPress is right to left only when its own translation for the locale is installed.
 *
 * @param {string} language A code of SUPPORTED_LOCALES.
 * @return {boolean} Whether it is right to left.
 */
export function isRtlLanguage( language ) {
	return RTL_LANGUAGES.includes( language );
}
