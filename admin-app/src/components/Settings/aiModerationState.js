/**
 * What the Moderation section says about WordPress's AI Client, without React: the notice for each state the server
 * answers (`GET /settings/ai-moderation`) and the outcome of the settings test (admin route S4), which names the
 * same state when nothing could be asked.
 *
 * SPDX-License-Identifier: MIT
 */

/** The message of each state in which nothing can answer. */
const MISSING = Object.freeze( {
	needs_wordpress: 'client.moderation_ai_needs_wordpress',
	disabled: 'client.moderation_ai_disabled',
	no_provider: 'client.moderation_ai_no_provider',
	prevented: 'client.moderation_ai_prevented',
} );

/**
 * The notice of a state of the AI Client.
 *
 * @param {unknown} state `ready`, `needs_wordpress`, `disabled`, `no_provider` or `prevented`.
 * @return {{severity: string, messageKey: string, unchecked: boolean, connectors: boolean}|null} How to show it:
 *         `unchecked` adds that comments are published without the check, `connectors` the link to Settings →
 *         Connectors. Null for a state the app does not know: nothing is shown.
 */
export function aiStateNotice( state ) {
	if ( state === 'ready' ) {
		return {
			severity: 'success',
			messageKey: 'client.moderation_ai_ready',
			unchecked: false,
			connectors: false,
		};
	}
	if ( typeof state !== 'string' || ! Object.hasOwn( MISSING, state ) ) {
		return null;
	}
	return {
		severity: 'warning',
		messageKey: MISSING[ state ],
		unchecked: true,
		connectors: state === 'no_provider',
	};
}

/**
 * The outcome of the settings test.
 *
 * @param {Object} response      The response body: `{isApproved, reason, unavailable?}`.
 * @param {string} defaultReason The reason shown when the response has none.
 * @return {{isApproved: boolean, reason: string, unavailable: string|null}} `unavailable` is the AI Client's state
 *         when nothing was sent, else null.
 */
export function testOutcome( response, defaultReason ) {
	const unavailable =
		typeof response?.unavailable === 'string' && response.unavailable
			? response.unavailable
			: null;
	return {
		isApproved: unavailable === null && response?.isApproved === true,
		reason:
			typeof response?.reason === 'string' && response.reason
				? response.reason
				: defaultReason,
		unavailable,
	};
}
