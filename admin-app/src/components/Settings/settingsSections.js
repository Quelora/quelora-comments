/**
 * The sections of the Settings tab, in the groups its navigation shows (components/Settings/SettingsPanel.jsx), and
 * the section a `section` URL parameter opens. Without React, so the unit tests read it.
 *
 * SPDX-License-Identifier: MIT
 */

/**
 * The sections, in groups. `key` is the `section` URL parameter: the keys of the dashboard's tabs, so older links
 * keep working. Four groups since task 3.16 (D147): basics, moderation and security, rich content, notifications.
 */
export const SECTION_GROUPS = [
	{
		key: 'basics',
		labelKey: 'admin.settings.group_basics',
		sections: [
			{ key: 'general', labelKey: 'client.tab_general' },
			{ key: 'entity', labelKey: 'client.tab_content_sources' },
			{ key: 'widget', labelKey: 'client.tab_identity_widget' },
			{ key: 'defaults', labelKey: 'admin.settings.comment_defaults' },
			// Plugin addition (D145): members' social accounts.
			{ key: 'profiles', labelKey: 'admin.settings.profiles' },
		],
	},
	{
		key: 'security',
		labelKey: 'admin.settings.group_security',
		sections: [
			{ key: 'toxicity', labelKey: 'client.toxicity_config' },
			{ key: 'moderation', labelKey: 'client.tab_moderation' },
			{ key: 'captcha', labelKey: 'client.tab_captcha' },
			// Plugin addition (D140): read limits and block list.
			{ key: 'access', labelKey: 'admin.settings.access' },
		],
	},
	{
		key: 'content',
		labelKey: 'admin.settings.group_content',
		sections: [
			{ key: 'giphy', labelKey: 'client.tab_giphy' },
			// Plugin addition (D133): embeds and code highlighting.
			{ key: 'embeds', labelKey: 'admin.settings.embeds_and_code' },
			// Plugin addition (stage 11.3): audio comments.
			{ key: 'audio', labelKey: 'admin.settings.audio_title' },
			{ key: 'translation', labelKey: 'client.translation_config' },
		],
	},
	{
		key: 'notifications',
		labelKey: 'admin.settings.group_notifications',
		sections: [
			// Plugin addition (D155): the notification e-mails' branding, preview and test.
			{ key: 'email', labelKey: 'admin.settings.email_title' },
			// Plugin addition (D141): Web Push notifications.
			{ key: 'push', labelKey: 'admin.settings.push_title' },
		],
	},
];

/** Every section, in order. */
export const SECTIONS = SECTION_GROUPS.flatMap( ( group ) => group.sections );

/**
 * The section a `section` parameter names; the first one for anything else.
 *
 * @param {string|undefined} section The parameter.
 * @return {{key: string, labelKey: string}} The section.
 */
export function sectionOf( section ) {
	return SECTIONS.find( ( entry ) => entry.key === section ) || SECTIONS[ 0 ];
}
