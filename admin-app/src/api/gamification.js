/**
 * Gamification's admin API (specs/gamification.md §6.2–§6.12, tasks 7.6 and 7.4): the settings and the switch, the
 * economy, rules, levels, quests, one member's state, ledger, coin adjustments and level assignment, the shop's items,
 * the image uploads and the automatic translation of texts (task 7.10). Every route answers
 * `manage_options` users only; failures reject with the client's error (`response.data.error` holds the server's
 * text, components/Moderation/moderationText.js failureText()).
 *
 * SPDX-License-Identifier: MIT
 */
import http from '../platform/http';

const BASE = '/gamification';

/**
 * A path segment, encoded.
 *
 * @param {string} value The id.
 * @return {string} The segment.
 */
const segment = ( value ) => encodeURIComponent( String( value ) );

/**
 * The settings and whether gamification is on (§6.2); answered on or off.
 *
 * @return {Promise<Object>} The config document.
 */
export const getConfig = async () =>
	( await http.get( `${ BASE }/config` ) ).data;

/**
 * Changes the settings or turns gamification on or off (§6.2): `enabled`, `currency`.
 *
 * @param {Object} changes The fields to change.
 * @return {Promise<Object>} The config document after the change.
 */
export const updateConfig = async ( changes ) =>
	( await http.put( `${ BASE }/config`, changes ) ).data.config;

/**
 * The economy over a range of site days (§6.3).
 *
 * @param {Object} [range]      The range.
 * @param {string} [range.from] First day, `YYYY-MM-DD`.
 * @param {string} [range.to]   Last day, `YYYY-MM-DD`.
 * @return {Promise<Object>} The `stats` object.
 */
export const getEconomy = async ( range = {} ) =>
	( await http.get( `${ BASE }/economy`, { params: range } ) ).data.stats;

/**
 * The 17 rules, each with `supported` (§6.4).
 *
 * @return {Promise<Array<Object>>} The rules.
 */
export const getRules = async () =>
	( await http.get( `${ BASE }/rules` ) ).data;

/**
 * Stores one rule (§6.4).
 *
 * @param {Object} rule `actionType`, `xpReward`, `coinReward`, `dailyLimit`, `active`.
 * @return {Promise<Object>} The stored rule.
 */
export const saveRule = async ( rule ) =>
	( await http.put( `${ BASE }/rules`, rule ) ).data.rule;

/**
 * The levels by threshold (§6.5).
 *
 * @return {Promise<Array<Object>>} The levels.
 */
export const getLevels = async () =>
	( await http.get( `${ BASE }/levels` ) ).data;

/**
 * Creates a level, or changes one when the body has its `_id` (§6.5).
 *
 * @param {Object} level The fields.
 * @return {Promise<Object>} The level.
 */
export const saveLevel = async ( level ) =>
	( await http.post( `${ BASE }/levels`, level ) ).data.level;

/**
 * Deletes a level (§6.5).
 *
 * @param {string} id The level's `_id`.
 * @return {Promise<void>}
 */
export const deleteLevel = async ( id ) => {
	await http.delete( `${ BASE }/levels/${ segment( id ) }` );
};

/**
 * The quests, active ones first (§6.6).
 *
 * @return {Promise<Array<Object>>} The quests.
 */
export const getQuests = async () =>
	( await http.get( `${ BASE }/quests` ) ).data;

/**
 * Creates a quest, or changes one when an id is given (§6.6).
 *
 * @param {Object}      quest The fields (`criteria` and `rewards` whole).
 * @param {string|null} id    The quest's `_id`; null to create one.
 * @return {Promise<Object>} The quest.
 */
export const saveQuest = async ( quest, id ) => {
	const response = id
		? await http.put( `${ BASE }/quests/${ segment( id ) }`, quest )
		: await http.post( `${ BASE }/quests`, quest );
	return response.data.quest;
};

/**
 * Deletes a quest and the progress nobody claimed (§6.6).
 *
 * @param {string} id The quest's `_id`.
 * @return {Promise<void>}
 */
export const deleteQuest = async ( id ) => {
	await http.delete( `${ BASE }/quests/${ segment( id ) }` );
};

/**
 * A member's gamification state, as `/gamification/me` answers it (§6.10).
 *
 * @param {string} author The member's `author` id.
 * @return {Promise<Object>} The state.
 */
export const getMemberStatus = async ( author ) =>
	( await http.get( `${ BASE }/status/${ segment( author ) }` ) ).data.status;

/**
 * A page of a member's ledger, newest first (§6.7).
 *
 * @param {string} author  The member's `author` id.
 * @param {number} page    The page, from 1.
 * @param {number} [limit] Rows per page.
 * @return {Promise<{data: Array<Object>, pagination: Object}>} The page.
 */
export const getLedger = async ( author, page, limit = 20 ) =>
	(
		await http.get( `${ BASE }/ledger/${ segment( author ) }`, {
			params: { page, limit },
		} )
	).data;

/**
 * Adds or takes coins (§6.8).
 *
 * @param {string} author      The member's `author` id.
 * @param {number} amount      Coins, not 0.
 * @param {string} description Why; empty for the default text.
 * @return {Promise<void>}
 */
export const adjustCoins = async ( author, amount, description ) => {
	await http.post( `${ BASE }/adjustment`, {
		profileId: author,
		amount,
		...( description ? { description } : {} ),
	} );
};

