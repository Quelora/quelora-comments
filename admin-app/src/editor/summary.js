/**
 * The summary of a post's comment settings that the editor panel and the classic meta box show under their switch
 * (specs/admin-ui-porting.md §4.7: comments open or closed, moderation, limits). Strings are WordPress's
 * translations of the plugin (`quelora-comments` text domain), as everywhere outside the admin app's own screens.
 *
 * SPDX-License-Identifier: MIT
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * The summary's lines.
 *
 * @param {Object} [config] The post's effective comment settings (`Post.config`).
 * @return {string[]} The lines.
 */
export function summaryLines( config = {} ) {
	const moderation = config.moderation || {};
	const limits = config.limits || {};
	return [
		config.comment_status === 'closed'
			? __( 'New comments are closed', 'quelora-comments' )
			: __( 'New comments are open', 'quelora-comments' ),
		moderation.enable_content_moderation
			? __( 'AI moderation is on', 'quelora-comments' )
			: __( 'AI moderation is off', 'quelora-comments' ),
		moderation.enable_toxicity_filter
			? __( 'The toxicity filter is on', 'quelora-comments' )
			: __( 'The toxicity filter is off', 'quelora-comments' ),
		sprintf(
			/* translators: 1: characters of a comment, 2: characters of a reply. */
			__(
				'Up to %1$d characters per comment, %2$d per reply',
				'quelora-comments'
			),
			Number( limits.comment_text ) || 0,
			Number( limits.reply_text ) || 0
		),
	];
}
