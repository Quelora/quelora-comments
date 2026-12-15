/**
 * The post form's Advanced tab: the toxicity filter, AI moderation with its instructions, and banned words. Ported
 * from quelora-dashboard (src/components/Post/AdvancedTab.jsx).
 *
 * Port changes: the publish schedule block is gone (WordPress owns publication), and with it the `isGeneralConfig`
 * prop that hid it; the legacy `Grid xs`/`md` props, which MUI 7 ignores (C5), are dropped; the moderation prompt's
 * duplicated `helperText` prop is one.
 *
 * SPDX-License-Identifier: MIT
 */
import {
	Box,
	Typography,
	TextField,
	Grid,
	FormControlLabel,
	Checkbox,
} from '@mui/material';

/**
 * @param {Object}                  props
 * @param {Object}                  props.formData         The form state.
 * @param {(event: Object) => void} props.handleChange     Field change.
 * @param {Object}                  props.validationErrors Problems by field.
 * @param {(key: string) => string} props.t                The translator.
 * @return {Element} The tab.
 */
export default function AdvancedTab( {
	formData,
	handleChange,
	validationErrors,
	t,
} ) {
	const { moderation } = formData.config;

	return (
		<Box className="advanced-tab-content" sx={ { p: 3 } }>
			<Box className="moderation-section">
				<Typography
					variant="subtitle2"
					className="subsection-title"
					sx={ { mb: 2 } }
				>
					{ t( 'postForm.moderation' ) }
				</Typography>

				<Grid container spacing={ 2 }>
					<Grid>
						<FormControlLabel
							control={
								<Checkbox
									checked={
										!! moderation.enable_toxicity_filter
									}
									onChange={ handleChange }
									name="config.moderation.enable_toxicity_filter"
									className="checkbox"
								/>
							}
							label={ t( 'postForm.enableToxicityFilter' ) }
							className="form-control-label"
						/>
					</Grid>
					<Grid>
						<FormControlLabel
							control={
								<Checkbox
									checked={
										!! moderation.enable_content_moderation
									}
									onChange={ ( e ) => {
										handleChange( e );
										if ( ! e.target.checked ) {
											handleChange( {
												target: {
													name: 'config.moderation.moderation_prompt',
													value: '',
												},
											} );
										}
									} }
									name="config.moderation.enable_content_moderation"
									className="checkbox"
								/>
							}
							label={ t( 'postForm.enableContentModeration' ) }
							className="form-control-label"
						/>
					</Grid>
				</Grid>

				{ moderation.enable_content_moderation && (
					<TextField
						fullWidth
						label={ t( 'postForm.moderationPrompt' ) }
						name="config.moderation.moderation_prompt"
						value={ moderation.moderation_prompt || '' }
						onChange={ handleChange }
						multiline
						rows={ 3 }
						sx={ { mt: 2 } }
						error={ !! validationErrors.moderation_prompt }
						helperText={
							validationErrors.moderation_prompt
								? t( 'postForm.moderationPromptRequired' )
								: t( 'postForm.moderationPromptHelper' )
						}
					/>
				) }

				<TextField
					fullWidth
					label={ t( 'postForm.bannedWords' ) }
					helperText={ t( 'postForm.bannedWordsHelper' ) }
					value={ ( moderation.banned_words || [] ).join( ', ' ) }
					onChange={ ( e ) => {
						const words = e.target.value
							.split( ',' )
							.map( ( word ) => word.trim() );
						handleChange( {
							target: {
								name: 'config.moderation.banned_words',
								value: words,
							},
						} );
					} }
					multiline
					rows={ 2 }
					sx={ { mt: 2 } }
				/>
			</Box>
		</Box>
	);
}
