/**
 * What the Gamification tab shows and sends, without React, so the unit tests read it: its sections and the route
 * of each, and for the rules, levels, quests and members the form values of a stored document, their checks (with
 * the limits of the admin API, specs/gamification.md §6.4–§6.8) and the request bodies. Form values are the fields'
 * text; numbers are parsed when checked.
 *
 * SPDX-License-Identifier: MIT
 */

/** The tab's slug (src/Admin/App/AdminTabs.php). */
export const TAB = 'gamification';

/** The sections, in the navigation's groups. `key` is the `section` URL parameter. */
export const SECTION_GROUPS = [
	{
		key: 'economy',
		labelKey: 'gamification.group_economy',
		sections: [
			{ key: 'overview', labelKey: 'gamification.overview.title' },
			{ key: 'members', labelKey: 'gamification.members.title' },
			{ key: 'currency', labelKey: 'gamification.currency.title' },
		],
	},
	{
		key: 'earning',
		labelKey: 'gamification.group_earning',
		sections: [
			{ key: 'rules', labelKey: 'gamification.rules.title' },
			{ key: 'levels', labelKey: 'gamification.levels.title' },
			{ key: 'quests', labelKey: 'gamification.quests.title' },
		],
	},
	{
		key: 'spending',
		labelKey: 'gamification.group_spending',
		sections: [
			{ key: 'shop', labelKey: 'gamification.shop.title' },
			{ key: 'packs', labelKey: 'gamification.packs.title' },
		],
	},
];

/** Every section, in order. */
export const SECTIONS = SECTION_GROUPS.flatMap( ( group ) => group.sections );

/**
 * The section a `section` parameter names; the first one for anything else.
 *
 * @param {string|undefined} key The parameter.
 * @return {{key: string, labelKey: string}} The section.
 */
export function sectionOf( key ) {
	return SECTIONS.find( ( entry ) => entry.key === key ) || SECTIONS[ 0 ];
}

/**
 * The route of a section, or of one of its items (`level`, `quest`, `member`).
 *
 * @param {string} section The section.
 * @param {Object} [extra] More parameters.
 * @return {Object} The route's parameters.
 */
export function routeOf( section, extra = {} ) {
	return { tab: TAB, section, ...extra };
}

/** Upper bounds of the admin API (§6.4–§6.8, §6.11). */
export const LIMITS = Object.freeze( {
	reward: 1_000_000,
	dailyLimit: 10_000,
	minPoints: 1_000_000_000_000,
	order: 1_000_000,
	target: 10_000,
	adjustment: 1_000_000_000,
	levelName: 64,
	levelDescription: 500,
	questTitle: 100,
	questDescription: 500,
	adjustmentDescription: 191,
	reason: 150,
	currencyName: 32,
	currencySymbol: 8,
	itemName: 191,
	itemDescription: 1000,
	itemIcon: 16,
	price: 1_000_000_000,
	lengthBonus: 5000,
} );

/** The action types quests count (§3.7): the supported rule types but the streak bonus, and bookmarks. */
export const QUEST_ACTION_TYPES = [
	'COMMENT_CREATED',
	'REPLY_CREATED',
	'LIKE_RECEIVED',
	'LIKE_GIVEN',
	'POST_SHARED',
	'USER_MENTIONED',
	'POST_BOOKMARKED',
];

/** Quest frequencies (§4.7). */
export const FREQUENCIES = [ 'DAILY', 'WEEKLY', 'ONETIME', 'INFINITE' ];

/** A quest icon: a Material Symbols name (§3.7). */
export const ICON_PATTERN = /^[a-z0-9_]{1,40}$/;

/** The economy's ranges, in days. */
export const RANGES = [ 7, 30, 90, 365 ];

/**
 * An integer typed in a field, or null when the text is not one within the bounds.
 *
 * @param {string|number} text The field's text.
 * @param {number}        min  Lowest value.
 * @param {number}        max  Highest value.
 * @return {number|null} The integer.
 */
export function parseInteger( text, min, max ) {
	const value = String( text ?? '' ).trim();
	if ( ! /^[-+]?\d+$/.test( value ) ) {
		return null;
	}
	const number = Number( value );
	return Number.isSafeInteger( number ) && number >= min && number <= max
		? number
		: null;
}

