/**
 * Entry of the classic editor's meta box (decision D58; the box is printed by src/Admin/Editor/PostEditor.php): the
 * switch, which mirrors WordPress's own "Allow comments" checkbox of the Discussion box (saved with the post), the
 * summary of the post's comment settings, and the button that opens the same dialog as the block editor's panel,
 * loaded on the first click (../editor/loadPostSettings.js). Plain DOM: the classic editor has no React tree to join.
 *
 * SPDX-License-Identifier: MIT
 */
import { getBootstrap } from '../platform/bootstrap';
import { summaryLines } from '../editor/summary';
import { loadPostSettings } from '../editor/loadPostSettings';

/**
 * Fills the summary list.
 *
 * @param {HTMLElement} list   The list.
 * @param {Object}      config The post's effective comment settings.
 */
function renderSummary( list, config ) {
	list.replaceChildren(
		...summaryLines( config ).map( ( line ) => {
			const item = document.createElement( 'li' );
			item.textContent = line;
			return item;
		} )
	);
}

/**
 * Wires the meta box.
 */
function init() {
	const { post } = getBootstrap();
	const box = document.querySelector( '.quelora-comments-metabox' );
	if ( ! box || ! post?.entity ) {
		return;
	}
	let { config, stored } = post;
	const list = box.querySelector( '.quelora-comments-summary' );
	renderSummary( list, config );

	const allowComments = document.getElementById( 'comment_status' );
	const toggle = box.querySelector( '.quelora-comments-active' );
	if ( allowComments && toggle ) {
		toggle.checked = allowComments.checked;
		toggle.addEventListener( 'change', () => {
			allowComments.checked = toggle.checked;
		} );
		allowComments.addEventListener( 'change', () => {
			toggle.checked = allowComments.checked;
		} );
		box.querySelector( '.quelora-comments-toggle' ).hidden = false;
	}

	const button = box.querySelector( '.quelora-comments-open' );
	// The button stays enabled while the dialog loads, so the focus stays on it and returns to it on close.
	let busy = false;
	button.addEventListener( 'click', async () => {
		if ( busy ) {
			return;
		}
		busy = true;
		try {
			const { openPostSettings } = await loadPostSettings();
			await openPostSettings( {
				entity: post.entity,
				config,
				stored,
				onSaved: ( saved ) => {
					config = saved.config;
					stored = true;
					renderSummary( list, config );
				},
			} );
		} finally {
			busy = false;
		}
	} );
}

init();
