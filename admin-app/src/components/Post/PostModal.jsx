/**
 * The post form in a dialog. Ported from quelora-dashboard (src/components/Post/PostModal.jsx).
 *
 * Port changes: general mode is the explicit `isGeneralConfig` prop instead of following from a `title` (the
 * original switched modes whenever a title was passed); `variant` reaches the form. The close button is outside
 * the title, so the dialog's accessible name is the title alone.
 *
 * SPDX-License-Identifier: MIT
 */
import { Dialog, DialogTitle, DialogContent, IconButton } from '@mui/material';
import { Close as CloseIcon } from '@mui/icons-material';
import { useTranslation } from 'react-i18next';
import PostForm from './PostForm';

/**
 * @param {Object}                      props
 * @param {boolean}                     props.open              Whether the dialog is open.
 * @param {() => void}                  props.onClose           Closes it.
 * @param {Object}                      [props.initialData]     The post, or `{ config: postConfig }`.
 * @param {string}                      [props.mode]            `create` or `edit`.
 * @param {(result: Object) => unknown} [props.onSave]          See PostForm.
 * @param {string}                      [props.title]           The dialog's title; by default from the mode.
 * @param {boolean}                     [props.isGeneralConfig] Whether the form edits the comment defaults.
 * @param {string}                      [props.variant]         `admin` or `editor`.
 * @return {Element} The dialog.
 */
export default function PostModal( {
	open,
	onClose,
	initialData = {},
	mode = 'create',
	onSave,
	title,
	isGeneralConfig = false,
	variant = 'admin',
} ) {
	const { t } = useTranslation();
	return (
		<Dialog
			open={ open }
			onClose={ onClose }
			maxWidth={ false }
			inert={ open ? undefined : '' }
			scroll="body"
			PaperProps={ {
				className: 'client-dialog client-code-dialog',
				'data-testid': 'qlc-post-modal',
			} }
		>
			<DialogTitle>
				{ title ||
					( mode === 'create'
						? t( 'postForm.create_new' )
						: t( 'postForm.edit_post' ) ) }
			</DialogTitle>
			<IconButton
				aria-label={ t( 'comments.close' ) }
				onClick={ onClose }
				sx={ {
					position: 'absolute',
					right: 20,
					top: 20,
				} }
			>
				<CloseIcon fontSize="small" />
			</IconButton>

			<DialogContent dividers>
				<PostForm
					initialData={ initialData }
					mode={ mode }
					onSave={ onSave }
					onCancel={ onClose }
					isGeneralConfig={ isGeneralConfig }
					variant={ variant }
				/>
			</DialogContent>
		</Dialog>
	);
}
