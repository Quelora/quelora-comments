/**
 * The settings form's data rules, without React: its defaults, how a loaded client becomes the form, the checks run
 * before saving and how a server error names fields. Ported from quelora-dashboard (src/hooks/useClient.js:
 * `DEFAULT_CONFIG`, `handleEditClient`, `validateConfig`, `validateGeneralConfig`, `parseFieldErrors`,
 * `extractServerError`).
 *
 * Port changes: the plugin edits one site, so there is no client list, no VAPID, e-mail, network or enterprise
 * settings, and no login, CORS or geolocation module (WordPress owns logins, the widget is same-origin, decision
 * D48). The API and site URLs are read-only. The description needs one character instead of three (decision D53).
 * The checks return the message instead of opening a SweetAlert2 popup; the caller shows it.
 *
 * SPDX-License-Identifier: MIT
 */
import { DEFAULT_CONFIGS as MODERATION_DEFAULTS } from '../components/Settings/moderationDefaults';

/** Longest description the API accepts. */
export const DESCRIPTION_MAX_LENGTH = 50;

/**
 * The form's defaults, for modules the loaded client lacks.
 *
 * @type {Object}
 */
export const DEFAULT_CONFIG = Object.freeze( {
	description: '',
	apiUrl: '',
	siteUrl: '',
	config: {
		moderation: {
			enabled: false,
			provider: 'OpenAI',
			apiKey: '',
			configJson: '',
			prompt: '',
			// Plugin addition (D24): refuse a comment when the provider gives no verdict.
			failClosed: false,
			// Plugin addition (D144): moderators keep moderation from the thread while AI moderation is on.
			threadModeration: false,
		},
		toxicity: {
			enabled: false,
			provider: 'Perspective',
			thresholds: {
				toxicity: 0.8,
				severe_toxicity: 0.8,
				obscene: 0.8,
				threat: 0.8,
				insult: 0.8,
				identity_attack: 0.8,
			},
			providerDetails: {
				Perspective: { apiKey: '', url: '' },
				Detoxifi: { apiKey: '', url: '' },
			},
		},
		translation: {
			enabled: false,
			provider: 'Google Translate',
			apiKey: '',
			configJson: '',
		},
		language: { enabled: false, provider: '', apiKey: '' },
		captcha: {
			enabled: false,
			provider: 'turnstile',
			siteKey: '',
			secretKey: '',
			credentialsJson: '{}',
		},
		authWidget: { enabled: false, selector: '', position: 'inside' },
		giphy: { apiKey: '', searchUrl: '', trendingUrl: '' },
		entityConfig: {
			selector: 'article',
			entityIdAttribute: 'href',
			goTo: false,
			hrefAttribute: 'href',
			interactionPlacement: {
				position: 'after',
				relativeTo: '.article-actions',
				deterministic: false,
			},
		},
		// Plugin addition (D89): "Members can follow each other".
		followers: { enabled: true },
		// Plugin addition (D133): embeds and code highlighting.
		richContent: {
			embeds: {
				youtube: true,
				vimeo: true,
				spotify: true,
				soundcloud: true,
				tiktok: false,
			},
			codeHighlighting: true,
		},
		// Plugin addition (D146): the comments drawer everywhere, or the thread in the page on desktop, whose comments
		// list scrolls inside a box of at most `inlineMaxHeight` CSS pixels.
		thread: { display: 'drawer', inlineMaxHeight: 640 },
		// Plugin addition (D145): members' social accounts, off, every network off until checked.
		profiles: {
			socialLinks: {
				enabled: false,
				networks: {
					instagram: false,
					x: false,
					tiktok: false,
					youtube: false,
					linkedin: false,
					website: false,
					whatsapp: false,
				},
				eligibility: 'everyone',
				minLevel: 1,
				minComments: 5,
			},
		},
	},
	postConfig: {
		interaction: {
			allow_comments: true,
			allow_likes: true,
			allow_shares: true,
			allow_replies: true,
		},
		moderation: {
			enable_toxicity_filter: true,
			enable_content_moderation: false,
			moderation_prompt: '',
			banned_words: [],
		},
		limits: { comment_text: 200, reply_text: 200 },
		editing: { allow_edits: true, allow_delete: true, edit_time_limit: 5 },
		audio: {
			enable_mic_transcription: false,
			save_comment_audio: false,
			max_recording_seconds: 60,
			bitrate: 16000,
		},
		comments: { allowGif: false },
	},
} );