/**
 * Moves a member into a level (§6.9).
 *
 * @param {string} author  The member's `author` id.
 * @param {string} levelId The level's `_id`.
 * @param {string} reason  Why; empty for the default text.
 * @return {Promise<void>}
 */
export const assignLevel = async ( author, levelId, reason ) => {
	await http.post( `${ BASE }/level/assign`, {
		profileId: author,
		levelId,
		...( reason ? { reason } : {} ),
	} );
};

/**
 * Every shop item, active or not, by order (§6.11).
 *
 * @return {Promise<Array<Object>>} The items.
 */
export const getShopItems = async () =>
	( await http.get( `${ BASE }/shop/items` ) ).data;

/**
 * Creates a shop item, or changes one when an id is given (§6.11).
 *
 * @param {Object}      item The fields.
 * @param {string|null} id   The item's `_id`; null to create one.
 * @return {Promise<Object>} The item.
 */
export const saveShopItem = async ( item, id ) => {
	const response = id
		? await http.put( `${ BASE }/shop/items/${ segment( id ) }`, item )
		: await http.post( `${ BASE }/shop/items`, item );
	return response.data.item;
};

/**
 * Deletes a shop item; refused while members own it (§6.11).
 *
 * @param {string} id The item's `_id`.
 * @return {Promise<void>}
 */
export const deleteShopItem = async ( id ) => {
	await http.delete( `${ BASE }/shop/items/${ segment( id ) }` );
};

/**
 * Uploads an image for an item or a level frame (§6.12).
 *
 * @param {File}            file   The image.
 * @param {'asset'|'thumb'} [kind] The route: the image itself or its thumbnail.
 * @return {Promise<string>} The stored path, `/gamification/<file>`.
 */
export const uploadImage = async ( file, kind = 'asset' ) => {
	const data = new FormData();
	data.append( 'media', file );
	return ( await http.post( `${ BASE }/upload/${ kind }`, data ) ).data
		.mediaUrl;
};

/**
 * Whether "Translate automatically" can be offered (§6.14, task 7.10): the comments' translation provider is set up,
 * the languages a text can be translated into, and the site's widget language.
 *
 * @return {Promise<{available: boolean, languages: Array<string>, siteLanguage: string}>} The status.
 */
export const getTranslateStatus = async () => {
	const data = ( await http.get( `${ BASE }/translate` ) ).data;
	return {
		available: Boolean( data.available ),
		languages: Array.isArray( data.languages ) ? data.languages : [],
		siteLanguage: String( data.siteLanguage || '' ),
	};
};

/**
 * Texts of a level, quest, shop item or the currency in one language, through the provider (§6.14). Nothing is
 * stored: the administrator reviews them and saves.
 *
 * @param {'level'|'quest'|'item'|'currency'} kind   What the texts are of.
 * @param {string}                            target The language.
 * @param {Object<string, string>}            texts  The base texts by field.
 * @return {Promise<Object<string, string>>} The translated texts by field.
 */
export const translateTexts = async ( kind, target, texts ) =>
	( await http.post( `${ BASE }/translate`, { kind, target, texts } ) ).data
		.texts;

/**
 * The pack import (§6.13, task 7.5): the current import (or null) and the packs imported with a `pack` block.
 *
 * @return {Promise<{import: ?Object, packs: Array<Object>}>} The import and the packs.
 */
export const getPackImport = async () => {
	const { data } = await http.get( `${ BASE }/shop/import` );
	return { import: data.import, packs: data.packs || [] };
};

/**
 * Starts an upload of a pack in slices, forgetting the previous import.
 *
 * @param {number} size The pack's size in bytes.
 * @param {string} name Its file name.
 * @return {Promise<Object>} The import, with `maxChunk`.
 */
export const startPackUpload = async ( size, name ) =>
	( await http.post( `${ BASE }/shop/import/uploads`, { size, name } ) ).data
		.import;

/**
 * Sends one slice of the pack.
 *
 * @param {number} offset Where the slice starts.
 * @param {Blob}   slice  The bytes.
 * @return {Promise<{received: number, size: number}>} What the site has now.
 */
export const uploadPackChunk = async ( offset, slice ) => {
	const { data } = await http.post(
		`${ BASE }/shop/import/uploads/chunk`,
		slice,
		{
			params: { offset },
			headers: { 'Content-Type': 'application/octet-stream' },
		}
	);
	return { received: data.received, size: data.size };
};

/**
 * Ends the upload: the import is queued.
 *
 * @return {Promise<Object>} The import.
 */
export const completePackUpload = async () =>
	( await http.post( `${ BASE }/shop/import/uploads/complete`, {} ) ).data
		.import;

/**
 * Imports a pack from an `https` address.
 *
 * @param {string} url The address.
 * @return {Promise<Object>} The import.
 */
export const importPackFromUrl = async ( url ) =>
	( await http.post( `${ BASE }/shop/import/url`, { url } ) ).data.import;

/**
 * Accepts the shop items a pack in review overwrites: the import goes on.
 *
 * @return {Promise<Object>} The import.
 */
export const confirmPackImport = async () =>
	( await http.post( `${ BASE }/shop/import/confirm`, {} ) ).data.import;

/**
 * Forgets an upload, a pack in review or a finished import's report.
 *
 * @return {Promise<void>}
 */
export const forgetPackImport = async () => {
	await http.delete( `${ BASE }/shop/import` );
};