/**
 * Whether two form values are the same.
 *
 * @param {Object} a A form.
 * @param {Object} b Another.
 * @return {boolean} Whether they are.
 */
export function sameForm( a, b ) {
	return JSON.stringify( a ) === JSON.stringify( b );
}

/* Currency (§6.2). */

/**
 * The currency form of a config document.
 *
 * @param {Object} config The config document.
 * @return {{name: string, singularName: string, symbol: string}} The form.
 */
export function currencyForm( config ) {
	const currency = config?.currency || {};
	return {
		name: String( currency.name ?? '' ),
		singularName: String( currency.singularName ?? '' ),
		symbol: String( currency.symbol ?? '' ),
	};
}

/**
 * The currency form's errors: a translation key per field in error.
 *
 * @param {Object} form The form.
 * @return {Object<string, string>} The errors.
 */
export function currencyErrors( form ) {
	const errors = {};
	for ( const [ field, max ] of [
		[ 'name', LIMITS.currencyName ],
		[ 'singularName', LIMITS.currencyName ],
		[ 'symbol', LIMITS.currencySymbol ],
	] ) {
		const value = form[ field ].trim();
		if ( value === '' ) {
			errors[ field ] = 'gamification.errors.required';
		} else if ( value.length > max ) {
			errors[ field ] = 'gamification.errors.too_long';
		}
	}
	return errors;
}

/* Translations (§3.13, task 7.10). */

/** The widget's languages, the ones a text can be translated into (InterfaceLanguage::SHIPPED). */
export const TRANSLATION_LANGUAGES = [
	'ar',
	'de',
	'en',
	'es',
	'fr',
	'he',
	'hi',
	'it',
	'ja',
	'pt',
	'ru',
	'zh',
];

/** The translatable fields of each kind, with the longest text each holds (the base field's limit). */
export const TRANSLATION_FIELDS = Object.freeze( {
	level: { name: LIMITS.levelName, description: LIMITS.levelDescription },
	quest: { title: LIMITS.questTitle, description: LIMITS.questDescription },
	item: { name: LIMITS.itemName, description: LIMITS.itemDescription },
	currency: { name: LIMITS.currencyName, singularName: LIMITS.currencyName },
} );

/**
 * The translations form of a stored document's `translations`: every language, every field of the kind, as text
 * ('' where there is none).
 *
 * @param {string}      kind   `level`, `quest`, `item` or `currency`.
 * @param {Object|null} stored The stored translations.
 * @return {Object<string, Object<string, string>>} The form.
 */
export function translationsForm( kind, stored ) {
	const form = {};
	for ( const language of TRANSLATION_LANGUAGES ) {
		const texts =
			stored && typeof stored[ language ] === 'object'
				? stored[ language ] || {}
				: {};
		form[ language ] = {};
		for ( const field of Object.keys( TRANSLATION_FIELDS[ kind ] ) ) {
			form[ language ][ field ] =
				typeof texts[ field ] === 'string' ? texts[ field ] : '';
		}
	}
	return form;
}

/**
 * The translations form's errors: `{language: {field: key}}` for the texts longer than their field.
 *
 * @param {string} kind The kind.
 * @param {Object} form The translations form.
 * @return {Object<string, Object<string, string>>} The errors.
 */
export function translationsErrors( kind, form ) {
	const errors = {};
	for ( const language of TRANSLATION_LANGUAGES ) {
		for ( const [ field, max ] of Object.entries(
			TRANSLATION_FIELDS[ kind ]
		) ) {
			if ( ( form[ language ]?.[ field ] || '' ).trim().length > max ) {
				errors[ language ] = {
					...( errors[ language ] || {} ),
					[ field ]: 'gamification.errors.too_long',
				};
			}
		}
	}
	return errors;
}

/**
 * The `translations` of a body: the texts typed, trimmed; empty ones and languages left out. The route replaces
 * the stored translations with it, so a text emptied in the form is removed.
 *
 * @param {string} kind The kind.
 * @param {Object} form The translations form.
 * @return {Object<string, Object<string, string>>} The translations.
 */
