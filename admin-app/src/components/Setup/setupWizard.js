/**
 * The setup wizard's rules, without React (specs/admin-ui-porting.md T19): its steps and their place in the URL
 * (`&step=`), the form the saved settings pre-fill, the checks of each step and what the wizard saves (S3). Ported
 * from quelora-dashboard (src/components/Setup/SetupWizard.jsx: `CMS_PRESETS`, `INITIAL_FORM`, `validateStep`).
 *
 * Port changes:
 * - No registration, e-mail verification or session phases: the administrator is already signed in to WordPress.
 * - Basics: the site name is the site's label (the `description` S3 saves, at most 50 characters); the site address
 *   and the language are WordPress's (S3 ignores the address, and the widget follows the site language, D13), so
 *   they are shown, not edited, and not sent.
 * - Authentication (Q4, decisions D1, D68): commenters sign in with their WordPress account, so there is no JWT
 *   secret, login mode or login URL to enter. The step says how members sign in and register, and saves nothing.
 * - Selectors: only the WordPress preset. Its modes are the plugin's: the anchors the plugin prints (deterministic
 *   placement, decision D17, the default) or the theme's own CSS selectors. The original's "automatic detection"
 *   needed a discovery service the plugin does not have, and its "deterministic" mode asked for selectors.
 * - Done replaces the integration step (connection string, snippet): the plugin injects the widget itself.
 * - The save happens when the selectors step is finished, as in the original, but a failed save keeps the wizard on
 *   that step with the error instead of showing the last step.
 *
 * SPDX-License-Identifier: MIT
 */

/** The steps, in order; `&step=` holds the position from 1. */
export const STEPS = Object.freeze( [ 'basics', 'auth', 'selectors', 'done' ] );

/** Position of the last step that asks for something (its Next button saves). */
export const LAST_INPUT_STEP = 3;

/** Longest site name the API accepts (the site's label, SiteDescription::MAX_LENGTH). */
export const SITE_NAME_MAX_LENGTH = 50;

/** The original's WordPress preset (`CMS_PRESETS.wordpress`). */
export const WORDPRESS_PRESET = Object.freeze( {
	entitySelector: 'article',
	entityIdAttribute: 'id',
	interactionPosition: 'after',
	interactionRelativeTo: '.entry-footer',
} );

/** Placement modes: the plugin's anchors, or the theme's CSS selectors. */
export const MODES = Object.freeze( {
	anchors: 'deterministic',
	selectors: 'selectors',
} );

/** The selector rule of the settings' content sources (EntityConfig.jsx). */
const SELECTOR = /^[a-zA-Z0-9\-_.#[\]:*()=~^$]+$/;

/**
 * The step a URL's `step` parameter names. Missing or unknown: the first; the last one only once the site is set up
 * (before that, the wizard has not saved and its summary would not be true).
 *
 * @param {string|undefined} param      The `step` parameter.
 * @param {boolean}          configured Whether the site is set up.
 * @return {number} The step's position, from 1.
 */
export function stepOf( param, configured ) {
	const step = Number.parseInt( param, 10 );
	if ( ! Number.isInteger( step ) || step < 1 || step > STEPS.length ) {
		return 1;
	}
	if ( step > LAST_INPUT_STEP && ! configured ) {
		return LAST_INPUT_STEP;
	}
	return step;
}

/**
 * The form the wizard starts with: the saved settings (S1's client) when they arrived, the bootstrap's site
 * otherwise.
 *
 * @param {Object|null} client    The site as S1 answers it (`description`, `config.entityConfig`), or null.
 * @param {Object}      bootstrap The bootstrap object (`site`).
 * @return {Object} The form.
 */
export function initialForm( client, bootstrap ) {
	const entity = client?.config?.entityConfig || {};
	const placement = entity.interactionPlacement || {};
	const anchors = ! client || placement.deterministic !== false;
	const stored = anchors
		? WORDPRESS_PRESET
		: {
				entitySelector: entity.selector || '',
				entityIdAttribute: entity.entityIdAttribute || '',
				interactionPosition: placement.position || 'after',
				interactionRelativeTo: placement.relativeTo || '',
			};
	return {
		siteName: String(
			client?.description || bootstrap.site?.name || ''
		).slice( 0, SITE_NAME_MAX_LENGTH ),
		siteUrl: bootstrap.site?.url || '',
		selectorMode: anchors ? MODES.anchors : MODES.selectors,
		...stored,
	};
}

/**
 * The problems of a step, by field; empty when the step may be left.
 *
 * @param {number}                  step     The step's position, from 1.
 * @param {Object}                  formData The form.
 * @param {(key: string) => string} t        The translator.
 * @return {Object<string, string>} The problems.
 */
export function validateStep( step, formData, t ) {
	const errors = {};
	if ( STEPS[ step - 1 ] === 'basics' ) {
		const name = formData.siteName.trim();
		if ( ! name ) {
			errors.siteName = t( 'setup.basics.err_site_name_required' );
		} else if ( name.length > SITE_NAME_MAX_LENGTH ) {
			errors.siteName = t( 'admin.setup.site_name_too_long' );
		}
	}
	if (
		STEPS[ step - 1 ] === 'selectors' &&
		formData.selectorMode === MODES.selectors
	) {
		if ( ! formData.entitySelector.trim() ) {
			errors.entitySelector = t(
				'setup.selectors.err_selector_required'
			);
		} else if ( ! SELECTOR.test( formData.entitySelector ) ) {
			errors.entitySelector = t( 'client.entity_selector_invalid' );
		}
		if ( ! formData.entityIdAttribute.trim() ) {
			errors.entityIdAttribute = t(
				'client.entity_id_attribute_required'
			);
		}
		if ( ! formData.interactionRelativeTo.trim() ) {
			errors.interactionRelativeTo = t(
				'client.interaction_relative_to_required'
			);
		}
	}
	return errors;
}

/**
 * What the wizard hands to `completeSetup` (api/setup.js): the site name and the placement. The address and the
 * language are left out, so S3 keeps WordPress's.
 *
 * @param {Object} formData The form.
 * @return {Object} The fields `completeSetup` reads.
 */
export function setupFields( formData ) {
	const anchors = formData.selectorMode === MODES.anchors;
	const placement = anchors ? WORDPRESS_PRESET : formData;
	return {
		siteName: formData.siteName.trim(),
		selectorMode: anchors ? 'deterministic' : 'selectors',
		entitySelector: placement.entitySelector.trim(),
		entityIdAttribute: placement.entityIdAttribute.trim(),
		interactionPosition: placement.interactionPosition,
		interactionRelativeTo: placement.interactionRelativeTo.trim(),
	};
}
