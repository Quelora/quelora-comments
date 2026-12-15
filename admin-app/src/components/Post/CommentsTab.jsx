/**
 * The post form's Comments tab: which interactions are on, the text limits and the editing rules. Ported from
 * quelora-dashboard (src/components/Post/CommentsTab.jsx).
 *
 * Port changes: the legacy `Grid xs`/`md` props, which MUI 7 ignores (C5), are dropped, so the layout stays as
 * users see it today; the six interaction chips are built from one list instead of six copies. The comment defaults,
 * which have no General tab, show the auto-translate switch here (`showLanguage`, decision D83).
 *
 * SPDX-License-Identifier: MIT
 */
import {
	Box,
	Typography,
	Grid,
	Chip,
	Divider,
	FormControlLabel,
	Checkbox,
} from '@mui/material';
import {
	ThumbUp as ThumbUpIcon,
	Comment as CommentIcon,
	Share as ShareIcon,
	Bookmark as BookmarkIcon,
	AccessTime as AccessTimeIcon,
	FormatQuote as FormatQuoteIcon,
} from '@mui/icons-material';
import CustomTextField from '../Common/CustomTextField';

/**
 * The interaction chips, in the original's order. `needsComments` chips show only while comments are allowed.
 */
const INTERACTIONS = [
	{ key: 'allow_likes', labelKey: 'postForm.allowLikes', Icon: ThumbUpIcon },
	{
		key: 'allow_comments',
		labelKey: 'postForm.allowComments',
		Icon: CommentIcon,
	},
	{
		key: 'allow_replies',
		labelKey: 'postForm.allowReplies',
		Icon: CommentIcon,
		needsComments: true,
	},
	{
		key: 'allow_quotes',
		labelKey: 'postForm.allowQuotes',
		Icon: FormatQuoteIcon,
		needsComments: true,
	},
	{ key: 'allow_shares', labelKey: 'postForm.allowShares', Icon: ShareIcon },
	{
		key: 'allow_bookmarks',
		labelKey: 'postForm.allowBookmarks',
		Icon: BookmarkIcon,
	},
];

/**
 * @param {Object}                  props
 * @param {Object}                  props.formData           The form state.
 * @param {(event: Object) => void} props.handleChange       Field change.
 * @param {(event: Object) => void} props.handleNumberChange Number field change.
 * @param {Object}                  props.validationErrors   Problems by field.
 * @param {boolean}                 [props.showLanguage]     Whether to show the auto-translate switch.
 * @param {(key: string) => string} props.t                  The translator.
 * @return {Element} The tab.
 */