export function translationsBody( kind, form ) {
	const body = {};
	for ( const language of TRANSLATION_LANGUAGES ) {
		for ( const field of Object.keys( TRANSLATION_FIELDS[ kind ] ) ) {
			const text = ( form[ language ]?.[ field ] || '' ).trim();
			if ( text !== '' ) {
				body[ language ] = {
					...( body[ language ] || {} ),
					[ field ]: text,
				};
			}
		}
	}
	return body;
}

/**
 * How much of a language is translated: `none`, `partial` or `complete`, counting the fields whose base text is
 * not empty.
 *
 * @param {string}                 kind  The kind.
 * @param {Object<string, string>} texts The language's texts in the form.
 * @param {Object<string, string>} base  The base texts by field.
 * @return {'none'|'partial'|'complete'} The state.
 */
export function translationState( kind, texts, base ) {
	const fields = Object.keys( TRANSLATION_FIELDS[ kind ] ).filter(
		( field ) => ( base[ field ] || '' ).trim() !== ''
	);
	const done = fields.filter(
		( field ) => ( texts?.[ field ] || '' ).trim() !== ''
	);
	if ( done.length === 0 ) {
		return 'none';
	}
	return done.length === fields.length ? 'complete' : 'partial';
}

/**
 * What "Translate automatically" asks for: per language but the base texts' own, the base texts of the fields that
 * have a base text and no translation yet. Languages with nothing to fill are left out.
 *
 * @param {string}                 kind The kind.
 * @param {Object}                 form The translations form.
 * @param {Object<string, string>} base The base texts by field.
 * @param {string}                 skip The base texts' language (the site's).
 * @return {Array<{language: string, texts: Object<string, string>}>} The requests, in the languages' order.
 */
export function untranslated( kind, form, base, skip ) {
	const requests = [];
	for ( const language of TRANSLATION_LANGUAGES ) {
		if ( language === skip ) {
			continue;
		}
		const texts = {};
		for ( const field of Object.keys( TRANSLATION_FIELDS[ kind ] ) ) {
			const text = ( base[ field ] || '' ).trim();
			if (
				text !== '' &&
				( form[ language ]?.[ field ] || '' ).trim() === ''
			) {
				texts[ field ] = text;
			}
		}
		if ( Object.keys( texts ).length ) {
			requests.push( { language, texts } );
		}
	}
	return requests;
}

/**
 * The translations form with a language's answered texts put in the fields that are still empty: what the
 * administrator typed meanwhile is kept.
 *
 * @param {Object}                 form     The translations form.
 * @param {string}                 language The language.
 * @param {Object<string, string>} texts    The answered texts by field.
 * @return {Object} The new form.
 */
export function fillTranslations( form, language, texts ) {
	const current = { ...( form[ language ] || {} ) };
	for ( const [ field, text ] of Object.entries( texts || {} ) ) {
		if (
			field in current &&
			typeof text === 'string' &&
			current[ field ].trim() === ''
		) {
			current[ field ] = text;
		}
	}
	return { ...form, [ language ]: current };
}

/* Rules (§6.4). */

/**
 * The rules split in those a site can earn with and the others, each in the API's order.
 *
 * @param {Array<Object>} rules The rules.
 * @return {{supported: Array<Object>, unsupported: Array<Object>}} The rules.
 */
export function splitRules( rules ) {
	return {
		supported: rules.filter( ( rule ) => rule.supported ),
		unsupported: rules.filter( ( rule ) => ! rule.supported ),
	};
}

/**
 * The editable values of the rules, by action type.
 *
 * @param {Array<Object>} rules The rules.
 * @return {Object<string, {xpReward: string, coinReward: string, dailyLimit: string, active: boolean}>} The form.
 */
export function rulesForm( rules ) {
	const form = {};
	for ( const rule of rules ) {
		if ( rule.supported ) {
			form[ rule.actionType ] = {
				xpReward: String( rule.xpReward ?? 0 ),
				coinReward: String( rule.coinReward ?? 0 ),
				dailyLimit: String( rule.dailyLimit ?? 0 ),
				active: Boolean( rule.active ),
			};
		}
	}
	return form;
}

