/**
 * Entry of the block editor integration (specs/admin-ui-porting.md §4.7, T20): a native panel in the post's
 * document settings, made of WordPress components so it looks like the editor's own, with
 *
 * - a switch bound to the post's "Allow comments" (`comment_status`), which decides whether the post shows Quelora
 *   (src/Frontend/ActivePage.php); it is saved with the post, like WordPress's own Discussion panel;
 * - a summary of the post's comment settings;
 * - a button that opens the comment settings dialog: the admin app's post form, `editor` variant, saved at once
 *   through the admin API (decision D55), without the editor's Update button.
 *
 * The dialog and everything it needs (MUI, the translations, the form) are in a chunk loaded on the first click
 * (../editor/openPostSettings.js), so the editor itself loads only this small script. React is WordPress's: this
 * entry and the chunk use the editor's React, and the dialog renders in a root of its own, outside the editor's tree.
 *
 * PHP prints the post's entity and its effective comment settings in the bootstrap object (`post`,
 * src/Admin/Editor/PostEditor.php), only for posts of the types that take comments and users who may edit them.
 *
 * SPDX-License-Identifier: MIT
 */
import { registerPlugin } from '@wordpress/plugins';
import { PluginDocumentSettingPanel } from '@wordpress/editor';
import { Button, ToggleControl } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { getBootstrap } from '../platform/bootstrap';
import { summaryLines } from '../editor/summary';
import { loadPostSettings } from '../editor/loadPostSettings';

const bootstrap = getBootstrap();

/**
 * The panel.
 *
 * @return {Element} The panel.
 */
function QueloraPanel() {
	// The post's settings, and whether it has a Quelora post yet (a draft has none until they are first saved).
	const [ { config, stored }, setSettings ] = useState( {
		config: bootstrap.post.config,
		stored: bootstrap.post.stored,
	} );
	const [ opening, setOpening ] = useState( false );
	// The button stays enabled while the dialog loads, so the focus stays on it and returns to it on close.
	const busy = useRef( false );
	const commentStatus = useSelect(
		( select ) =>
			select( 'core/editor' ).getEditedPostAttribute( 'comment_status' ),
		[]
	);
	const { editPost } = useDispatch( 'core/editor' );

	const open = async () => {
		if ( busy.current ) {
			return;
		}
		busy.current = true;
		setOpening( true );
		try {
			const { openPostSettings } = await loadPostSettings();
			await openPostSettings( {
				entity: bootstrap.post.entity,
				config,
				stored,
				onSaved: ( post ) =>
					setSettings( { config: post.config, stored: true } ),
			} );
		} finally {
			busy.current = false;
			setOpening( false );
		}
	};

	return (
		<PluginDocumentSettingPanel
			name="quelora-comments"
			title={ __( 'Comments', 'quelora-comments' ) }
			className="quelora-comments-panel"
		>
			{ commentStatus !== undefined && (
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __( 'Show comments', 'quelora-comments' ) }
					help={ __(
						'The post’s “Allow comments” setting; saved with the post.',
						'quelora-comments'
					) }
					checked={ commentStatus === 'open' }
					onChange={ ( on ) =>
						editPost( { comment_status: on ? 'open' : 'closed' } )
					}
				/>
			) }
			<ul
				className="quelora-comments-summary"
				data-testid="qlc-editor-summary"
			>
				{ summaryLines( config ).map( ( line ) => (
					<li key={ line }>{ line }</li>
				) ) }
			</ul>
			<Button
				variant="secondary"
				onClick={ open }
				isBusy={ opening }
				aria-haspopup="dialog"
				data-testid="qlc-editor-open"
			>
				{ __( 'Comment settings…', 'quelora-comments' ) }
			</Button>
		</PluginDocumentSettingPanel>
	);
}

if ( bootstrap.post?.entity ) {
	registerPlugin( 'quelora-comments', { render: QueloraPanel, icon: null } );
}