/**
 * The form state of a client as the API returns it: every module merged one level over the defaults, and the
 * toxicity module merged deeper, so that a legacy flat configuration gains the per-provider fields.
 *
 * @param {Object} client The client (S1, S2).
 * @return {Object} The form state.
 */
export function formOf( client ) {
	const defaults = DEFAULT_CONFIG.config.toxicity;
	const toxicity = client.config?.toxicity || {};
	return {
		cid: client.cid,
		description: client.description || '',
		apiUrl: client.apiUrl || '',
		siteUrl: client.siteUrl || '',
		config: {
			...DEFAULT_CONFIG.config,
			...client.config,
			toxicity: {
				...defaults,
				...toxicity,
				thresholds: {
					...defaults.thresholds,
					...( toxicity.thresholds || {} ),
				},
				providerDetails: {
					Perspective: {
						...defaults.providerDetails.Perspective,
						...( toxicity.providerDetails?.Perspective || {} ),
					},
					Detoxifi: {
						...defaults.providerDetails.Detoxifi,
						...( toxicity.providerDetails?.Detoxifi || {} ),
					},
				},
			},
		},
		postConfig: { ...DEFAULT_CONFIG.postConfig, ...client.postConfig },
	};
}

/**
 * Where a form shows comments (D146): `inline_desktop`, or `drawer` for anything else, as the server reads it.
 *
 * @param {Object} form The form state.
 * @return {string} `drawer` or `inline_desktop`.
 */
export function threadDisplayOf( form ) {
	return form?.config?.thread?.display === 'inline_desktop'
		? 'inline_desktop'
		: 'drawer';
}

/**
 * The bounds of "Maximum height of the comments box" (`config.thread.inlineMaxHeight`, CSS pixels), as the server
 * checks them (ThreadRules), its default and the field's step.
 *
 * @type {{min: number, max: number, fallback: number, step: number}}
 */
export const INLINE_MAX_HEIGHT = Object.freeze( {
	min: 360,
	max: 1200,
	fallback: 640,
	step: 10,
} );

/**
 * Whether a value is a height the server accepts: a whole number of pixels within INLINE_MAX_HEIGHT.
 *
 * @param {unknown} value The value.
 * @return {boolean} Whether it is valid.
 */
export function validInlineMaxHeight( value ) {
	return (
		Number.isInteger( value ) &&
		value >= INLINE_MAX_HEIGHT.min &&
		value <= INLINE_MAX_HEIGHT.max
	);
}

/**
 * A typed height brought within the bounds: rounded to whole pixels and clamped; anything that is not a number (an
 * emptied field) becomes the default.
 *
 * @param {unknown} value What the field holds.
 * @return {number} A valid height.
 */
export function clampInlineMaxHeight( value ) {
	const number =
		typeof value === 'string' ? Number.parseFloat( value ) : value;
	if ( typeof number !== 'number' || ! Number.isFinite( number ) ) {
		return INLINE_MAX_HEIGHT.fallback;
	}
	return Math.min(
		INLINE_MAX_HEIGHT.max,
		Math.max( INLINE_MAX_HEIGHT.min, Math.round( number ) )
	);
}

/**
 * The "Navigate to Entity" switch of a form (`entityConfig.goTo`). While comments show in the page on desktop (D146)
 * the page turns it on over the saved value, so a listing's comment button opens the post and its thread there: the
 * switch then shows on and locked. The saved value is never changed, and shows again when the thread goes back to
 * the drawer.
 *
 * @param {Object} form The form state.
 * @return {{checked: boolean, locked: boolean}} What the switch shows.
 */
export function entityGoToOf( form ) {
	const locked = threadDisplayOf( form ) === 'inline_desktop';
	return {
		checked: locked || form?.config?.entityConfig?.goTo === true,
		locked,
	};
}

/**
 * The body of a save (S2) for a form state.
 *
 * @param {Object} form The form state.
 * @return {Object} The client to send.
 */
