/**
 * What NotifyProvider shows (specs/admin-ui-porting.md §2.8), in place of the dashboard's sweetalert2 popups and the
 * settings page's own Snackbar: the confirmation or prompt on screen and the latest toast. Everything renders with
 * MUI inside the app's root, so the scoped styles and the portal container apply, and as text only: titles,
 * messages and labels are React text nodes, never HTML (finding C2). MUI's dialog returns the focus to the element
 * that opened it.
 *
 * NotifyProvider loads this module on the first dialog or toast, so the app's first download carries none of it.
 *
 * SPDX-License-Identifier: MIT
 */
import { useState, useSyncExternalStore } from 'react';
import { useTranslation } from 'react-i18next';
import Alert from '@mui/material/Alert';
import Button from '@mui/material/Button';
import Dialog from '@mui/material/Dialog';
import DialogActions from '@mui/material/DialogActions';
import DialogContent from '@mui/material/DialogContent';
import DialogContentText from '@mui/material/DialogContentText';
import DialogTitle from '@mui/material/DialogTitle';
import Snackbar from '@mui/material/Snackbar';
import CustomTextField from '../../components/Common/CustomTextField';

/**
 * How long a toast stays, in milliseconds: errors longer, as they may need reading.
 */
const TOAST_DURATION = {
	success: 4000,
	info: 4000,
	warning: 6000,
	error: 6000,
};

/**
 * @param {Object}     props
 * @param {Object}     props.dialog   The confirmation.
 * @param {boolean}    props.open     Whether it is on screen (false while it animates out).
 * @param {() => void} props.onExited Called once it has animated out.
 * @param {Object}     props.store    The store.
 * @return {Element} The dialog.
 */
function ConfirmDialog( { dialog, open, onExited, store } ) {
	const { t } = useTranslation();
	const { title, text, confirmText, cancelText, tone } = dialog.options;
	const danger = tone === 'danger';

	return (
		<Dialog
			open={ open }
			onClose={ () => store.dismiss( dialog.id ) }
			maxWidth="xs"
			fullWidth
			aria-labelledby={
				title ? `qlc-confirm-title-${ dialog.id }` : undefined
			}
			aria-describedby={
				text ? `qlc-confirm-text-${ dialog.id }` : undefined
			}
			slotProps={ { transition: { onExited } } }
			data-testid="qlc-confirm"
		>
			{ title && (
				<DialogTitle id={ `qlc-confirm-title-${ dialog.id }` }>
					{ title }
				</DialogTitle>
			) }
			{ text && (
				<DialogContent>
					<DialogContentText
						id={ `qlc-confirm-text-${ dialog.id }` }
						sx={ {
							whiteSpace: 'pre-line',
							wordBreak: 'break-word',
						} }
					>
						{ text }
					</DialogContentText>
				</DialogContent>
			) }
			<DialogActions>
				<Button
					onClick={ () => store.dismiss( dialog.id ) }
					// A dialog takes the focus (WAI-ARIA dialog pattern): the safe answer of a destructive action.
					// eslint-disable-next-line jsx-a11y/no-autofocus
					autoFocus={ danger }
					data-testid="qlc-confirm-cancel"
				>
					{ cancelText || t( 'common.cancel' ) }
				</Button>
				<Button
					variant="contained"
					color={ danger ? 'error' : 'primary' }
					onClick={ () => store.settle( dialog.id, true ) }
					// eslint-disable-next-line jsx-a11y/no-autofocus
					autoFocus={ ! danger }
					data-testid="qlc-confirm-ok"
				>
					{ confirmText || t( 'common.ok' ) }
				</Button>
			</DialogActions>
		</Dialog>
	);
}

/**
 * @param {Object}     props
 * @param {Object}     props.dialog   The prompt.
 * @param {boolean}    props.open     Whether it is on screen (false while it animates out).
 * @param {() => void} props.onExited Called once it has animated out.
 * @param {Object}     props.store    The store.
 * @return {Element} The dialog.
 */