/**
 * The rules form's errors: `{actionType: {field: key}}` for the fields in error.
 *
 * @param {Object} form The form.
 * @return {Object<string, Object<string, string>>} The errors.
 */
export function rulesErrors( form ) {
	const errors = {};
	for ( const [ type, values ] of Object.entries( form ) ) {
		const fields = {};
		for ( const [ field, max ] of [
			[ 'xpReward', LIMITS.reward ],
			[ 'coinReward', LIMITS.reward ],
			[ 'dailyLimit', LIMITS.dailyLimit ],
		] ) {
			if ( parseInteger( values[ field ], 0, max ) === null ) {
				fields[ field ] = 'gamification.errors.whole_number';
			}
		}
		if ( Object.keys( fields ).length ) {
			errors[ type ] = fields;
		}
	}
	return errors;
}

/**
 * The bodies of the rules the form changed, in the rules' order.
 *
 * @param {Object} saved The saved form.
 * @param {Object} form  The form.
 * @return {Array<Object>} One `PUT /gamification/rules` body per changed rule.
 */
export function changedRules( saved, form ) {
	return Object.keys( form )
		.filter( ( type ) => ! sameForm( saved[ type ], form[ type ] ) )
		.map( ( type ) => ( {
			actionType: type,
			xpReward: Number( form[ type ].xpReward ),
			coinReward: Number( form[ type ].coinReward ),
			dailyLimit: Number( form[ type ].dailyLimit ),
			active: form[ type ].active,
		} ) );
}

/* Levels (§6.5). */

/**
 * The form of a level; a new level's starts above the highest threshold.
 *
 * @param {Object|null}   level  The level; null for a new one.
 * @param {Array<Object>} levels Every level.
 * @return {{name: string, minPoints: string, description: string, order: string, avatarFrameUrl: string}} The form.
 */
export function levelForm( level, levels = [] ) {
	if ( ! level ) {
		const highest = levels.reduce(
			( max, item ) => Math.max( max, Number( item.minPoints ) || 0 ),
			-1
		);
		return {
			name: '',
			minPoints: String( highest < 0 ? 0 : highest + 1000 ),
			description: '',
			order: '',
			avatarFrameUrl: '',
		};
	}
	return {
		name: String( level.name ?? '' ),
		minPoints: String( level.minPoints ?? 0 ),
		description: String( level.description ?? '' ),
		order: String( level.order ?? '' ),
		avatarFrameUrl: String( level.avatarFrameUrl ?? '' ),
	};
}

/**
 * The level form's errors.
 *
 * @param {Object}        form   The form.
 * @param {Array<Object>} levels Every level.
 * @param {string|null}   id     The level's `_id`; null for a new one.
 * @return {Object<string, string>} A translation key per field in error.
 */
export function levelErrors( form, levels, id ) {
	const errors = {};
	const name = form.name.trim();
	if ( name === '' ) {
		errors.name = 'gamification.errors.required';
	} else if ( name.length > LIMITS.levelName ) {
		errors.name = 'gamification.errors.too_long';
	}
	const points = parseInteger( form.minPoints, 0, LIMITS.minPoints );
	if ( points === null ) {
		errors.minPoints = 'gamification.errors.whole_number';
	} else if (
		levels.some(
			( level ) =>
				level._id !== id && Number( level.minPoints ) === points
		)
	) {
		errors.minPoints = 'gamification.levels.same_threshold';
	}
	if ( form.description.length > LIMITS.levelDescription ) {
		errors.description = 'gamification.errors.too_long';
	}
	if (
		form.order.trim() !== '' &&
		parseInteger( form.order, -LIMITS.order, LIMITS.order ) === null
	) {
		errors.order = 'gamification.errors.whole_number';
	}
	return errors;
}

/**
 * The `POST /gamification/levels` body of a level form. The perks are left as stored; the frame image is sent as
 * the form has it (null removes it).
 *
 * @param {Object}      form The form.
 * @param {string|null} id   The level's `_id`; null for a new one.
 * @return {Object} The body.
 */