export function clientOf( form ) {
	return {
		description: form.description,
		apiUrl: form.apiUrl,
		siteUrl: form.siteUrl,
		config: form.config,
		postConfig: form.postConfig,
	};
}

/**
 * A value as JSON with the keys of every object sorted, so two values with the same content compare equal whatever
 * order their keys were set in.
 *
 * @param {unknown} value The value.
 * @return {string} The JSON.
 */
export function canonicalJson( value ) {
	return JSON.stringify( value, ( _key, item ) =>
		item && typeof item === 'object' && ! Array.isArray( item )
			? Object.fromEntries(
					Object.keys( item )
						.sort()
						.map( ( key ) => [ key, item[ key ] ] )
				)
			: item
	);
}

/**
 * A form state with the model settings the Moderation section fills in when it opens: a provider without
 * `configJson` gets the provider's defaults (components/Settings/CommentsConfig.jsx), which is not a change of the
 * user's.
 *
 * @param {Object} form The form state.
 * @return {Object} The form state as the Moderation section leaves it.
 */
function withModerationDefaults( form ) {
	const moderation = form?.config?.moderation;
	const json = moderation?.configJson;
	if (
		! moderation?.provider ||
		( json && Object.keys( json ).length > 0 )
	) {
		return form;
	}
	return {
		...form,
		config: {
			...form.config,
			moderation: {
				...moderation,
				configJson:
					MODERATION_DEFAULTS[ moderation.provider ]?.configJson ||
					{},
			},
		},
	};
}

/**
 * Whether two form states hold the same settings: the Settings tab's test for unsaved changes. Key order does not
 * count, and neither do the defaults a section fills in by itself when it opens.
 *
 * @param {Object} form  The edited form state.
 * @param {Object} saved The saved one (formOf).
 * @return {boolean} Whether they are the same.
 */
export function sameSettings( form, saved ) {
	return (
		canonicalJson( withModerationDefaults( form ) ) ===
		canonicalJson( withModerationDefaults( saved ) )
	);
}

/**
 * Whether a module's switch is on (the original also accepted the string `"true"`).
 *
 * @param {unknown} flag The `enabled` value.
 * @return {boolean} Whether it is on.
 */
const isServiceEnabled = ( flag ) => flag === true || flag === 'true';

/**
 * The checks run before saving, in the original's order; only modules that are on are checked.
 *
 * @param {Object}                                    form The form state.
 * @param {(key: string, options?: Object) => string} t    The translator.
 * @return {string|null} The first problem's message, or null.
 */
export function validateConfig( form, t ) {
	if ( ! form.description || ! form.description.trim() ) {
		return t( 'client.description_required' );
	}
	if ( form.description.length > DESCRIPTION_MAX_LENGTH ) {
		return t( 'client.description_max_length_exceeded', {
			max: DESCRIPTION_MAX_LENGTH,
		} );
	}

	const modConfig = form.config?.moderation || {};
	if ( isServiceEnabled( modConfig.enabled ) ) {
		if (
			! modConfig.apiKey?.trim() &&
			modConfig.provider !== 'Confluence'
		) {
			return t( 'client.moderation_api_key_required' );
		}
		if (
			! modConfig.prompt?.trim() &&
			modConfig.provider !== 'Confluence'
		) {
			return t( 'client.moderation_prompt_required' );
		}
	}

	const toxConfig = form.config?.toxicity || {};
	if ( isServiceEnabled( toxConfig.enabled ) ) {
		const providerName = toxConfig.provider || 'Perspective';
		const details = toxConfig.providerDetails?.[ providerName ] || {};
		if ( ! details.apiKey?.trim() && ! details.url?.trim() ) {
			return t( 'client.toxicity_credentials_required' );
		}
	}

	const transConfig = form.config?.translation || {};
	if (
		isServiceEnabled( transConfig.enabled ) &&
		! transConfig.apiKey?.trim()
	) {
		return t( 'client.translation_api_key_required' );
	}

	const langConfig = form.config?.language || {};
	if (
		isServiceEnabled( langConfig.enabled ) &&
		! langConfig.apiKey?.trim()
	) {
		return t( 'client.language_api_key_required' );
	}

	const captchaConfig = form.config?.captcha || {};
	if ( isServiceEnabled( captchaConfig.enabled ) ) {
		if ( ! captchaConfig.siteKey?.trim() ) {
			return t( 'client.captcha_site_key_required' );
		}
		// Port change: classic reCAPTCHA v3 (decision D29) verifies with a secret key too.
		if ( ! captchaConfig.secretKey?.trim() ) {
			return t( 'client.captcha_secret_key_required' );
		}
	}

	// Plugin addition (D146): the comments box's height, which the server refuses out of its bounds.
	const thread = form.config?.thread || {};
	if (
		thread.inlineMaxHeight !== undefined &&
		! validInlineMaxHeight( thread.inlineMaxHeight )
	) {
		return t( 'admin.settings.thread_max_height_range', {
			min: INLINE_MAX_HEIGHT.min,
			max: INLINE_MAX_HEIGHT.max,
		} );
	}

	const widgetConfig = form.config?.authWidget || {};
	if (
		isServiceEnabled( widgetConfig.enabled ) &&
		! widgetConfig.selector?.trim()
	) {
		return t( 'client.auth_widget_selector_required' );
	}

	return null;
}

