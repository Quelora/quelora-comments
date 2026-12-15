/**
 * The post form's General tab: the post's fields, its category, language and tags, who sees it and whether it takes
 * comments. Ported from quelora-dashboard (src/components/Post/GeneralTab.jsx).
 *
 * Port changes: a `variant` prop; in the `editor` variant (the post editor, where WordPress owns the post) the entity,
 * title, description, link, category and tags fields are hidden (specs/admin-ui-porting.md §4.7). The description's
 * length falls back to the limit's default when the loaded configuration has none.
 *
 * SPDX-License-Identifier: MIT
 */
import {
	Box,
	TextField,
	FormControl,
	InputLabel,
	Select,
	MenuItem,
	Checkbox,
	FormControlLabel,
} from '@mui/material';
import {
	Public as PublicIcon,
	Lock as LockIcon,
	Translate as TranslateIcon,
	Comment as CommentIcon,
} from '@mui/icons-material';
import CustomTextField from '../Common/CustomTextField';

/**
 * Helper text of the title field.
 *
 * @param {Object}                  formData         The form state.
 * @param {Object}                  validationErrors The problems.
 * @param {(key: string) => string} t                The translator.
 * @return {string} The text.
 */
function titleHelper( formData, validationErrors, t ) {
	if ( ! validationErrors.title ) {
		return `${ formData.title?.length || 0 }/150`;
	}
	if ( ! formData.title ) {
		return t( 'postForm.requiredField' );
	}
	return formData.title.length < 10
		? t( 'postForm.titleMinLength' )
		: t( 'postForm.titleMaxLength' );
}

/**
 * @param {Object}                  props
 * @param {Object}                  props.formData         The form state.
 * @param {(event: Object) => void} props.handleChange     Field change.
 * @param {Object}                  props.validationErrors Problems by field.
 * @param {string}                  props.mode             `create` or `edit`.
 * @param {string}                  [props.variant]        `admin` or `editor`.
 * @param {(key: string) => string} props.t                The translator.
 * @return {Element} The tab.
 */
