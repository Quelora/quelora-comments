/**
 * Settings → Moderation: the language model that reviews comments, its key, prompt and options, and a test of the
 * unsaved settings (admin route S4). Ported from quelora-dashboard (src/components/Client/CommentsConfig.jsx).
 *
 * SPDX-License-Identifier: MIT
 */
/* eslint-disable no-nested-ternary -- The dashboard's helper texts, kept as written (ported code). */
import { useState, useEffect } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Box,
	FormControlLabel,
	Checkbox,
	FormControl,
	InputLabel,
	Select,
	MenuItem,
	TextField,
	InputAdornment,
	IconButton,
	Typography,
	Grid,
	Tabs,
	Tab,
	Button,
	Dialog,
	DialogTitle,
	DialogContent,
	DialogActions,
	DialogContentText,
	CircularProgress,
} from '@mui/material';
import {
	Visibility,
	VisibilityOff,
	Lock as LockIcon,
} from '@mui/icons-material';
import { moderation } from '../../api/moderation';
import CustomTextField from '../Common/CustomTextField';
import { DEFAULT_CONFIGS } from './moderationDefaults';
import { getBootstrap } from '../../platform/bootstrap';

/**
 * CommentsConfig Component
 * Manages Content Moderation settings (LLMs) exclusively.
 * Toxicity has been extracted to its own dedicated component.
 *
 * @param {Object}                                                props
 * @param {Object}                                                props.config
 * @param {(next: Object|((previous: Object) => Object)) => void} props.setConfig
 * @param {boolean}                                               props.isFormSubmitted
 */