export function levelBody( form, id ) {
	return {
		...( id ? { _id: id } : {} ),
		name: form.name.trim(),
		minPoints: Number( form.minPoints.trim() ),
		description: form.description.trim(),
		avatarFrameUrl: form.avatarFrameUrl || null,
		...( form.order.trim() !== '' ? { order: Number( form.order ) } : {} ),
	};
}

/* Quests (§6.6). */

/**
 * The form of a quest.
 *
 * @param {Object|null} quest The quest; null for a new one.
 * @return {Object} The form: `title`, `description`, `icon`, `frequency`, `active`, `actionType`, `targetCount`,
 *                  `xp`, `coins`, `startDate`, `endDate` (ISO text or ''), `order`.
 */
export function questForm( quest ) {
	if ( ! quest ) {
		return {
			title: '',
			description: '',
			icon: 'star',
			frequency: 'DAILY',
			active: true,
			actionType: 'COMMENT_CREATED',
			targetCount: '1',
			xp: '0',
			coins: '0',
			startDate: '',
			endDate: '',
			order: '',
		};
	}
	return {
		title: String( quest.title ?? '' ),
		description: String( quest.description ?? '' ),
		icon: String( quest.icon ?? 'star' ),
		frequency: String( quest.frequency ?? 'DAILY' ),
		active: Boolean( quest.active ),
		actionType: String( quest.criteria?.actionType ?? '' ),
		targetCount: String( quest.criteria?.targetCount ?? 1 ),
		xp: String( quest.rewards?.xp ?? 0 ),
		coins: String( quest.rewards?.coins ?? 0 ),
		startDate: String( quest.startDate ?? '' ),
		endDate: String( quest.endDate ?? '' ),
		order: String( quest.order ?? '' ),
	};
}

/**
 * The quest form's errors.
 *
 * @param {Object} form The form.
 * @return {Object<string, string>} A translation key per field in error.
 */
export function questErrors( form ) {
	const errors = {};
	const title = form.title.trim();
	if ( title === '' ) {
		errors.title = 'gamification.errors.required';
	} else if ( title.length > LIMITS.questTitle ) {
		errors.title = 'gamification.errors.too_long';
	}
	if ( form.description.length > LIMITS.questDescription ) {
		errors.description = 'gamification.errors.too_long';
	}
	if ( ! ICON_PATTERN.test( form.icon.trim() ) ) {
		errors.icon = 'gamification.quests.icon_invalid';
	}
	if ( ! QUEST_ACTION_TYPES.includes( form.actionType ) ) {
		errors.actionType = 'gamification.errors.required';
	}
	if ( parseInteger( form.targetCount, 1, LIMITS.target ) === null ) {
		errors.targetCount = 'gamification.errors.whole_number';
	}
	for ( const field of [ 'xp', 'coins' ] ) {
		if ( parseInteger( form[ field ], 0, LIMITS.reward ) === null ) {
			errors[ field ] = 'gamification.errors.whole_number';
		}
	}
	for ( const field of [ 'startDate', 'endDate' ] ) {
		if ( form[ field ] && Number.isNaN( Date.parse( form[ field ] ) ) ) {
			errors[ field ] = 'gamification.quests.date_invalid';
		}
	}
	if (
		! errors.startDate &&
		! errors.endDate &&
		form.startDate &&
		form.endDate &&
		Date.parse( form.startDate ) >= Date.parse( form.endDate )
	) {
		errors.endDate = 'gamification.quests.end_before_start';
	}
	if (
		form.order.trim() !== '' &&
		parseInteger( form.order, -LIMITS.order, LIMITS.order ) === null
	) {
		errors.order = 'gamification.errors.whole_number';
	}
	return errors;
}

/**
 * The body of a quest form. `criteria` and `rewards` are sent whole (the route replaces them), so what the screen
 * does not show of the stored quest (the metadata filter, reputation and quality check) is sent back as stored.
 *
 * @param {Object}      form   The form.
 * @param {Object|null} stored The stored quest; null for a new one.
 * @return {Object} The `POST` or `PUT /gamification/quests` body.
 */
