/**
 * The post form's data rules, without React: the form state a post or the comment defaults make, how a field change
 * builds the next state, the checks run before saving and what the comment defaults save. Ported from
 * quelora-dashboard (src/hooks/usePostForm.js: `getDefaultFormData`, `isValidUrl`, `handleChange`, `validateForm`;
 * src/components/Post/PostForm.jsx: the general-mode result; src/hooks/useClient.js: `handleSaveGeneralConfig`).
 *
 * Port changes:
 * - No Live mode: its defaults and checks are gone (Live is an enterprise feature). The schedule block is gone too,
 *   so the form adds no `publish_schedule` default (WordPress owns publication).
 * - The loaded post's `visibility`, `comment_status`, `category`, `tags`, `language` and every other stored key now
 *   reach the form; the original kept only the five nested sections and reset the rest (specs/admin-api.md D5).
 * - A field change copies each object on its path; the original changed the previous state's `config` in place (C8).
 * - Fields WordPress owns (entity, title, description, link) are not checked in the editor variant, which hides them.
 * - The comment defaults are merged over the saved post settings; the original replaced them and lost
 *   `comments.allowGif` (C9).
 * - The comment defaults also edit `language` (auto-translation, decision D83); the original edited it per post only.
 * - The editor variant saves only the post's settings, and starts from the settings it was given when the post has
 *   no Quelora post yet (a draft).
 *
 * SPDX-License-Identifier: MIT
 */

/** Interaction switches a new form starts with. */
const INTERACTION = Object.freeze( {
	allow_comments: true,
	allow_likes: true,
	allow_shares: true,
	allow_replies: true,
	allow_bookmarks: true,
	allow_quotes: true,
} );

/** Moderation settings a new form starts with. */
const MODERATION = Object.freeze( {
	enable_toxicity_filter: true,
	enable_content_moderation: false,
	moderation_prompt: '',
	banned_words: [],
} );

/** Limits a new form starts with. */
const LIMITS = Object.freeze( {
	post_text: 1000,
	comment_text: 200,
	reply_text: 200,
} );

/** Editing rules a new form starts with. */
const EDITING = Object.freeze( {
	allow_edits: true,
	allow_delete: true,
	edit_time_limit: 5,
} );

/** Audio settings a new form starts with (the post's Audio tab; plan specs/audio-comments.md §2.3). */
const AUDIO = Object.freeze( {
	enable_mic_transcription: false,
	save_comment_audio: false,
	max_recording_seconds: 60,
	bitrate: 16000,
} );

/**
 * Sections the comment defaults edit (`postConfig.<section>`). Not `audio`: Settings → Audio owns the site's audio
 * block (plan specs/audio-comments.md §2.2), as the GIF section owns `comments.allowGif`.
 */
export const GENERAL_SECTIONS = Object.freeze( [
	'interaction',
	'moderation',
	'limits',
	'editing',
	'language',
] );

/** Ranges the form accepts. */
export const RANGES = Object.freeze( {
	text: { min: 50, max: 1000 },
	editTimeLimit: { min: 1, max: 1440 },
	recordingSeconds: { min: 1, max: 300 },
	title: { min: 10, max: 150 },
	link: { max: 300 },
} );

/**
 * The form state for a post (or for the comment defaults): the defaults with `initialData` over them, each nested
 * section merged on its own so a partial section keeps the other keys.
 *
 * @param {Object} [initialData] The post as loaded, or `{ config: postConfig }` for the comment defaults.
 * @return {Object} The form state.
 */
export function getDefaultFormData( initialData = {} ) {
	const config = initialData.config || {};
	return {
		entity: '',
		title: '',
		description: '',
		link: '',
		...initialData,
		config: {
			...config,
			visibility: config.visibility || 'public',
			comment_status: config.comment_status || 'open',
			category: config.category ?? 'General',
			tags: Array.isArray( config.tags ) ? config.tags : [],
			language: {
				post_language: 'en',
				auto_translate: false,
				...( config.language || {} ),
			},
			interaction: { ...INTERACTION, ...( config.interaction || {} ) },
			moderation: { ...MODERATION, ...( config.moderation || {} ) },
			limits: { ...LIMITS, ...( config.limits || {} ) },
			editing: { ...EDITING, ...( config.editing || {} ) },
			audio: { ...AUDIO, ...( config.audio || {} ) },
		},
	};
}

/**
 * The state after a field change. `name` is a field (`title`) or a dotted configuration path
 * (`config.interaction.allow_likes`); every object on the path is copied, so the previous state is left as it was.
 *
 * @param {Object}  previous         The current state.
 * @param {Object}  target           The change (an event's target).
 * @param {string}  target.name      The field or path.
 * @param {unknown} target.value     The new value.
 * @param {string}  [target.type]    `checkbox` for a checkbox.
 * @param {boolean} [target.checked] A checkbox's state.
 * @return {Object} The next state.
 */
export function changeFormData( previous, { name, value, type, checked } ) {
	const next = type === 'checkbox' ? checked : value;
	if ( ! name.startsWith( 'config.' ) ) {
		return { ...previous, [ name ]: next };
	}
	const parts = name.split( '.' ).slice( 1 );
	const config = { ...previous.config };
	let current = config;
	for ( const part of parts.slice( 0, -1 ) ) {
		current[ part ] = { ...current[ part ] };
		current = current[ part ];
	}
	current[ parts[ parts.length - 1 ] ] = next;
	return { ...previous, config };
}

/**
 * Whether a link is an absolute URL, or empty.
 *
 * @param {string|null|undefined} url The link.
 * @return {boolean} Whether it is accepted.
 */
