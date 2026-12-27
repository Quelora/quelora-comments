/**
 * The Moderation section's defaults: the prompt and the model parameters it starts with. Moved out of the component
 * so the Settings tab can tell the defaults the section fills in from a change (hooks/siteConfig.js,
 * `sameSettings`).
 *
 * The model is asked through WordPress's AI Client: the provider, its credentials and its models are set in
 * Settings → Connectors, so there is no provider, key or model to default here.
 *
 * SPDX-License-Identifier: MIT
 */

/** The prompt of a site that wrote none, as the server applies it (ModerationAnalysis::DEFAULT_PROMPT). */
export const DEFAULT_PROMPT =
	'Analyze the following comment: "{text}". Determine if it meets our community guidelines. Respond with "Comment Rejected" if the comment contains offensive language, discrimination, spam or inappropriate content. Otherwise, respond with "Comment Approved".';

/** The model parameters: the answer's token limit and the wait, in milliseconds (the server caps it at 10 s). */
export const DEFAULT_OPTIONS = Object.freeze( {
	max_tokens: 1000,
	timeout: 5000,
} );