const CommentsConfig = ( { config, setConfig, isFormSubmitted } ) => {
	const { t } = useTranslation();
	const [ showApiKeys, setShowApiKeys ] = useState( {} );
	const [ moderationTab, setModerationTab ] = useState( 0 );
	const cloud = getBootstrap().mode === 'cloud';
	const [ openTestDialog, setOpenTestDialog ] = useState( false );
	const [ testComment, setTestComment ] = useState( '' );
	const [ testCommentError, setTestCommentError ] = useState( '' );
	const [ openResultDialog, setOpenResultDialog ] = useState( false );
	const [ moderationResult, setModerationResult ] = useState( {
		isApproved: false,
		reason: '',
	} );
	const [ jsonError, setJsonError ] = useState( false );
	const [ isTesting, setIsTesting ] = useState( false );

	const MAX_API_KEY_LENGTH = 250;
	const MAX_PROMPT_LENGTH = 5000;

	const initializeConfig = ( provider ) => {
		const defaultConfig = DEFAULT_CONFIGS[ provider ] || {};
		setConfig( ( prev ) => ( {
			...prev,
			config: {
				...prev.config,
				moderation: {
					...defaultConfig,
					...( prev.config.moderation || {} ),
					provider,
					configJson: defaultConfig.configJson || {},
				},
			},
		} ) );
	};

	useEffect( () => {
		const moderationProvider = config.config.moderation?.provider;

		if (
			moderationProvider &&
			( ! config.config.moderation.configJson ||
				Object.keys( config.config.moderation.configJson ).length ===
					0 )
		) {
			setConfig( ( prev ) => ( {
				...prev,
				config: {
					...prev.config,
					moderation: {
						...prev.config.moderation,
						configJson:
							DEFAULT_CONFIGS[ moderationProvider ]?.configJson ||
							{},
					},
				},
			} ) );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ config.config.moderation?.provider, setConfig ] );

	const toggleShowApiKey = () => {
		setShowApiKeys( ( prev ) => ( {
			...prev,
			moderation: ! prev.moderation,
		} ) );
	};

	const handleApiKeyChange = ( value ) => {
		if ( value.length > MAX_API_KEY_LENGTH ) {
			return;
		}
		setConfig( ( prev ) => ( {
			...prev,
			config: {
				...prev.config,
				moderation: { ...prev.config.moderation, apiKey: value },
			},
		} ) );
	};

	const handlePromptChange = ( value ) => {
		if ( value.length <= MAX_PROMPT_LENGTH ) {
			setConfig( ( prev ) => ( {
				...prev,
				config: {
					...prev.config,
					moderation: { ...prev.config.moderation, prompt: value },
				},
			} ) );
		}
	};

	const handleConfigJsonChange = ( value ) => {
		try {
			const currentProvider =
				config.config.moderation?.provider ||
				Object.keys( DEFAULT_CONFIGS )[ 0 ];
			const parsedValue =
				value.trim() === ''
					? DEFAULT_CONFIGS[ currentProvider ]?.configJson || {}
					: JSON.parse( value );

			setJsonError( false );
			setConfig( ( prev ) => ( {
				...prev,
				config: {
					...prev.config,
					moderation: {
						...prev.config.moderation,
						configJson: parsedValue,
					},
				},
			} ) );
		} catch {
			setJsonError( true );
		}
	};

	// Port addition (D24): the model, the most edited model parameter, has its own field; it writes
	// `configJson.model`, and an empty field means the provider's default model.
	const handleModelChange = ( value ) => {
		setConfig( ( prev ) => {
			let current = prev.config.moderation?.configJson;
			if ( typeof current === 'string' && current.trim() ) {
				try {
					current = JSON.parse( current );
				} catch {
					current = {};
				}
			}
			const options =
				current && typeof current === 'object' ? { ...current } : {};
			if ( value ) {
				options.model = value;
			} else {
				delete options.model;
			}
			return {
				...prev,
				config: {
					...prev.config,
					moderation: {
						...prev.config.moderation,
						configJson: options,
					},
				},
			};
		} );
	};

	const handleTestModeration = async () => {
		if ( ! config.config.moderation?.apiKey?.trim() ) {
			return;
		}
		setOpenTestDialog( true );
	};

	const handleTestCommentSubmit = async () => {
		if ( ! testComment.trim() ) {
			setTestCommentError( t( 'client.test_comment_required' ) );
			return;
		}

		setIsTesting( true );
		try {
			const moderationConfig = {
				...config.config.moderation,
				provider: config.config.moderation.provider,
				apiKey: config.config.moderation.apiKey,
				prompt:
					config.config.moderation.prompt ||
					DEFAULT_CONFIGS[ config.config.moderation.provider ].prompt,
				configJson:
					config.config.moderation.configJson ||
					DEFAULT_CONFIGS[ config.config.moderation.provider ]
						.configJson,
			};

			const response = await moderation(
				config.cid,
				testComment,
				moderationConfig
			);
			const { isApproved, reason = t( 'client.test_approved_default' ) } =
				response;

			setModerationResult( { isApproved, reason } );
			setOpenTestDialog( false );
			setOpenResultDialog( true );
		} catch {
			setModerationResult( {
				isApproved: false,
				reason: t( 'client.test_moderation_error' ),
			} );
			setOpenResultDialog( true );
		} finally {
			setIsTesting( false );
			setTestComment( '' );
			setTestCommentError( '' );
		}
	};

	const handleTestDialogClose = () => {
		setOpenTestDialog( false );
		setTestComment( '' );
		setTestCommentError( '' );
	};

	const handleResultDialogClose = () => {
		setOpenResultDialog( false );
		setModerationResult( { isApproved: false, reason: '' } );
	};

	const stringifyConfigJson = () => {
		try {
			const provider =
				config.config.moderation?.provider ||
				Object.keys( DEFAULT_CONFIGS )[ 0 ];
			const jsonToDisplay =
				config.config.moderation?.configJson ||
				DEFAULT_CONFIGS[ provider ]?.configJson ||
				{};
			return JSON.stringify( jsonToDisplay, null, 2 );
		} catch {
			return '{}';
		}
	};

	const moderationConfig = config.config.moderation || {};
	const defaultModel =
		DEFAULT_CONFIGS[ moderationConfig.provider ]?.configJson?.model || '';
	const modelValue =
		typeof moderationConfig.configJson?.model === 'string'
			? moderationConfig.configJson.model
			: '';
	const isModerationApiKeyInvalid =
		! moderationConfig.apiKey?.trim() ||
		moderationConfig.apiKey?.length > MAX_API_KEY_LENGTH;
	const isModerationPromptInvalid =
		! moderationConfig.prompt?.trim() ||
		moderationConfig.prompt?.length > MAX_PROMPT_LENGTH;

	return (
		<Grid container spacing={ 2 } direction="column">
			{ /* Port change: `size={12}` in place of the legacy `item xs` props (C5). */ }
			<Grid size={ 12 }>
				<Box
					component="fieldset"
					sx={ {
						border: 1,
						borderColor: 'divider',
						borderRadius: '4px',
						padding: '16px',
					} }
				>
					<Typography component="legend" sx={ { padding: '0 8px' } }>
						{ t( 'client.moderation_config' ) }
					</Typography>
					<Box className="client-config-details">
						<Tabs
							value={ moderationTab }
							onChange={ ( e, val ) => setModerationTab( val ) }
							variant="fullWidth"
							className="client-sub-tabs"
							sx={ { mb: 3 } }
						>
							<Tab label={ t( 'client.general' ) } />
							<Tab label={ t( 'client.prompt' ) } />
							<Tab label={ t( 'client.advanced' ) } />
						</Tabs>

						{ moderationTab === 0 && (
							<Box>
								<FormControl
									fullWidth
									className="client-form-control"
									sx={ { mb: 3 } }
								>
									<InputLabel
										id="qlc-moderation-provider-label"
										className="client-input-label"
									>
										{ t( 'client.provider' ) }
									</InputLabel>
									<Select
										labelId="qlc-moderation-provider-label"
										label={ t( 'client.provider' ) }
										value={
											moderationConfig.provider || ''
										}
										onChange={ ( e ) =>
											initializeConfig( e.target.value )
										}
										size="small"
										className="client-select"
									>
										<MenuItem value="DeepSeek">
											DeepSeek
										</MenuItem>
										<MenuItem value="Gemini">
											Gemini
										</MenuItem>
										<MenuItem value="Grok">Grok</MenuItem>
										<MenuItem value="OpenAI">
											OpenAI
										</MenuItem>
										{ /* Port change (D56, Defect D4): no service answers for Confluence, so the
                                            option is offered only to a site that already has it selected. */ }
										{ moderationConfig.provider ===
											'Confluence' && (
											<MenuItem value="Confluence">
												Confluence
											</MenuItem>
										) }
									</Select>
								</FormControl>

								<TextField
									label={ t( 'client.moderation_model' ) }
									fullWidth
									variant="outlined"
									size="small"
									value={ modelValue }
									placeholder={ defaultModel }
									onChange={ ( e ) =>
										handleModelChange(
											e.target.value.trim()
										)
									}
									helperText={ t(
										'client.moderation_model_help',
										{ model: defaultModel }
									) }
									inputProps={ { maxLength: 100 } }
									sx={ { mb: 3 } }
								/>
								<CustomTextField
									label={ t( 'client.api_key' ) }
									fullWidth
									variant="outlined"
									value={ moderationConfig.apiKey || '' }
									onChange={ ( e ) =>
										handleApiKeyChange( e.target.value )
									}
									error={
										isFormSubmitted &&
										isModerationApiKeyInvalid
									}
									helperText={
										isFormSubmitted &&
										isModerationApiKeyInvalid
											? ! moderationConfig.apiKey?.trim()
												? t( 'client.api_key_required' )
												: t(
														'client.api_key_max_length',
														{
															max: MAX_API_KEY_LENGTH,
														}
													)
											: ''
									}
									type={
										showApiKeys.moderation
											? 'text'
											: 'password'
									}
									InputProps={ {
										endAdornment: (
											<InputAdornment position="end">
												<LockIcon
													sx={ {
														fontSize: 16,
														color: 'text.secondary',
													} }
												/>
												<IconButton
													aria-label={
														showApiKeys.moderation
															? t(
																	'admin.hide_secret'
																)
															: t(
																	'admin.show_secret'
																)
													}
													onClick={ toggleShowApiKey }
													edge="end"
												>
													{ showApiKeys.moderation ? (
														<VisibilityOff />
													) : (
														<Visibility />
													) }
												</IconButton>
											</InputAdornment>
										),
									} }
									inputProps={ {
										maxLength: MAX_API_KEY_LENGTH,
									} }
								/>
								<Typography
									variant="caption"
									color={
										moderationConfig.apiKey?.length >
										MAX_API_KEY_LENGTH
											? 'error'
											: 'textSecondary'
									}
									align="right"
									display="block"
									sx={ { mb: 2 } }
								>
									{ moderationConfig.apiKey?.length || 0 }/
									{ MAX_API_KEY_LENGTH }
								</Typography>
								<FormControlLabel
									control={
										<Checkbox
											checked={
												moderationConfig.enabled ||
												false
											}
											onChange={ ( e ) =>
												setConfig( ( prev ) => ( {
													...prev,
													config: {
														...prev.config,
														moderation: {
															...prev.config
																.moderation,
															enabled:
																e.target
																	.checked,
														},
													},
												} ) )
											}
											className="client-checkbox"
										/>
									}
									label={
										<Typography>
											{ t( 'client.moderation_enabled' ) }
										</Typography>
									}
									className="client-form-control-label client-config-label"
								/>
								{ /* Port addition (D24): what happens to a comment when the provider gives no
                                    verdict (an error, a timeout, an unreadable answer). */ }
								<FormControlLabel
									control={
										<Checkbox
											checked={
												moderationConfig.failClosed ===
												true
											}
											onChange={ ( e ) =>
												setConfig( ( prev ) => ( {
													...prev,
													config: {
														...prev.config,
														moderation: {
															...prev.config
																.moderation,
															failClosed:
																e.target
																	.checked,
														},
													},
												} ) )
											}
											className="client-checkbox"
										/>
									}
									label={
										<Typography>
											{ t(
												'client.moderation_fail_closed'
											) }
										</Typography>
									}
									className="client-form-control-label client-config-label"
								/>
								<Typography
									variant="caption"
									color="textSecondary"
									display="block"
								>
									{ t(
										'client.moderation_fail_closed_help'
									) }
								</Typography>
								{ /* Port addition (D144, plan specs/frontend-moderation.md §3.2): moderators keep
                                    moderation from the comment thread while AI moderation is on. In cloud mode the
                                    cloud moderates and its /config has no such switch. */ }
								<FormControlLabel
									sx={ { mt: 2 } }
									control={
										<Checkbox
											checked={
												! cloud &&
												moderationConfig.threadModeration ===
													true
											}
											disabled={ cloud }
											inputProps={ {
												'data-testid':
													'qlc-settings-thread-moderation',
											} }
											onChange={ ( e ) =>
												setConfig( ( prev ) => ( {
													...prev,
													config: {
														...prev.config,
														moderation: {
															...prev.config
																.moderation,
															threadModeration:
																e.target
																	.checked,
														},
													},
												} ) )
											}
											className="client-checkbox"
										/>
									}
									label={
										<Typography>
											{ t( 'client.moderation_thread' ) }
										</Typography>
									}
									className="client-form-control-label client-config-label"
								/>
								<Typography
									variant="caption"
									color="textSecondary"
									display="block"
								>
									{ t(
										cloud
											? 'client.moderation_thread_cloud'
											: 'client.moderation_thread_help'
									) }
								</Typography>
							</Box>
						) }

						{ moderationTab === 1 && (
							<Box>
								<TextField
									label={ t( 'client.moderation_prompt' ) }
									fullWidth
									variant="outlined"
									size="small"
									multiline
									rows={ 10 }
									value={
										moderationConfig.prompt ||
										DEFAULT_CONFIGS[
											moderationConfig.provider
										]?.prompt ||
										''
									}
									onChange={ ( e ) =>
										handlePromptChange( e.target.value )
									}
									error={
										isFormSubmitted &&
										isModerationPromptInvalid
									}
									helperText={
										isFormSubmitted &&
										isModerationPromptInvalid
											? ! moderationConfig.prompt?.trim()
												? t(
														'client.moderation_prompt_required'
													)
												: t(
														'client.prompt_max_length',
														{
															max: MAX_PROMPT_LENGTH,
														}
													)
											: t(
													'client.moderation_prompt_instructions'
												)
									}
									inputProps={ {
										maxLength: MAX_PROMPT_LENGTH,
									} }
								/>
								<Typography
									variant="caption"
									color={
										moderationConfig.prompt?.length >
										MAX_PROMPT_LENGTH
											? 'error'
											: 'textSecondary'
									}
									align="right"
									display="block"
								>
									{ moderationConfig.prompt?.length || 0 }/
									{ MAX_PROMPT_LENGTH }
								</Typography>

								<Button
									variant="outlined"
									onClick={ handleTestModeration }
									sx={ { mt: 2 } }
									disabled={
										! moderationConfig.enabled || isTesting
									}
								>
									{ t( 'client.test_moderation' ) }
								</Button>
							</Box>
						) }

						{ moderationTab === 2 && (
							<Box>
								<Typography variant="body2" sx={ { mb: 1 } }>
									{ t( 'client.config_json' ) }
								</Typography>
								<TextField
									fullWidth
									multiline
									rows={ 10 }
									variant="outlined"
									value={ stringifyConfigJson() }
									onChange={ ( e ) =>
										handleConfigJsonChange( e.target.value )
									}
									error={ jsonError }
									helperText={
										jsonError
											? t( 'client.invalid_json_format' )
											: t( 'client.config_json_help' )
									}
									sx={ {
										'& .MuiInputBase-root': {
											fontFamily: 'monospace',
											fontSize: '0.875rem',
										},
									} }
								/>
							</Box>
						) }
					</Box>
				</Box>
			</Grid>

			<Dialog
				open={ openTestDialog }
				onClose={ handleTestDialogClose }
				aria-labelledby="test-moderation-dialog-title"
				maxWidth="md"
				sx={ {
					'& .MuiDialog-paper': {
						width: '80%',
						maxWidth: 800,
						padding: 2,
					},
				} }
			>
				<DialogTitle id="test-moderation-dialog-title">
					{ t( 'client.test_moderation' ) }
				</DialogTitle>
				<DialogContent>
					<DialogContentText>
						{ t( 'client.test_comment_input' ) }
					</DialogContentText>
					<TextField
						// The dialog opens to type the comment (WAI-ARIA dialog pattern: focus its first field).
						// eslint-disable-next-line jsx-a11y/no-autofocus
						autoFocus
						margin="dense"
						label={ t( 'client.test_comment_input' ) }
						placeholder={ t( 'client.test_comment_placeholder' ) }
						fullWidth
						multiline
						rows={ 10 }
						value={ testComment }
						onChange={ ( e ) => {
							setTestComment( e.target.value );
							setTestCommentError( '' );
						} }
						error={ !! testCommentError }
						helperText={ testCommentError }
						variant="outlined"
					/>
				</DialogContent>
				<DialogActions>
					<Button
						onClick={ handleTestDialogClose }
						className="client-swal-cancel-button"
						disabled={ isTesting }
					>
						{ t( 'client.cancel' ) }
					</Button>
					<Button
						onClick={ handleTestCommentSubmit }
						variant="contained"
						className="client-swal-confirm-button"
						disabled={ isTesting || ! testComment.trim() }
					>
						{ isTesting ? (
							<>
								<CircularProgress
									size={ 24 }
									sx={ { color: 'white', mr: 1 } }
								/>
								{ t( 'client.testing' ) }
							</>
						) : (
							t( 'client.test' )
						) }
					</Button>
				</DialogActions>
			</Dialog>

			<Dialog
				open={ openResultDialog }
				onClose={ handleResultDialogClose }
				aria-labelledby="moderation-result-dialog-title"
				sx={ { '& .MuiDialog-paper': { padding: 2 } } }
			>
				<DialogTitle id="moderation-result-dialog-title">
					{ t( 'client.test_result' ) }
				</DialogTitle>
				<DialogContent>
					<Box sx={ { textAlign: 'left' } }>
						<Typography>
							<strong>{ t( 'client.comment_approved' ) }:</strong>{ ' ' }
							{ moderationResult.isApproved ? '✅ Yes' : '❌ No' }
						</Typography>
						<Typography sx={ { mt: 1 } }>
							<strong>
								{ t( 'client.moderation_response' ) }:
							</strong>
						</Typography>
						<Box
							sx={ {
								bgcolor: 'action.hover',
								padding: 1,
								borderRadius: 1,
								mt: 1,
							} }
						>
							<Typography>{ moderationResult.reason }</Typography>
						</Box>
					</Box>
				</DialogContent>
				<DialogActions>
					<Button
						onClick={ handleResultDialogClose }
						variant="contained"
						className="client-swal-confirm-button"
					>
						{ t( 'client.close' ) }
					</Button>
				</DialogActions>
			</Dialog>
		</Grid>
	);
};

export default CommentsConfig;