function PromptDialog( { dialog, open, onExited, store } ) {
	const { t } = useTranslation();
	const {
		title,
		text,
		label,
		placeholder,
		defaultValue,
		multiline,
		required,
		maxLength,
		confirmText,
		cancelText,
	} = dialog.options;
	const [ value, setValue ] = useState( defaultValue );
	const empty = value.trim() === '';

	const submit = ( event ) => {
		event.preventDefault();
		if ( ! ( required && empty ) ) {
			store.settle( dialog.id, value );
		}
	};

	return (
		<Dialog
			open={ open }
			onClose={ () => store.dismiss( dialog.id ) }
			maxWidth="sm"
			fullWidth
			aria-labelledby={
				title ? `qlc-prompt-title-${ dialog.id }` : undefined
			}
			slotProps={ {
				paper: { component: 'form', onSubmit: submit },
				transition: { onExited },
			} }
			data-testid="qlc-prompt"
		>
			{ title && (
				<DialogTitle id={ `qlc-prompt-title-${ dialog.id }` }>
					{ title }
				</DialogTitle>
			) }
			<DialogContent>
				{ text && (
					<DialogContentText
						sx={ {
							whiteSpace: 'pre-line',
							wordBreak: 'break-word',
						} }
					>
						{ text }
					</DialogContentText>
				) }
				<CustomTextField
					// The field is what the dialog asks for (WAI-ARIA dialog pattern).
					// eslint-disable-next-line jsx-a11y/no-autofocus
					autoFocus
					fullWidth
					label={ label || undefined }
					placeholder={ placeholder || undefined }
					value={ value }
					onChange={ ( event ) => setValue( event.target.value ) }
					multiline={ multiline }
					minRows={ multiline ? 3 : undefined }
					required={ required }
					inputProps={ {
						maxLength,
						'aria-label': label || title || undefined,
						'data-testid': 'qlc-prompt-input',
					} }
				/>
			</DialogContent>
			<DialogActions>
				<Button
					onClick={ () => store.dismiss( dialog.id ) }
					data-testid="qlc-prompt-cancel"
				>
					{ cancelText || t( 'common.cancel' ) }
				</Button>
				<Button
					type="submit"
					variant="contained"
					disabled={ required && empty }
					data-testid="qlc-prompt-ok"
				>
					{ confirmText || t( 'common.ok' ) }
				</Button>
			</DialogActions>
		</Dialog>
	);
}

/**
 * @param {Object} props
 * @param {Object} props.store The store (./notifyStore.js).
 * @return {Element} The dialog on screen and the toast.
 */
export default function NotifyLayer( { store } ) {
	const { dialog, toast } = useSyncExternalStore(
		store.subscribe,
		store.getSnapshot
	);
	// The dialog on screen stays rendered after it settles, closed, until it has animated out.
	const [ shown, setShown ] = useState( null );
	if ( dialog && dialog !== shown ) {
		setShown( dialog );
	}
	const Shown = shown?.kind === 'prompt' ? PromptDialog : ConfirmDialog;

	return (
		<>
			{ shown && (
				<Shown
					key={ shown.id }
					dialog={ shown }
					open={ dialog === shown }
					onExited={ () => setShown( null ) }
					store={ store }
				/>
			) }
			<Snackbar
				key={ toast?.id }
				open={ Boolean( toast?.open ) }
				autoHideDuration={ TOAST_DURATION[ toast?.severity ] ?? 4000 }
				onClose={ ( event, reason ) => {
					if ( reason !== 'clickaway' ) {
						store.closeToast( toast.id );
					}
				} }
				anchorOrigin={ { vertical: 'top', horizontal: 'center' } }
			>
				<Alert
					onClose={ () => toast && store.closeToast( toast.id ) }
					severity={ toast?.severity ?? 'info' }
					variant="filled"
					sx={ { width: '100%' } }
					data-testid="qlc-toast"
				>
					{ toast?.message ?? '' }
				</Alert>
			</Snackbar>
		</>
	);
}
