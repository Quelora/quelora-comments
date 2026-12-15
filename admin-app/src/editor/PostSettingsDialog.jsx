/**
 * The post form's dialog in the post editors: the admin app's PostModal, `editor` variant (the fields WordPress
 * owns are hidden), with the admin app's providers around it. Saving sends the post's comment settings at once
 * (decision D55), shows a notice and hands the saved post to the editor's panel or meta box for their summary.
 *
 * SPDX-License-Identifier: MIT
 */
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import AppProviders from '../app/AppProviders';
import PostModal from '../components/Post/PostModal';
import { useNotify } from '../platform/notify/useNotify';
import { useThemeMode } from '../platform/theme/useThemeMode';

/**
 * The dialog, inside the providers.
 *
 * @param {Object}                 props
 * @param {string}                 props.entity  The post's entity.
 * @param {Object}                 props.config  Its effective comment settings.
 * @param {boolean}                props.stored  Whether it has a Quelora post (the form loads it then).
 * @param {(post: Object) => void} props.onSaved Called with the saved post.
 * @return {Element} The dialog.
 */
function Dialog( { entity, config, stored, onSaved } ) {
	const { t } = useTranslation();
	const notify = useNotify();
	const [ open, setOpen ] = useState( true );

	return (
		<PostModal
			open={ open }
			onClose={ () => setOpen( false ) }
			mode="edit"
			variant="editor"
			title={ t( 'admin.editor.title' ) }
			initialData={ { entity, config, stored } }
			onSave={ ( response ) => {
				onSaved?.( response.post );
				setOpen( false );
				notify( t( 'admin.editor.saved' ), 'success' );
			} }
		/>
	);
}

/**
 * @param {Object}                 props
 * @param {Object}                 props.bootstrap  The bootstrap object.
 * @param {boolean}                props.rtl        Whether the interface is right to left.
 * @param {Object}                 props.dateLocale date-fns locale of the interface language.
 * @param {string}                 props.entity     The post's entity.
 * @param {Object}                 props.config     Its effective comment settings.
 * @param {boolean}                props.stored     Whether it has a Quelora post.
 * @param {(post: Object) => void} props.onSaved    Called with the saved post.
 * @return {Element} The dialog with its providers.
 */
export default function PostSettingsDialog( {
	bootstrap,
	rtl,
	dateLocale,
	entity,
	config,
	stored,
	onSaved,
} ) {
	const [ mode ] = useThemeMode( bootstrap.user.id );
	return (
		<AppProviders rtl={ rtl } mode={ mode } dateLocale={ dateLocale }>
			<Dialog
				entity={ entity }
				config={ config }
				stored={ stored }
				onSaved={ onSaved }
			/>
		</AppProviders>
	);
}