export function questBody( form, stored ) {
	return {
		title: form.title.trim(),
		description: form.description.trim(),
		icon: form.icon.trim(),
		frequency: form.frequency,
		active: form.active,
		startDate: form.startDate || null,
		endDate: form.endDate || null,
		criteria: {
			...( stored?.criteria || {} ),
			actionType: form.actionType,
			targetCount: Number( form.targetCount ),
		},
		rewards: {
			...( stored?.rewards || {} ),
			xp: Number( form.xp ),
			coins: Number( form.coins ),
		},
		...( form.order.trim() !== '' ? { order: Number( form.order ) } : {} ),
	};
}

/* Shop (§6.11, §6.12, §9). */

/** The effects an item can have, as the select lists them: the ones that act on something locally (§9). */
export const ITEM_EFFECTS = [
	'PROFILE_FRAME',
	'NICKNAME_COLOR',
	'CHAR_LIMIT_INCREASE',
	'UNLOCK_MEDIA_GIF',
	'STREAK_FREEZE',
];

/** The type each effect needs (§6.11): what members wear or keep is permanent, a freeze is used up. */
export const ITEM_TYPES = Object.freeze( {
	PROFILE_FRAME: 'PERMANENT',
	NICKNAME_COLOR: 'PERMANENT',
	CHAR_LIMIT_INCREASE: 'PERMANENT',
	UNLOCK_MEDIA_GIF: 'PERMANENT',
	STREAK_FREEZE: 'CONSUMABLE',
} );

/** Item categories (§3.9). */
export const ITEM_CATEGORIES = [ 'COSMETIC', 'UTILITY', 'SOCIAL' ];

/** Frame shapes (§9.1). */
export const FRAME_SHAPES = [ 'CIRCULAR', 'SQUARED' ];

/** A name color (§9.3). */
export const COLOR_PATTERN = /^#[0-9A-Fa-f]{6}$/;

/** The image types the upload route accepts, for the file picker (§6.12; the server decides by content). */
export const IMAGE_TYPES = 'image/png,image/gif,image/webp,image/jpeg';

/**
 * Whether the plugin acts on an effect; items of the others (`POST_BOOST`, `GHOST_MODE`) are kept, never sold.
 *
 * @param {string} effect The effect.
 * @return {boolean} Whether it is supported.
 */
export function isSupportedEffect( effect ) {
	return ITEM_EFFECTS.includes( effect );
}

/**
 * The address of a stored image: a path of the asset folder (`/gamification/<file>`) joined to the folder's URL; an
 * absolute `http(s)` address as it is; anything else none.
 *
 * @param {string|null|undefined} path The stored path.
 * @param {string}                base The asset folder's URL, without a trailing slash.
 * @return {string} The address, or ''.
 */
export function assetUrl( path, base ) {
	const value = String( path ?? '' );
	if ( /^\/gamification\/[\w-]+\.[a-z0-9]+$/i.test( value ) ) {
		return `${ String( base ?? '' ).replace( /\/+$/, '' ) }${ value }`;
	}
	return /^https?:\/\//i.test( value ) ? value : '';
}

/**
 * The form of a shop item; a new item is a round frame.
 *
 * @param {Object|null} item The item; null for a new one.
 * @return {Object} The form: `name`, `description`, `icon`, `priceCoins`, `effectType`, `category`, `active`,
 *                  `order`, and the metadata fields `assetUrl`, `thumbnailUrl`, `shape`, `value`, `color`.
 */
export function itemForm( item ) {
	const metadata = item?.metadata || {};
	if ( ! item ) {
		return {
			name: '',
			description: '',
			icon: '',
			priceCoins: '10',
			effectType: 'PROFILE_FRAME',
			category: 'COSMETIC',
			active: true,
			order: '',
			assetUrl: '',
			thumbnailUrl: '',
			shape: 'CIRCULAR',
			value: '100',
			color: '#2271B1',
		};
	}
	const effect = String( item.effectType ?? '' );
	return {
		name: String( item.name ?? '' ),
		description: String( item.description ?? '' ),
		icon: String( item.icon ?? '' ),
		priceCoins: String( item.priceCoins ?? 0 ),
		effectType: effect,
		category: String( item.category ?? 'UTILITY' ),
		active: Boolean( item.active ),
		order: String( item.order ?? '' ),
		assetUrl: String( metadata.assetUrl ?? '' ),
		thumbnailUrl: String( metadata.thumbnailUrl ?? '' ),
		shape: metadata.shape === 'SQUARED' ? 'SQUARED' : 'CIRCULAR',
		value:
			effect === 'CHAR_LIMIT_INCREASE'
				? String( metadata.value ?? '' )
				: '100',
		color:
			effect === 'NICKNAME_COLOR'
				? String( metadata.value ?? '' )
				: '#2271B1',
	};
}

