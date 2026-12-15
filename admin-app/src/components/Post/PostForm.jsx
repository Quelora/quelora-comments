/**
 * The tabbed post form: a post's fields and comment settings, or, with `isGeneralConfig`, the site's comment
 * defaults. Ported from quelora-dashboard (src/components/Post/PostForm.jsx).
 *
 * Port changes:
 * - No Live tab (an enterprise feature) and no Audio tab until v2 (specs/admin-ui-porting.md §1.3).
 * - A `variant` prop: `editor` hides the post fields WordPress owns (§4.7) and saves only the post's settings.
 * - The site's pseudo-cid replaces `sessionStorage.currentCid` (the API module sends it) and the unused
 *   `isEmbedMode` prop is gone.
 * - In general mode `onSave` receives the edited sections and is awaited; the caller merges them over the saved post
 *   settings, which keeps `comments.allowGif` (C9). The form shows the caller's error when the promise rejects.
 * - A spinner shows until the post is loaded; the original's spinner condition was never true, so the form showed
 *   the defaults until the post arrived.
 * - The legacy outer `Grid` (C5) is a plain box; the tab panels and buttons carry test ids.
 * - The tabs are PostFormTabs, which the Settings tab's Comment defaults section shows without this form's buttons.
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import { Box, Button, CircularProgress, Alert } from '@mui/material';
import { Save as SaveIcon, Cancel as CancelIcon } from '@mui/icons-material';
import { upsertPost } from '../../api/posts';
import usePostForm from '../../hooks/usePostForm';
import { generalConfigOf, upsertBodyOf } from '../../hooks/postForm';
import PostFormTabs from './PostFormTabs';

/**
 * @param {Object}                      props
 * @param {Object}                      [props.initialData]     The post, or `{ config: postConfig }`.
 * @param {(result: Object) => unknown} [props.onSave]          Called with P3's answer, or in general mode
 *                                                              with the edited sections.
 * @param {() => void}                  props.onCancel          Cancel.
 * @param {string}                      [props.mode]            `create` or `edit`.
 * @param {boolean}                     [props.isGeneralConfig] Whether the form edits the comment defaults.
 * @param {string}                      [props.variant]         `admin` or `editor`.
 * @param {string}                      [props.successMessage]  A message shown above the tabs.
 * @return {Element} The form.
 */
export default function PostForm( {
	initialData = {},
	onSave,
	onCancel,
	mode = 'create',
	isGeneralConfig = false,
	variant = 'admin',
	successMessage,
} ) {
	const { t } = useTranslation();

	const {
		formData,
		loading,
		ready,
		error,
		validationErrors,
		handleChange,
		handleNumberChange,
		validateForm,
		setLoading,
		setError,
	} = usePostForm( initialData, mode, isGeneralConfig, variant );

	const handleSubmit = async ( e ) => {
		e.preventDefault();

		if ( ! validateForm() ) {
			setError( t( 'postForm.validationError' ) );
			return;
		}

		setLoading( true );
		setError( null );

		try {
			if ( isGeneralConfig ) {
				await onSave?.( generalConfigOf( formData ) );
			} else {
				const response = await upsertPost(
					upsertBodyOf( formData, variant )
				);
				onSave?.( response );
			}
		} catch ( err ) {
			setError(
				err.response?.data?.error ||
					( typeof err === 'string' ? err : null ) ||
					t( 'postForm.errorSaving' )
			);
		} finally {
			setLoading( false );
		}
	};

	const handleCancel = () => {
		setError( null );
		onCancel?.();
	};

	if ( ! ready ) {
		return (
			<Box
				className="loading-container"
				sx={ { display: 'flex', justifyContent: 'center', py: 6 } }
			>
				<CircularProgress />
			</Box>
		);
	}

	return (
		<Box
			component="form"
			onSubmit={ handleSubmit }
			noValidate
			className="post-form-container"
			data-testid="qlc-post-form"
		>
			{ error && (
				<Alert
					severity="error"
					className="error-alert"
					data-testid="qlc-post-form-error"
				>
					{ error }
				</Alert>
			) }
			{ successMessage && (
				<Alert severity="success" className="error-alert">
					{ successMessage }
				</Alert>
			) }

			<PostFormTabs
				formData={ formData }
				handleChange={ handleChange }
				handleNumberChange={ handleNumberChange }
				validationErrors={ validationErrors }
				mode={ mode }
				isGeneralConfig={ isGeneralConfig }
				variant={ variant }
			/>

			<Box className="form-actions" sx={ { mt: 3 } }>
				<Button
					variant="outlined"
					onClick={ handleCancel }
					startIcon={ <CancelIcon /> }
					className="cancel-button"
					data-testid="qlc-post-cancel"
				>
					{ t( 'postForm.cancel' ) }
				</Button>

				<Button
					type="submit"
					variant="contained"
					startIcon={ <SaveIcon /> }
					disabled={ loading }
					className="submit-button"
					sx={ { ml: 2 } }
					data-testid="qlc-post-save"
				>
					{ loading ? (
						<CircularProgress size={ 24 } />
					) : (
						t( `postForm.${ isGeneralConfig ? 'save' : mode }` )
					) }
				</Button>
			</Box>
		</Box>
	);
}
