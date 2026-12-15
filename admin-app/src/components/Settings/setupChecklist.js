/**
 * The essential setup items, without React: what the comments need before they can appear, and which of those the
 * site has not configured yet. The setup alert (SetupAlert.jsx) shows the missing ones on the Settings and Dashboard
 * tabs (task 3.16, decision D147).
 *
 * History: this was the checklist of the status card ported from quelora-dashboard
 * (src/components/Client/ClientCard.jsx: `buildGroupedChecklist`, `computeHealth`), with only the essential items
 * counting toward a complete setup (decision D119). The card is gone (D147): the cloud shows one per client, the
 * plugin serves one site, and the optional features' state (CAPTCHA, moderation, translation, the identity widget)
 * is in each of their sections. What stays is the rule for the essential items:
 * - The content sources: without them the widget has nowhere to show. They count as configured in deterministic
 *   mode too, where the plugin places the anchors and no selector is needed (decision D75).
 *
 * SPDX-License-Identifier: MIT
 */

/**
 * @typedef {Object} SetupItem
 * @property {string}  key      The item.
 * @property {string}  section  The settings section that configures it.
 * @property {string}  labelKey i18n key of its name.
 * @property {boolean} enabled  Whether it is configured.
 */

/**
 * The essential items of the site as the settings API returns it (S1).
 *
 * @param {Object} client The site (`{ config, postConfig, … }`).
 * @return {SetupItem[]} The items.
 */
export function essentialSetupItems( client ) {
	const entity = client?.config?.entityConfig || {};
	return [
		{
			key: 'content_sources',
			section: 'entity',
			labelKey: 'client.checklist.content_sources',
			enabled:
				entity.interactionPlacement?.deterministic === true ||
				Boolean( entity.selector?.trim() ),
		},
	];
}

/**
 * The essential items the site has not configured: none once the setup is complete.
 *
 * @param {Object} client The site.
 * @return {SetupItem[]} The missing items.
 */
export function missingSetupItems( client ) {
	return essentialSetupItems( client ).filter( ( entry ) => ! entry.enabled );
}