/**
 * The item form's errors, as the route checks the fields (§6.11).
 *
 * @param {Object} form The form.
 * @return {Object<string, string>} A translation key per field in error.
 */
export function itemErrors( form ) {
	const errors = {};
	const name = form.name.trim();
	if ( name === '' ) {
		errors.name = 'gamification.errors.required';
	} else if ( name.length > LIMITS.itemName ) {
		errors.name = 'gamification.errors.too_long';
	}
	if ( form.description.trim().length > LIMITS.itemDescription ) {
		errors.description = 'gamification.errors.too_long';
	}
	if ( form.icon.trim().length > LIMITS.itemIcon ) {
		errors.icon = 'gamification.errors.too_long';
	}
	if ( parseInteger( form.priceCoins, 0, LIMITS.price ) === null ) {
		errors.priceCoins = 'gamification.errors.whole_number';
	}
	if (
		form.order.trim() !== '' &&
		parseInteger( form.order, -LIMITS.order, LIMITS.order ) === null
	) {
		errors.order = 'gamification.errors.whole_number';
	}
	if ( form.effectType === 'PROFILE_FRAME' && ! form.assetUrl ) {
		errors.assetUrl = 'gamification.shop.image_required';
	}
	if (
		form.effectType === 'CHAR_LIMIT_INCREASE' &&
		parseInteger( form.value, 1, LIMITS.lengthBonus ) === null
	) {
		errors.value = 'gamification.errors.whole_number';
	}
	if (
		form.effectType === 'NICKNAME_COLOR' &&
		! COLOR_PATTERN.test( form.color.trim() )
	) {
		errors.color = 'gamification.shop.color_invalid';
	}
	return errors;
}

/**
 * The metadata an effect keeps (§9): only the fields of the effect.
 *
 * @param {Object} form The form.
 * @return {Object} The metadata.
 */
export function itemMetadata( form ) {
	switch ( form.effectType ) {
		case 'PROFILE_FRAME':
			return {
				assetUrl: form.assetUrl,
				...( form.thumbnailUrl
					? { thumbnailUrl: form.thumbnailUrl }
					: {} ),
				shape: form.shape,
			};
		case 'CHAR_LIMIT_INCREASE':
			return { value: Number( form.value ) };
		case 'NICKNAME_COLOR':
			return { value: form.color.trim().toUpperCase() };
		case 'UNLOCK_MEDIA_GIF':
			return { value: true };
		default:
			return {};
	}
}

/**
 * The body of an item form (`POST` or `PUT /gamification/shop/items`): the type follows from the effect.
 *
 * @param {Object} form The form.
 * @return {Object} The body.
 */
export function itemBody( form ) {
	return {
		name: form.name.trim(),
		description: form.description.trim(),
		icon: form.icon.trim(),
		priceCoins: Number( form.priceCoins ),
		effectType: form.effectType,
		type: ITEM_TYPES[ form.effectType ],
		category: form.category,
		active: form.active,
		metadata: itemMetadata( form ),
		...( form.order.trim() !== '' ? { order: Number( form.order ) } : {} ),
	};
}

/* Members (§6.7–§6.9). */

/**
 * The coin adjustment form's errors.
 *
 * @param {{amount: string, description: string}} form The form.
 * @return {Object<string, string>} A translation key per field in error.
 */
export function adjustmentErrors( form ) {
	const errors = {};
	const amount = parseInteger(
		form.amount,
		-LIMITS.adjustment,
		LIMITS.adjustment
	);
	if ( amount === null || amount === 0 ) {
		errors.amount = 'gamification.members.amount_invalid';
	}
	if ( form.description.trim().length > LIMITS.adjustmentDescription ) {
		errors.description = 'gamification.errors.too_long';
	}
	return errors;
}

