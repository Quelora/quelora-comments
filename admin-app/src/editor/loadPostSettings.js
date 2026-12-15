/**
 * SPDX-License-Identifier: MIT
 */

/**
 * Loads the comment settings dialog (./openPostSettings.jsx) on demand: the editor panel and the classic meta box
 * download MUI, the translations and the post form only when the dialog is first opened.
 *
 * @return {Promise<{openPostSettings: (options: Object) => Promise<void>}>} The dialog's module.
 */
export const loadPostSettings = () =>
	import( /* webpackChunkName: "editor-dialog" */ './openPostSettings' );
