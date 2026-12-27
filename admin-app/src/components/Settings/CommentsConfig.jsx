/**
 * Settings → Moderation: the AI moderation of comments, its prompt and options, and a test of the unsaved settings
 * (admin route S4). Ported from quelora-dashboard (src/components/Client/CommentsConfig.jsx).
 *
 * The model is asked through WordPress's AI Client (WordPress.org review of 2026-12-27): the provider and its
 * credentials are set in Settings → Connectors, so the section has no provider and no key, and says whether the AI
 * Client can answer. In cloud mode Quelora Cloud moderates with the provider and key set there: the form leaves
 * `provider` and `apiKey` as they came.
 *
 * SPDX-License-Identifier: MIT
 */
import { useState, useEffect } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Alert,
	Box,
	FormControlLabel,
	Checkbox,
	Link,
	TextField,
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
import { fetchAiModerationState, moderation } from '../../api/moderation';
import { aiStateNotice, testOutcome } from './aiModerationState';
import { DEFAULT_OPTIONS, DEFAULT_PROMPT } from './moderationDefaults';
import { getBootstrap } from '../../platform/bootstrap';

/**
 * CommentsConfig Component
 * Manages the AI moderation settings exclusively.
 * Toxicity has been extracted to its own dedicated component.
 *
 * @param {Object}                                                props
 * @param {Object}                                                props.config
 * @param {(next: Object|((previous: Object) => Object)) => void} props.setConfig
 * @param {boolean}                                               props.isFormSubmitted
 */