export default function CommentsTab( {
	formData,
	handleChange,
	handleNumberChange,
	validationErrors,
	showLanguage = false,
	t,
} ) {
	const { interaction, limits, editing, language } = formData.config;

	return (
		<Box className="comments-tab-content" sx={ { p: 3 } }>
			<Box className="interaction-section">
				<Typography
					variant="subtitle2"
					className="subsection-title"
					sx={ { mb: 2 } }
				>
					{ t( 'postForm.interaction' ) }
				</Typography>

				<Grid container spacing={ 1 } className="interaction-grid">
					{ INTERACTIONS.filter(
						( item ) =>
							! item.needsComments || interaction.allow_comments
					).map( ( { key, labelKey, Icon } ) => (
						<Grid key={ key } className="interaction-grid-item">
							<Chip
								icon={ <Icon /> }
								label={ t( labelKey ) }
								color={
									interaction[ key ] ? 'primary' : 'default'
								}
								onClick={ () =>
									handleChange( {
										target: {
											name: `config.interaction.${ key }`,
											type: 'checkbox',
											checked: ! interaction[ key ],
										},
									} )
								}
								variant={
									interaction[ key ] ? 'filled' : 'outlined'
								}
								className="interaction-chip"
								data-testid={ `qlc-post-${ key }` }
							/>
						</Grid>
					) ) }
				</Grid>
			</Box>

			<Divider className="section-divider" sx={ { my: 3 } } />

			<Box className="limits-section">
				<Typography
					variant="subtitle2"
					className="subsection-title"
					sx={ { mb: 2 } }
				>
					{ t( 'postForm.limits' ) }
				</Typography>

				<Grid container spacing={ 2 }>
					<Grid sx={ { width: '300px' } }>
						<CustomTextField
							fullWidth
							label={ t( 'postForm.commentTextLimit' ) }
							name="config.limits.comment_text"
							type="number"
							value={ limits.comment_text }
							onChange={ handleNumberChange }
							InputProps={ {
								inputProps: { min: 50, max: 1000 },
							} }
							error={ !! validationErrors.comment_text }
							helperText={
								validationErrors.comment_text &&
								t( 'postForm.invalidCommentTextLimit' )
							}
						/>
					</Grid>
					<Grid sx={ { width: '300px' } }>
						<CustomTextField
							fullWidth
							label={ t( 'postForm.replyTextLimit' ) }
							name="config.limits.reply_text"
							type="number"
							value={ limits.reply_text }
							onChange={ handleNumberChange }
							InputProps={ {
								inputProps: { min: 50, max: 1000 },
							} }
							error={ !! validationErrors.reply_text }
							helperText={
								validationErrors.reply_text &&
								t( 'postForm.invalidReplyTextLimit' )
							}
						/>
					</Grid>
				</Grid>
			</Box>

			<Divider className="section-divider" sx={ { my: 3 } } />

			<Box className="editing-section">
				<Typography
					variant="subtitle2"
					className="subsection-title"
					sx={ { mb: 2 } }
				>
					{ t( 'postForm.editing' ) }
				</Typography>

				<Grid container spacing={ 2 }>
					<Grid>
						<FormControlLabel
							control={
								<Checkbox
									checked={ !! editing.allow_edits }
									onChange={ handleChange }
									name="config.editing.allow_edits"
									className="checkbox"
								/>
							}
							label={ t( 'postForm.allowEdits' ) }
							className="form-control-label"
						/>
					</Grid>
					<Grid>
						<FormControlLabel
							control={
								<Checkbox
									checked={ !! editing.allow_delete }
									onChange={ handleChange }
									name="config.editing.allow_delete"
									className="checkbox"
								/>
							}
							label={ t( 'postForm.allowDelete' ) }
							className="form-control-label"
						/>
					</Grid>
				</Grid>

				{ editing.allow_edits && (
					<CustomTextField
						fullWidth
						label={ t( 'postForm.editTimeLimit' ) }
						name="config.editing.edit_time_limit"
						type="number"
						value={ editing.edit_time_limit }
						onChange={ handleNumberChange }
						sx={ { mt: 2 } }
						InputProps={ {
							endAdornment: (
								<Box
									sx={ {
										display: 'flex',
										alignItems: 'center',
										ml: 1,
									} }
								>
									<AccessTimeIcon fontSize="small" />
									<Typography
										variant="caption"
										sx={ { ml: 0.5 } }
									>
										{ t( 'postForm.minutes' ) }
									</Typography>
								</Box>
							),
							inputProps: { min: 1, max: 1440 },
						} }
						error={ !! validationErrors.edit_time_limit }
						helperText={
							validationErrors.edit_time_limit &&
							t( 'postForm.invalidEditTimeLimit' )
						}
					/>
				) }
			</Box>
			{ showLanguage && (
				<>
					<Divider className="section-divider" sx={ { my: 3 } } />

					<Box className="language-section">
						<Typography
							variant="subtitle2"
							className="subsection-title"
							sx={ { mb: 2 } }
						>
							{ t( 'postForm.language' ) }
						</Typography>
						<FormControlLabel
							control={
								<Checkbox
									checked={ !! language?.auto_translate }
									onChange={ handleChange }
									name="config.language.auto_translate"
									className="checkbox"
									data-testid="qlc-post-auto_translate"
								/>
							}
							label={ t( 'postForm.autoTranslate' ) }
							className="form-control-label"
						/>
					</Box>
				</>
			) }
		</Box>
	);
}