/**
 * The XP a level assignment gives a member (§6.9): the level's threshold when the member is below it, one under the
 * next level's when at or above that, otherwise the member's own.
 *
 * @param {number}        points The member's XP.
 * @param {Object}        level  The level assigned.
 * @param {Array<Object>} levels Every level, by threshold.
 * @return {number} The XP after the assignment.
 */
export function pointsAfterAssignment( points, level, levels ) {
	if ( points < Number( level.minPoints ) ) {
		return Number( level.minPoints );
	}
	const next = [ ...levels ]
		.sort( ( a, b ) => Number( a.minPoints ) - Number( b.minPoints ) )
		.find(
			( item ) => Number( item.minPoints ) > Number( level.minPoints )
		);
	if ( next && points >= Number( next.minPoints ) ) {
		return Number( next.minPoints ) - 1;
	}
	return points;
}

/* Economy (§6.3). */

/**
 * The first day of a range that ends today, as the economy route reads it.
 *
 * @param {number} days  The range's length, today included.
 * @param {Date}   [now] Today.
 * @return {string} `YYYY-MM-DD`, in the browser's time zone.
 */
export function rangeStart( days, now = new Date() ) {
	const start = new Date(
		now.getFullYear(),
		now.getMonth(),
		now.getDate() - ( days - 1 )
	);
	const pad = ( value ) => String( value ).padStart( 2, '0' );
	return `${ start.getFullYear() }-${ pad( start.getMonth() + 1 ) }-${ pad(
		start.getDate()
	) }`;
}

/** The pack import's statuses while the site works on it (§7.3). */
export const PACK_WORKING = [ 'queued', 'running' ];

/** The file types the pack chooser offers: `.gpack`, and the tar forms a pack is made of. */
export const PACK_ACCEPT =
	'.gpack,.tar,.tgz,.gz,application/gzip,application/x-tar';

/**
 * The text key of what a pack import is doing.
 *
 * @param {?Object} run The import (`GET /gamification/shop/import` `import`).
 * @return {string} A key under `gamification.packs.step`.
 */
export function packStepKey( run ) {
	if ( ! run ) {
		return 'gamification.packs.step.queued';
	}
	if ( run.status === 'queued' ) {
		return run.step === 'download'
			? 'gamification.packs.step.download'
			: 'gamification.packs.step.queued';
	}
	const steps = [ 'download', 'scan', 'extract', 'items', 'finish' ];
	return `gamification.packs.step.${
		steps.includes( run.step ) ? run.step : 'queued'
	}`;
}

/** The refusals and item errors the screen explains in the administrator's language (§7.2). */
export const PACK_CODES = [
	'not_a_pack',
	'unsupported_compression',
	'damaged',
	'pack_too_large',
	'unpacked_too_large',
	'compression_ratio',
	'too_many_entries',
	'link_entry',
	'special_entry',
	'unsupported_entry',
	'unsafe_name',
	'duplicate_name',
	'no_manifest',
	'manifest_too_large',
	'invalid_manifest',
	'unsupported_version',
	'too_many_items',
	'invalid_url',
	'download_failed',
	'storage',
	'stopped',
	'import_running',
	'not_uploading',
	'invalid_size',
	'invalid_offset',
	'chunk_too_large',
	'upload_incomplete',
	'no_file',
	'invalid_item',
	'duplicate_item',
	'missing_file',
	'invalid_path',
	'image_too_large',
	'invalid_image',
	'invalid_name',
	'invalid_description',
	'invalid_price',
	'invalid_effect',
	'invalid_type',
	'invalid_category',
	'invalid_active',
	'invalid_order',
	'invalid_metadata',
	'invalid_translations',
	'owned_item',
	'unsupported_effect',
	'invalid_pack_block',
	'not_in_review',
];

/**
 * The text key of a pack refusal, item error or warning, or null for a code the screen does not know (the server's
 * English text is shown then).
 *
 * @param {?string} code The code.
 * @return {?string} A key under `gamification.packs.code`.
 */
export function packCodeKey( code ) {
	return PACK_CODES.includes( code )
		? `gamification.packs.code.${ code }`
		: null;
}