/**
 * The checks of the general post settings (the "comment defaults" form).
 *
 * @param {Object}                  postConfig The post settings.
 * @param {(key: string) => string} t          The translator.
 * @return {string|null} The problem's message, or null.
 */
export function validateGeneralConfig( postConfig, t ) {
	if (
		! postConfig?.interaction ||
		! postConfig?.moderation ||
		! postConfig?.limits ||
		! postConfig?.editing
	) {
		return t( 'client.invalid_general_config' );
	}
	const isEditTimeLimitInvalid =
		postConfig.editing?.allow_edits &&
		( postConfig.editing.edit_time_limit < 1 ||
			postConfig.editing.edit_time_limit > 1440 );
	const errors = {
		moderation_prompt:
			postConfig.moderation.enable_content_moderation &&
			! postConfig.moderation.moderation_prompt?.trim(),
		comment_text:
			postConfig.limits.comment_text < 50 ||
			postConfig.limits.comment_text > 1000,
		reply_text:
			postConfig.limits.reply_text < 50 ||
			postConfig.limits.reply_text > 1000,
		edit_time_limit: isEditTimeLimitInvalid,
		// Settings → Audio (plan specs/audio-comments.md §2.2): a whole number of seconds, 1 to 300.
		max_recording_seconds:
			postConfig.audio?.save_comment_audio === true &&
			! (
				Number.isInteger( postConfig.audio.max_recording_seconds ) &&
				postConfig.audio.max_recording_seconds >= 1 &&
				postConfig.audio.max_recording_seconds <= 300
			),
	};
	return Object.values( errors ).some( Boolean )
		? t( 'client.validation_errors' )
		: null;
}

/**
 * The message of a failed save.
 *
 * @param {unknown} err What the API module threw: the server's message, or an error.
 * @return {string|null} The message.
 */
export const extractServerError = ( err ) =>
	typeof err === 'string' ? err : ( err?.message ?? null );

/**
 * The fields a server message names, as `{ module: { field: message } }`: the validators' messages start with
 * `<module>.<field>` (`giphy.searchUrl must be a valid HTTP/HTTPS URL`).
 *
 * @param {string} errMsg The message.
 * @return {Object<string, Object<string, string>>} The field errors.
 */
export function parseFieldErrors( errMsg ) {
	if ( ! errMsg || typeof errMsg !== 'string' ) {
		return {};
	}
	const errors = {};
	const re = /\b([a-z]\w+)\.([a-zA-Z]\w*)([^,]*)/g;
	let m;
	while ( ( m = re.exec( errMsg ) ) !== null ) {
		const mod = m[ 1 ];
		const field = m[ 2 ];
		const msg = `${ m[ 1 ] }.${ m[ 2 ] }${ m[ 3 ] }`.trim();
		if ( ! errors[ mod ] ) {
			errors[ mod ] = {};
		}
		errors[ mod ][ field ] = msg;
	}
	return errors;
}