export default function GeneralTab( {
	formData,
	handleChange,
	validationErrors,
	mode,
	variant = 'admin',
	t,
} ) {
	const ownsPost = variant !== 'editor';
	const description = formData.description || '';
	const postTextLimit = formData.config.limits.post_text || 1000;

	return (
		<Box className="general-tab-content" sx={ { p: 3 } }>
			{ ownsPost && mode === 'create' && (
				<CustomTextField
					fullWidth
					label={ t( 'postForm.entityId' ) }
					name="entity"
					value={ formData.entity || '' }
					onChange={ handleChange }
					required
					error={ !! validationErrors.entity }
					helperText={
						validationErrors.entity
							? t( 'postForm.requiredField' )
							: ''
					}
					sx={ { mb: 3 } }
				/>
			) }

			{ ownsPost && (
				<>
					<CustomTextField
						fullWidth
						label={ t( 'postForm.title' ) }
						name="title"
						value={ formData.title || '' }
						onChange={ handleChange }
						required
						error={ !! validationErrors.title }
						helperText={ titleHelper(
							formData,
							validationErrors,
							t
						) }
						inputProps={ { maxLength: 150 } }
						sx={ { mb: 3 } }
					/>

					<TextField
						fullWidth
						label={ t( 'postForm.description' ) }
						name="description"
						value={ description }
						onChange={ handleChange }
						required
						multiline
						rows={ 2 }
						error={ !! validationErrors.description }
						helperText={
							// eslint-disable-next-line no-nested-ternary
							validationErrors.description
								? description.length === 0
									? t( 'postForm.requiredField' )
									: t( 'postForm.descriptionMaxLength' )
								: `${ description.length }/${ postTextLimit }`
						}
						inputProps={ { maxLength: postTextLimit } }
						sx={ { mb: 3 } }
					/>

					<CustomTextField
						fullWidth
						label={ t( 'postForm.link' ) }
						name="link"
						value={ formData.link || '' }
						onChange={ handleChange }
						error={ !! validationErrors.link }
						helperText={
							// eslint-disable-next-line no-nested-ternary
							validationErrors.link
								? formData.link.length > 300
									? t( 'postForm.linkMaxLength' )
									: t( 'postForm.invalidLink' )
								: `${ formData.link?.length || 0 }/300`
						}
						inputProps={ { maxLength: 300 } }
						sx={ { mb: 3 } }
					/>
				</>
			) }

			<Box sx={ { display: 'flex' } }>
				{ ownsPost && (
					<CustomTextField
						style={ { width: '50%', margin: '10px' } }
						label={ t( 'postForm.category' ) }
						name="config.category"
						value={ formData.config.category }
						onChange={ handleChange }
					/>
				) }
				<FormControl style={ { width: '50%', margin: '10px' } }>
					<InputLabel id="qlc-post-language-label">
						{ t( 'postForm.postLanguage' ) }
					</InputLabel>
					<Select
						name="config.language.post_language"
						labelId="qlc-post-language-label"
						value={ formData.config.language.post_language }
						onChange={ handleChange }
						label={ t( 'postForm.postLanguage' ) }
						startAdornment={
							<TranslateIcon
								color="action"
								className="select-icon"
							/>
						}
						size="small"
					>
						<MenuItem value="es" className="menu-item">
							Español
						</MenuItem>
						<MenuItem value="en" className="menu-item">
							English
						</MenuItem>
						<MenuItem value="fr" className="menu-item">
							Français
						</MenuItem>
					</Select>
				</FormControl>
			</Box>

			{ ownsPost && (
				<TextField
					fullWidth
					label={ t( 'postForm.tags' ) }
					helperText={ t( 'postForm.tagsHelper' ) }
					value={ ( formData.config.tags || [] ).join( ', ' ) }
					onChange={ ( e ) => {
						const tags = e.target.value
							.split( ',' )
							.map( ( tag ) => tag.trim() );
						handleChange( {
							target: { name: 'config.tags', value: tags },
						} );
					} }
					multiline
					rows={ 2 }
					sx={ { mt: 2, mb: 2 } }
				/>
			) }

			<Box sx={ { display: 'flex' } }>
				<FormControl style={ { width: '50%', margin: '10px' } }>
					<InputLabel id="qlc-post-visibility-label">
						{ t( 'postForm.visibility' ) }
					</InputLabel>
					<Select
						name="config.visibility"
						labelId="qlc-post-visibility-label"
						value={ formData.config.visibility }
						onChange={ handleChange }
						label={ t( 'postForm.visibility' ) }
						startAdornment={
							formData.config.visibility === 'public' ? (
								<PublicIcon
									color="action"
									className="select-icon"
								/>
							) : (
								<LockIcon
									color="action"
									className="select-icon"
								/>
							)
						}
						size="small"
					>
						<MenuItem value="public" className="menu-item">
							<Box className="menu-item-content">
								{ t( 'postForm.public' ) }
							</Box>
						</MenuItem>
						<MenuItem value="private" className="menu-item">
							<Box className="menu-item-content">
								{ t( 'postForm.private' ) }
							</Box>
						</MenuItem>
					</Select>
				</FormControl>
				<FormControl style={ { width: '50%', margin: '10px' } }>
					<InputLabel id="qlc-post-comment-status-label">
						{ t( 'postForm.commentStatus' ) }
					</InputLabel>
					<Select
						name="config.comment_status"
						labelId="qlc-post-comment-status-label"
						value={ formData.config.comment_status || 'open' }
						onChange={ handleChange }
						label={ t( 'postForm.commentStatus' ) }
						startAdornment={
							<CommentIcon
								color="action"
								className="select-icon"
							/>
						}
						size="small"
					>
						<MenuItem value="open" className="menu-item">
							<Box className="menu-item-content">
								{ t( 'postForm.commentsOpen' ) }
							</Box>
						</MenuItem>
						<MenuItem value="closed" className="menu-item">
							<Box className="menu-item-content">
								{ t( 'postForm.commentsClosed' ) }
							</Box>
						</MenuItem>
					</Select>
				</FormControl>
			</Box>

			<FormControlLabel
				control={
					<Checkbox
						checked={ !! formData.config.language.auto_translate }
						onChange={ handleChange }
						name="config.language.auto_translate"
						className="checkbox"
					/>
				}
				label={ t( 'postForm.autoTranslate' ) }
				className="form-control-label"
				sx={ { mt: 2 } }
			/>
		</Box>
	);
}
