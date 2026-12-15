/**
 * Quelora posts (specs/admin-api.md §3.1, P1–P6). Ported from quelora-dashboard (src/api/posts.js): same function
 * names, arguments and paths; the `cid` arguments are ignored and the site's pseudo-cid is sent instead.
 * `getTestPost` is not ported (no route).
 *
 * SPDX-License-Identifier: MIT
 */
import http from '../platform/http';
import { SITE_CID } from '../platform/site';

/**
 * The post fields `getPost` sends as query parameters (the original's optimistic creation; the plugin's API reads
 * the post from WordPress and ignores them). Only non-empty values are kept.
 *
 * @param {Object} [metadata] Fields of the form's initial data.
 * @return {Object} Query parameters.
 */
const buildMetadataParams = ( metadata = {} ) => {
	const params = {};
	if ( metadata.title?.trim() ) {
		params.title = metadata.title.trim();
	}
	if ( metadata.description?.trim() ) {
		params.description = metadata.description.trim();
	}
	if ( metadata.link?.trim() ) {
		params.link = metadata.link.trim();
	}
	if ( metadata.config?.category?.trim() ) {
		params.category = metadata.config.category.trim();
	}
	if (
		Array.isArray( metadata.config?.tags ) &&
		metadata.config.tags.length > 0
	) {
		params.tags = metadata.config.tags.join( ',' );
	}
	if ( metadata.config?.language?.post_language?.trim() ) {
		params.language = metadata.config.language.post_language.trim();
	}
	return params;
};

/**
 * The paginated post list (P1).
 *
 * @param {string} cid      Ignored.
 * @param {Object} [params] Pagination and filters.
 * @return {Promise<Object>} The response body.
 */
export const getClientPosts = async ( cid, params = {} ) => {
	const response = await http.get( '/client/posts', {
		params: { ...params, cid: SITE_CID },
	} );
	return response.data;
};

/**
 * Saves a post and its configuration (P3).
 *
 * @param {Object} postData The form state.
 * @return {Promise<Object>} The response body.
 */
export const upsertPost = async ( postData ) => {
	const response = await http.put( '/client/upsert-post', {
		...postData,
		cid: SITE_CID,
	} );
	return response.data;
};

/**
 * One post with its configuration (P2).
 *
 * @param {string} postId     The post's entity id.
 * @param {string} [cid]      Ignored.
 * @param {Object} [metadata] Fields of the form's initial data.
 * @return {Promise<Object>} The response body.
 */
export const getPost = async ( postId, cid, metadata = {} ) => {
	const params = buildMetadataParams( metadata );
	const response = await http.get( `/client/post/${ SITE_CID }/${ postId }`, {
		params: Object.keys( params ).length > 0 ? params : undefined,
	} );
	return response.data;
};

/**
 * Moves a post to the trash (P4).
 *
 * @param {string} cid      Ignored.
 * @param {string} entityId The post's entity id.
 * @return {Promise<Object>} The whole response, as the original returned it.
 */
export const movePostToTrash = async ( cid, entityId ) =>
	http.patch( '/client/trash', { entity: entityId, cid: SITE_CID } );

/**
 * Restores a post from the trash (P5).
 *
 * @param {string} cid      Ignored.
 * @param {string} entityId The post's entity id.
 * @return {Promise<Object>} The whole response, as the original returned it.
 */
export const restorePostFromTrash = async ( cid, entityId ) =>
	http.patch( '/client/restore', { entity: entityId, cid: SITE_CID } );

/**
 * The visible comments of a post, newest first, with their two newest replies (P6).
 *
 * @param {string} postId   The post's `_id` (not its entity id).
 * @param {Object} [params] `page`, `limit`, `search`, `author`, `lastCommentId`.
 * @return {Promise<Object>} The response body.
 */
export const getPostComments = async ( postId, params = {} ) => {
	const response = await http.get( `/client/posts/${ postId }`, { params } );
	return response.data;
};