const CommentsConfig = ( { config, setConfig, isFormSubmitted } ) => {
	const { t } = useTranslation();
	const [ moderationTab, setModerationTab ] = useState( 0 );
	const cloud = getBootstrap().mode === 'cloud';
	// Whether the AI Client can answer: `{state, connectorsUrl}`, null until the server says and where it fails.
	const [ aiClient, setAiClient ] = useState( null );
	const [ openTestDialog, setOpenTestDialog ] = useState( false );
	const [ testComment, setTestComment ] = useState( '' );
	const [ testCommentError, setTestCommentError ] = useState( '' );
	const [ openResultDialog, setOpenResultDialog ] = useState( false );
	const [ moderationResult, setModerationResult ] = useState( {
		isApproved: false,
		reason: '',
		unavailable: null,
	} );
	const [ jsonError, setJsonError ] = useState( false );
	const [ isTesting, setIsTesting ] = useState( false );

	const MAX_PROMPT_LENGTH = 5000;

	// The model parameters a module without any starts with. In cloud mode Quelora Cloud applies its own.
	useEffect( () => {
		const options = config.config.moderation?.configJson;
		if ( cloud || ( options && Object.keys( options ).length > 0 ) ) {
			return;
		}
		setConfig( ( prev ) => ( {
			...prev,
			config: {
				...prev.config,
				moderation: {
					...prev.config.moderation,
					configJson: { ...DEFAULT_OPTIONS },
				},
			},
		} ) );
	}, [ cloud, config.config.moderation?.configJson, setConfig ] );

	// In cloud mode the site's AI Client moderates nothing: its state is not asked for.
	useEffect( () => {
		if ( cloud ) {
			return undefined;
		}
		let current = true;
		fetchAiModerationState()
			.then( ( answer ) => current && setAiClient( answer ) )
			.catch( () => current && setAiClient( null ) );
		return () => {
			current = false;
		};
	}, [ cloud ] );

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
			const parsedValue =
				value.trim() === ''
					? { ...DEFAULT_OPTIONS }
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

	// Port addition (D24): the model has its own field; it writes `configJson.model`, the model the AI Client is
	// asked to prefer, and an empty field leaves the choice to the AI Client.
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

	const handleTestModeration = () => {
		setOpenTestDialog( true );
	};

	const handleTestCommentSubmit = async () => {
		if ( ! testComment.trim() ) {
			setTestCommentError( t( 'client.test_comment_required' ) );
			return;
		}

		setIsTesting( true );
		try {
			const response = await moderation( config.cid, testComment, {
				...config.config.moderation,
				prompt: config.config.moderation.prompt || DEFAULT_PROMPT,
				configJson: config.config.moderation.configJson || {
					...DEFAULT_OPTIONS,
				},
			} );

			setModerationResult(
				testOutcome( response, t( 'client.test_approved_default' ) )
			);
			setOpenTestDialog( false );
			setOpenResultDialog( true );
		} catch {
			setModerationResult( {
				isApproved: false,
				reason: t( 'client.test_moderation_error' ),
				unavailable: null,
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
		setModerationResult( {
			isApproved: false,
			reason: '',
			unavailable: null,
		} );
	};

	const stringifyConfigJson = () => {
		try {
			return JSON.stringify(
				config.config.moderation?.configJson || {},
				null,
				2
			);
		} catch {
			return '{}';
		}
	};

	const moderationConfig = config.config.moderation || {};
	const modelValue =
		typeof moderationConfig.configJson?.model === 'string'
			? moderationConfig.configJson.model
			: '';
	const aiNotice = aiStateNotice( aiClient?.state );
	const testNotice = aiStateNotice( moderationResult.unavailable );
	// An empty prompt is the default prompt, which the field shows and the server applies.
	const isModerationPromptInvalid =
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
								{ cloud ? (
									<Alert
										severity="info"
										sx={ { mb: 2 } }
										data-testid="qlc-settings-moderation-cloud"
									>
										{ t( 'client.moderation_ai_cloud' ) }
									</Alert>
								) : (
									<>
										<Typography
											variant="body2"
											color="text.secondary"
											sx={ { mb: 2 } }
										>
											{ t(
												'client.moderation_ai_intro'
											) }
										</Typography>
										{ aiNotice && (
											<Alert
												severity={ aiNotice.severity }
												sx={ { mb: 2 } }
												data-testid="qlc-settings-moderation-ai"
												data-state={ aiClient.state }
											>
												{ t( aiNotice.messageKey ) }
												{ aiNotice.unchecked &&
													moderationConfig.enabled && (
														<>
															{ ' ' }
															{ t(
																'client.moderation_ai_unchecked'
															) }
														</>
													) }
												{ aiNotice.connectors &&
													aiClient.connectorsUrl && (
														<>
															{ ' ' }
															<Link
																href={
																	aiClient.connectorsUrl
																}
															>
																{ t(
																	'client.moderation_ai_connectors'
																) }
															</Link>
														</>
													) }
											</Alert>
										) }
										<TextField
											label={ t(
												'client.moderation_model'
											) }
											fullWidth
											variant="outlined"
											size="small"
											value={ modelValue }
											onChange={ ( e ) =>
												handleModelChange(
													e.target.value.trim()
												)
											}
											helperText={ t(
												'client.moderation_model_help'
											) }
											inputProps={ { maxLength: 100 } }
											sx={ { mb: 2 } }
										/>
									</>
								) }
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
								{ /* Port addition (D24): what happens to a comment when the model gives no verdict
                                    (an error, a timeout, an unreadable answer). */ }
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
										DEFAULT_PROMPT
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
											? t( 'client.prompt_max_length', {
													max: MAX_PROMPT_LENGTH,
												} )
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
					{ /* Nothing was asked: the AI Client could not answer, so there is no verdict to show. */ }
					{ moderationResult.unavailable ? (
						<Alert
							severity="warning"
							data-testid="qlc-settings-moderation-test-unavailable"
						>
							{ testNotice
								? t( testNotice.messageKey )
								: moderationResult.reason }{ ' ' }
							{ t( 'client.moderation_ai_unchecked' ) }
						</Alert>
					) : (
						<Box sx={ { textAlign: 'left' } }>
							<Typography>
								<strong>
									{ t( 'client.comment_approved' ) }:
								</strong>{ ' ' }
								{ moderationResult.isApproved
									? '✅ Yes'
									: '❌ No' }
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
								<Typography>
									{ moderationResult.reason }
								</Typography>
							</Box>
						</Box>
					) }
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