export function isValidUrl( url = '' ) {
	try {
		new URL( url );
		return true;
	} catch {
		return url === '' || url === undefined || url === null;
	}
}

/**
 * Whether a number lies outside a range.
 *
 * @param {number|string}              value The value (an emptied number field is `''`).
 * @param {{min: number, max: number}} range The range.
 * @return {boolean} Whether it is outside.
 */
const outside = ( value, { min, max } ) =>
	value === '' || value === null || value < min || value > max;

/**
 * The form's problems, keyed by field (the last part of its name), in the original's order.
 *
 * @param {Object}                  formData                  The form state.
 * @param {Object}                  options
 * @param {string}                  [options.mode]            `create` or `edit`.
 * @param {boolean}                 [options.isGeneralConfig] Whether the form edits the comment defaults.
 * @param {string}                  [options.variant]         `admin` or `editor` (WordPress owns the post fields).
 * @param {(key: string) => string} t                         The translator.
 * @return {Object<string, string>} The problems; empty when the form is valid.
 */
export function validatePostForm(
	formData,
	{ mode = 'create', isGeneralConfig = false, variant = 'admin' },
	t
) {
	const { limits, editing, moderation, audio } = formData.config;
	const errors = {};

	if ( outside( limits.comment_text, RANGES.text ) ) {
		errors.comment_text = t( 'postForm.invalidCommentTextLimit' );
	}
	if ( outside( limits.reply_text, RANGES.text ) ) {
		errors.reply_text = t( 'postForm.invalidReplyTextLimit' );
	}
	if (
		editing.allow_edits &&
		outside( editing.edit_time_limit, RANGES.editTimeLimit )
	) {
		errors.edit_time_limit = t( 'postForm.invalidEditTimeLimit' );
	}
	if (
		moderation.enable_content_moderation &&
		! moderation.moderation_prompt?.trim()
	) {
		errors.moderation_prompt = t( 'postForm.moderationPromptRequired' );
	}
	if ( outside( audio.max_recording_seconds, RANGES.recordingSeconds ) ) {
		errors.max_recording_seconds = t( 'postForm.invalidRecordingSeconds' );
	}

	if ( isGeneralConfig || variant === 'editor' ) {
		return errors;
	}

	if ( mode === 'create' && ! formData.entity?.trim() ) {
		errors.entity = t( 'postForm.requiredField' );
	}
	const title = formData.title || '';
	if (
		! title.trim() ||
		title.length < RANGES.title.min ||
		title.length > RANGES.title.max
	) {
		errors.title = t( 'postForm.requiredField' );
	}
	const description = formData.description || '';
	if ( ! description.trim() || description.length > limits.post_text ) {
		errors.description = t( 'postForm.requiredField' );
	}
	if (
		formData.link &&
		( ! isValidUrl( formData.link ) ||
			formData.link.length > RANGES.link.max )
	) {
		errors.link = t( 'postForm.invalidLink' );
	}
	return errors;
}

/**
 * What the comment defaults form saves: the sections it edits.
 *
 * @param {Object} formData The form state.
 * @return {Object} `{ interaction, moderation, limits, editing, language }`.
 */
export function generalConfigOf( formData ) {
	return Object.fromEntries(
		GENERAL_SECTIONS.map( ( section ) => [
			section,
			formData.config[ section ],
		] )
	);
}

/**
 * The site's post settings after a comment defaults save: the saved sections over the current settings, so sections
 * the form does not edit (`comments.allowGif`, set on the GIF tab) are kept (C9).
 *
 * @param {Object|undefined} postConfig The current post settings.
 * @param {Object}           result     What the form saves (generalConfigOf).
 * @return {Object} The post settings to save.
 */
export function mergeGeneralConfig( postConfig, result ) {
	return { ...( postConfig || {} ), ...result };
}

/**
 * What P3 receives for the form. The admin variant sends the post's fields with its settings; the editor variant
 * (the post editors, §4.7) sends only the entity and the settings, so the fields WordPress owns are never written
 * from a form that does not show them.
 *
 * @param {Object} formData  The form state.
 * @param {string} [variant] `admin` or `editor`.
 * @return {Object} The request body, without the cid (the API module adds it).
 */
export function upsertBodyOf( formData, variant = 'admin' ) {
	if ( variant === 'editor' ) {
		return { entity: formData.entity, config: formData.config };
	}
	return { ...formData, entity: formData.entity };
}

/**
 * Whether a failed load of the post (P2) means that the post has no Quelora post yet and the form starts from the
 * settings it was given: a draft opened in the post editor answers 404 until its settings are first saved, which
 * creates its Quelora post (P3).
 *
 * @param {Object} error     The request's error.
 * @param {string} [variant] `admin` or `editor`.
 * @param {Object} [initial] The form's initial data.
 * @return {boolean} Whether the form keeps its initial data without an error.
 */
export function startsFromInitialData( error, variant = 'admin', initial ) {
	return (
		variant === 'editor' &&
		error?.response?.status === 404 &&
		Boolean( initial?.config )
	);
}

/**
 * Whether the form loads the post (P2) before showing it: when it edits a post, unless the post editor said that the
 * post has no Quelora post yet (`initialData.stored === false`, a draft), which P2 would answer with a 404.
 *
 * @param {Object}  [initialData]     The form's initial data.
 * @param {string}  [mode]            `create` or `edit`.
 * @param {boolean} [isGeneralConfig] Whether the form edits the comment defaults.
 * @return {boolean} Whether it loads the post.
 */
export function loadsPost(
	initialData = {},
	mode = 'create',
	isGeneralConfig = false
) {
	return (
		mode === 'edit' &&
		! isGeneralConfig &&
		Boolean( initialData?.entity ) &&
		initialData?.stored !== false
	);
}
