/**
 * The moderation providers' default settings: the model, its parameters and the prompt each provider starts with.
 * Ported from quelora-dashboard (src/components/Client/CommentsConfig.jsx, `DEFAULT_CONFIGS`), moved out of the
 * component so the Settings tab can tell the defaults the Moderation section fills in from a change
 * (hooks/siteConfig.js, `sameSettings`).
 *
 * SPDX-License-Identifier: MIT
 */

/*
 * Port change (D24): current default models, the provider's model parameters, and entries for Gemini and Grok (the
 * dashboard had none, so their prompt started empty). The server applies the same model defaults when
 * `configJson.model` is empty (src/Domain/Moderation/Llm/).
 */
export const DEFAULT_CONFIGS = Object.freeze( {
	DeepSeek: {
		apiKey: '',
		enabled: false,
		provider: 'DeepSeek',
		prompt: 'Analyze the following comment: "{text}". Determine if it meets our community guidelines. Respond with "Comment Rejected" if the comment contains offensive language, discrimination, spam or inappropriate content. Otherwise, respond with "Comment Approved".',
		configJson: {
			model: 'deepseek-flash',
			thinking: { type: 'disabled' },
			max_tokens: 1000,
			timeout: 5000,
		},
	},
	Gemini: {
		apiKey: '',
		enabled: false,
		provider: 'Gemini',
		prompt: 'Analyze the following comment: "{text}". Determine if it meets our community guidelines. Respond with "Comment Rejected" if the comment contains offensive language, discrimination, spam or inappropriate content. Otherwise, respond with "Comment Approved".',
		configJson: {
			model: 'gemini-3.1-flash-lite',
			maxOutputTokens: 1000,
			timeout: 5000,
		},
	},
	Grok: {
		apiKey: '',
		enabled: false,
		provider: 'Grok',
		prompt: 'Analyze the following comment: "{text}". Determine if it meets our community guidelines. Respond with "Comment Rejected" if the comment contains offensive language, discrimination, spam or inappropriate content. Otherwise, respond with "Comment Approved".',
		configJson: {
			model: 'grok-4.20-0309-non-reasoning',
			max_tokens: 1000,
			timeout: 5000,
		},
	},
	OpenAI: {
		apiKey: '',
		enabled: false,
		provider: 'OpenAI',
		prompt: 'Analyze the following comment: "{text}." Determine if it meets our community guidelines. Respond with "Comment Rejected" if the comment contains offensive language, discrimination, spam, or inappropriate content. Otherwise, respond with "Comment Approved."',
		configJson: {
			model: 'gpt-6-luna',
			reasoning_effort: 'none',
			max_tokens: 1000,
			timeout: 5000,
		},
	},
	Confluence: {
		apiKey: '',
		enabled: false,
		provider: 'Confluence',
		prompt: '',
		configJson: {
			strictness: 'medium',
			filters: {
				profanity: true,
				personal_attacks: true,
				sexual_content: true,
				discrimination: true,
			},
		},
	},
} );
