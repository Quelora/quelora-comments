/**
 * Settings → Toxicity: the address and key of the scoring service, the per-metric thresholds and a live test of the
 * unsaved settings (admin route S5). Ported from quelora-dashboard (src/components/Client/ToxicityConfig.jsx).
 *
 * Port changes: the thresholds' traffic-light colors are WordPress's notice green, yellow and red (decision D79),
 * not MUI's palette; the Advanced tab, a raw editor of `configJson`, is gone (decision D56): the scorer sends its own
 * attributes and reads `configJson` only in the legacy flat configuration, so the field changed nothing. A stored
 * `configJson` is kept as it is (docs/settings-wiring.md). There is no provider to choose: Google ended the Perspective
 * API on 2026-12-31, and Detoxifi, a service the site runs or chooses itself, is the one left.
 *
 * SPDX-License-Identifier: MIT
 */
/* eslint-disable no-nested-ternary -- The dashboard's helper texts, kept as written (ported code). */
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Box,
	FormControlLabel,
	Checkbox,
	TextField,
	InputAdornment,
	IconButton,
	Typography,
	Grid,
	Tabs,
	Tab,
	Button,
	CircularProgress,
	Paper,
	LinearProgress,
	Alert,
	Chip,
	useTheme,
} from '@mui/material';
import Slider from '@mui/material/Slider';
import {
	Visibility,
	VisibilityOff,
	Lock as LockIcon,
	CheckCircle as CheckCircleIcon,
	Cancel as CancelIcon,
	HelpOutline as HelpIcon,
} from '@mui/icons-material';
import CustomTextField from '../Common/CustomTextField';
import { afterUrlChange } from './secretMask';
import { testToxicity } from '../../api/toxicity';
import { getBootstrap } from '../../platform/bootstrap';
import { siteLanguage } from '../../platform/site';

/**
 * @typedef {Object} ToxicityTestResult
 * @property {boolean|null} isPolite - Server-side verdict: true if no threshold was breached.
 * @property {Object}       scores   - Normalized per-metric scores from the provider.
 */

/** The scoring service: the site runs or chooses a Detoxifi service and sets its address. */
const PROVIDER = 'Detoxifi';

/** An example address, shown in the empty field. */
const URL_PLACEHOLDER = 'http://quelora-ml-detoxify:8000/moderate';

/**
 * ToxicityConfig component.
 *
 * Manages the toxicity sub-system configuration surface inside the Advanced
 * tab of ConfigDialog.  The component is divided into two inner tabs:
 *
 * - **General**    — endpoint and API key.
 * - **Thresholds** — per-metric sliders + live test panel.
 *
 * ### Bug fix (isPolite verdict)
 * The previous implementation stored only `response.scores` in local state,
 * silently discarding `response.isPolite`.  The test result panel therefore
 * had no way to surface the server's final blocking decision.  This version
 * stores the complete `{ isPolite, scores }` shape and renders a dedicated
 * verdict banner above the per-metric breakdown.
 *
 * @param {Object}                                                props
 * @param {Object}                                                props.config          - Global client configuration object.
 * @param {(next: Object|((previous: Object) => Object)) => void} props.setConfig       - Config state setter.
 * @param {boolean}                                               props.isFormSubmitted - Validation trigger flag.
 * @return {Element} The panel.
 */
const ToxicityConfig = ( { config, setConfig, isFormSubmitted } ) => {
	const { t } = useTranslation();
	const notice = useTheme().wp.notice;

	const [ toxicityTab, setToxicityTab ] = useState( 0 );
	const [ showApiKeys, setShowApiKeys ] = useState( {} );
	const [ toxicityTestComment, setToxicityTestComment ] = useState( '' );
	const [ isTestingToxicity, setIsTestingToxicity ] = useState( false );

	/**
	 * Stores the full server response shape so both `isPolite` and `scores`
	 * are available to the results panel.
	 *
	 * @type {[ToxicityTestResult|null, (result: ToxicityTestResult|null) => void]}
	 */
	const [ toxicityTestResult, setToxicityTestResult ] = useState( null );
	const [ toxicityTestError, setToxicityTestError ] = useState( '' );
	/** Providers whose stored key was dropped by a new URL (finding S-12). */
	const [ retypeKey, setRetypeKey ] = useState( {} );

	const MAX_API_KEY_LENGTH = 250;
	const DEFAULT_TOXICITY_THRESHOLD = 0.8;

	/** @type {Array<{key: string, labelKey: string, helpKey: string}>} */
	const toxicityMetrics = [
		{
			key: 'toxicity',
			labelKey: 'client.toxicity_metric_toxicity',
			helpKey: 'client.toxicity_metric_toxicity_help',
		},
		{
			key: 'severe_toxicity',
			labelKey: 'client.toxicity_metric_severe',
			helpKey: 'client.toxicity_metric_severe_help',
		},
		{
			key: 'obscene',
			labelKey: 'client.toxicity_metric_obscene',
			helpKey: 'client.toxicity_metric_obscene_help',
		},
		{
			key: 'threat',
			labelKey: 'client.toxicity_metric_threat',
			helpKey: 'client.toxicity_metric_threat_help',
		},
		{
			key: 'insult',
			labelKey: 'client.toxicity_metric_insult',
			helpKey: 'client.toxicity_metric_insult_help',
		},
		{
			key: 'identity_attack',
			labelKey: 'client.toxicity_metric_identity',
			helpKey: 'client.toxicity_metric_identity_help',
		},
	];

	/**
	 * Maps a threshold value to a traffic-light color.
	 * High threshold (≥ 0.8) = permissive = green.
	 * Mid threshold  (≥ 0.5) = moderate  = yellow.
	 * Low threshold  (< 0.5) = strict    = red.
	 *
	 * @param {number} value - Threshold value in [0, 1].
	 * @return {string} A CSS color string.
	 */
	const getThresholdColor = ( value ) => {
		if ( value >= 0.8 ) {
			return notice.success;
		}
		if ( value >= 0.5 ) {
			return notice.warning;
		}
		return notice.error;
	};

	/**
	 * Toggles visibility of the API key field of the service.
	 */
	const toggleShowApiKey = () => {
		setShowApiKeys( ( prev ) => ( {
			...prev,
			toxicity: ! prev.toxicity,
		} ) );
	};

	/**
	 * Handles API key input, enforcing the maximum character length.
	 *
	 * @param {string} value - The new API key string.
	 */
	const handleApiKeyChange = ( value ) => {
		if ( value.length > MAX_API_KEY_LENGTH ) {
			return;
		}
		setConfig( ( prev ) => {
			return {
				...prev,
				config: {
					...prev.config,
					toxicity: {
						...prev.config.toxicity,
						providerDetails: {
							...prev.config.toxicity?.providerDetails,
							[ PROVIDER ]: {
								...prev.config.toxicity?.providerDetails?.[
									PROVIDER
								],
								apiKey: value,
							},
						},
					},
				},
			};
		} );
	};

	/**
	 * Handles custom endpoint URL overrides per provider.
	 *
	 * @param {string} value - The new endpoint URL string.
	 */
	const handleToxicityUrlChange = ( value ) => {
		setConfig( ( prev ) => {
			// Plugin change (finding S-12): a stored key is not sent to a new URL, so a masked key is cleared and
			// its field asks for the key again.
			const { entry, cleared } = afterUrlChange( {
				...prev.config.toxicity?.providerDetails?.[ PROVIDER ],
				url: value,
			} );
			if ( cleared ) {
				setRetypeKey( ( previous ) => ( {
					...previous,
					[ PROVIDER ]: true,
				} ) );
			}
			return {
				...prev,
				config: {
					...prev.config,
					toxicity: {
						...prev.config.toxicity,
						providerDetails: {
							...prev.config.toxicity?.providerDetails,
							[ PROVIDER ]: entry,
						},
					},
				},
			};
		} );
	};

	/**
	 * Updates a single threshold value by metric key.
	 *
	 * @param {string} metric   - The metric key (e.g. 'toxicity', 'insult').
	 * @param {number} newValue - The new threshold in [0.1, 1.0].
	 */
	const handleThresholdChange = ( metric, newValue ) => {
		setConfig( ( prev ) => ( {
			...prev,
			config: {
				...prev.config,
				toxicity: {
					...prev.config.toxicity,
					thresholds: {
						...prev.config.toxicity?.thresholds,
						[ metric ]: newValue,
					},
				},
			},
		} ) );
	};

	/**
	 * Executes a live toxicity test against the backend using the current
	 * unsaved configuration payload.
	 *
	 * Stores the complete `{ isPolite, scores }` response shape so the
	 * results panel can render both the per-metric breakdown and the final
	 * server-side blocking verdict.
	 *
	 * @async
	 * @return {Promise<void>}
	 */
	const handleTestToxicity = async () => {
		if ( ! toxicityTestComment.trim() ) {
			return;
		}

		setIsTestingToxicity( true );
		setToxicityTestError( '' );
		setToxicityTestResult( null );

		try {
			const payload = config.config.toxicity;

			// Port change: the site's language, not a fixed 'es'; the API module sends the site's cid.
			const response = await testToxicity(
				config.cid,
				toxicityTestComment,
				payload,
				siteLanguage( getBootstrap() )
			);

			if ( response && response.scores ) {
				setToxicityTestResult( {
					isPolite: response.isPolite ?? null,
					scores: response.scores,
				} );
			} else {
				setToxicityTestError( t( 'client.test_failed' ) );
			}
		} catch ( error ) {
			const errorMsg =
				error.message || error.error || t( 'client.error' );
			setToxicityTestError( errorMsg );
		} finally {
			setIsTestingToxicity( false );
		}
	};

	const toxicityConfig = config.config.toxicity || {};
	const currentProviderDetails = toxicityConfig.providerDetails?.[
		PROVIDER
	] || { apiKey: '', url: '' };
	const toxicityThresholds = toxicityConfig.thresholds || {};

	const isToxicityInvalid =
		! currentProviderDetails.apiKey?.trim() &&
		! currentProviderDetails.url?.trim();

	return (
		<Box className="client-config-details">
			<Tabs
				value={ toxicityTab }
				onChange={ ( e, val ) => setToxicityTab( val ) }
				variant="fullWidth"
				className="client-sub-tabs"
				sx={ { mb: 3 } }
			>
				<Tab label={ t( 'client.general' ) } />
				<Tab label={ t( 'client.toxicity_thresholds' ) } />
			</Tabs>

			{ /* ── Tab 0: General ──────────────────────────────────────────── */ }
			{ toxicityTab === 0 && (
				<Box>
					<Alert severity="info" sx={ { mb: 2 } }>
						{ t( 'client.toxicity_detoxifi_url_instructions' ) }
					</Alert>

					{ /* Port change: `size={12}`, the full-width rows the dashboard showed, in place of the legacy
                        `item xs md` props, which MUI 7's grid ignores (C5). */ }
					<Grid container spacing={ 2 }>
						<Grid size={ 12 }>
							{ /*
							 * The placeholder doubles as a copyable default URL.
							 * When the field is empty, users can read the canonical
							 * endpoint without having to look it up externally.
							 */ }
							<CustomTextField
								label={ t( 'client.api_url_override' ) }
								fullWidth
								variant="outlined"
								value={ currentProviderDetails.url || '' }
								onChange={ ( e ) =>
									handleToxicityUrlChange( e.target.value )
								}
								placeholder={ URL_PLACEHOLDER }
								helperText={ t(
									'client.api_url_override_help'
								) }
							/>
						</Grid>

						<Grid size={ 12 }>
							<CustomTextField
								label={ t( 'client.api_key' ) }
								fullWidth
								variant="outlined"
								value={ currentProviderDetails.apiKey || '' }
								onChange={ ( e ) =>
									handleApiKeyChange( e.target.value )
								}
								error={ isFormSubmitted && isToxicityInvalid }
								helperText={
									( isFormSubmitted &&
										isToxicityInvalid &&
										t(
											'client.toxicity_credentials_required'
										) ) ||
									( retypeKey[ PROVIDER ] &&
										! currentProviderDetails.apiKey &&
										t( 'admin.settings.secret_retype' ) ) ||
									t( 'client.toxicity_api_key_help' )
								}
								type={
									showApiKeys.toxicity ? 'text' : 'password'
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
													showApiKeys.toxicity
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
												{ showApiKeys.toxicity ? (
													<VisibilityOff />
												) : (
													<Visibility />
												) }
											</IconButton>
										</InputAdornment>
									),
								} }
								inputProps={ { maxLength: MAX_API_KEY_LENGTH } }
							/>
						</Grid>
					</Grid>

					<FormControlLabel
						control={
							<Checkbox
								checked={ toxicityConfig.enabled || false }
								onChange={ ( e ) =>
									setConfig( ( prev ) => ( {
										...prev,
										config: {
											...prev.config,
											toxicity: {
												...prev.config.toxicity,
												enabled: e.target.checked,
											},
										},
									} ) )
								}
								className="client-checkbox"
							/>
						}
						label={
							<Typography>
								{ t( 'client.toxicity_enabled' ) }
							</Typography>
						}
						sx={ { mt: 2 } }
					/>
				</Box>
			) }

			{ /* ── Tab 1: Thresholds & Testing ─────────────────────────────── */ }
			{ toxicityTab === 1 && (
				<Box sx={ { mt: 1 } }>
					<Box
						sx={ {
							display: 'flex',
							flexDirection: { xs: 'column', md: 'row' },
							gap: 4,
						} }
					>
						{ /* Left column — threshold sliders */ }
						<Box sx={ { flex: 1, minWidth: 0 } }>
							<Typography
								variant="subtitle1"
								sx={ { fontWeight: 'bold', mb: 1 } }
							>
								{ t( 'client.toxicity_thresholds' ) }
							</Typography>
							<Typography
								variant="body2"
								color="textSecondary"
								sx={ { mb: 4 } }
							>
								{ t( 'client.toxicity_thresholds_help' ) }
							</Typography>

							<Box
								sx={ {
									display: 'flex',
									flexDirection: 'column',
									gap: 4,
								} }
							>
								{ toxicityMetrics.map( ( metric ) => {
									const thresholdValue =
										toxicityThresholds[ metric.key ] ??
										DEFAULT_TOXICITY_THRESHOLD;
									const thresholdColor =
										getThresholdColor( thresholdValue );

									return (
										<Box key={ metric.key }>
											<Box
												sx={ {
													display: 'flex',
													alignItems: 'center',
													justifyContent:
														'space-between',
													mb: 0.5,
												} }
											>
												<Typography
													variant="body2"
													sx={ { fontWeight: 600 } }
												>
													{ t( metric.labelKey ) } (
													{ thresholdValue.toFixed(
														2
													) }
													)
												</Typography>
											</Box>
											<Typography
												variant="caption"
												color="textSecondary"
												sx={ {
													display: 'block',
													mb: 1,
													lineHeight: 1.3,
												} }
											>
												{ t( metric.helpKey ) }
											</Typography>
											<Box
												sx={ {
													display: 'flex',
													alignItems: 'center',
												} }
											>
												<Slider
													value={ thresholdValue }
													onChange={ ( e, val ) =>
														handleThresholdChange(
															metric.key,
															val
														)
													}
													step={ 0.01 }
													min={ 0.1 }
													max={ 1.0 }
													valueLabelDisplay="auto"
													sx={ {
														mr: 2,
														flexGrow: 1,
														'& .MuiSlider-thumb': {
															border: `2px solid ${ thresholdColor }`,
														},
														'& .MuiSlider-track': {
															backgroundColor:
																thresholdColor,
															borderColor:
																thresholdColor,
														},
													} }
												/>
												<Box
													sx={ {
														width: 12,
														height: 12,
														borderRadius: '50%',
														bgcolor: thresholdColor,
														flexShrink: 0,
													} }
													title={ t(
														'client.threshold_security_indicator'
													) }
												/>
											</Box>
										</Box>
									);
								} ) }
							</Box>
						</Box>

						{ /* Right column — live test panel */ }
						<Box sx={ { flex: 1, minWidth: 0 } }>
							{ /* Port change: below wp-admin's fixed admin bar (32px) now that the section is part of the page. */ }
							<Box sx={ { position: 'sticky', top: 48 } }>
								<Typography
									variant="subtitle1"
									sx={ { fontWeight: 'bold', mb: 1 } }
								>
									{ t( 'client.test_toxicity_title' ) }
								</Typography>
								<Typography
									variant="body2"
									color="textSecondary"
									sx={ { mb: 3 } }
								>
									{ t( 'client.test_toxicity_help' ) }
								</Typography>

								<TextField
									fullWidth
									multiline
									rows={ 4 }
									variant="outlined"
									placeholder={ t(
										'client.test_comment_placeholder'
									) }
									value={ toxicityTestComment }
									onChange={ ( e ) => {
										setToxicityTestComment(
											e.target.value
										);
										setToxicityTestError( '' );
									} }
									sx={ { mb: 2 } }
									error={ !! toxicityTestError }
									helperText={ toxicityTestError }
								/>

								<Button
									variant="contained"
									onClick={ handleTestToxicity }
									disabled={
										isTestingToxicity ||
										! toxicityTestComment.trim() ||
										! toxicityConfig.enabled
									}
									fullWidth
									sx={ { mb: 4, height: 48 } }
								>
									{ isTestingToxicity ? (
										<CircularProgress
											size={ 24 }
											sx={ { color: 'white' } }
										/>
									) : (
										t( 'client.test_toxicity_button' )
									) }
								</Button>

								{ toxicityTestResult && (
									<Paper
										variant="outlined"
										sx={ { p: 2, borderRadius: 2 } }
									>
										{ /* ── Final verdict banner ── */ }
										{ toxicityTestResult.isPolite ===
										null ? (
											<Alert
												severity="warning"
												icon={ <HelpIcon /> }
												sx={ { mb: 2 } }
											>
												{ t(
													'client.test_verdict_unavailable'
												) }
											</Alert>
										) : toxicityTestResult.isPolite ? (
											<Alert
												severity="success"
												icon={ <CheckCircleIcon /> }
												sx={ { mb: 2 } }
											>
												<Box
													sx={ {
														display: 'flex',
														alignItems: 'center',
														gap: 1,
													} }
												>
													{ t(
														'client.test_verdict_polite'
													) }
													<Chip
														label={ t(
															'client.test_verdict_polite_chip'
														) }
														color="success"
														size="small"
														variant="outlined"
													/>
												</Box>
											</Alert>
										) : (
											<Alert
												severity="error"
												icon={ <CancelIcon /> }
												sx={ { mb: 2 } }
											>
												<Box
													sx={ {
														display: 'flex',
														alignItems: 'center',
														gap: 1,
													} }
												>
													{ t(
														'client.test_verdict_toxic'
													) }
													<Chip
														label={ t(
															'client.test_verdict_toxic_chip'
														) }
														color="error"
														size="small"
														variant="outlined"
													/>
												</Box>
											</Alert>
										) }

										{ /* ── Per-metric breakdown ── */ }
										<Typography
											variant="subtitle2"
											sx={ { mb: 2, fontWeight: 'bold' } }
										>
											{ t( 'client.test_results' ) }
										</Typography>

										{ toxicityMetrics.map( ( metric ) => {
											const score =
												toxicityTestResult.scores[
													metric.key
												] || 0;
											const currentThreshold =
												toxicityThresholds[
													metric.key
												] ?? DEFAULT_TOXICITY_THRESHOLD;
											const isViolation =
												score >= currentThreshold;

											return (
												<Box
													key={ `res-${ metric.key }` }
													sx={ { mb: 2 } }
												>
													<Box
														sx={ {
															display: 'flex',
															justifyContent:
																'space-between',
															mb: 0.5,
														} }
													>
														<Typography
															variant="body2"
															color={
																isViolation
																	? 'error.main'
																	: 'textPrimary'
															}
															sx={ {
																fontWeight:
																	isViolation
																		? 600
																		: 400,
															} }
														>
															{ t(
																metric.labelKey
															) }
														</Typography>
														<Typography
															variant="body2"
															color={
																isViolation
																	? 'error.main'
																	: 'textSecondary'
															}
															sx={ {
																fontWeight:
																	isViolation
																		? 600
																		: 400,
															} }
														>
															{ (
																score * 100
															).toFixed( 1 ) }
															%{ ' ' }
															{ isViolation &&
																`(> ${ ( currentThreshold * 100 ).toFixed( 0 ) }%)` }
														</Typography>
													</Box>
													<LinearProgress
														variant="determinate"
														value={ score * 100 }
														color={
															isViolation
																? 'error'
																: 'success'
														}
														sx={ {
															height: 6,
															borderRadius: 3,
															bgcolor: 'divider',
														} }
													/>
												</Box>
											);
										} ) }
									</Paper>
								) }
							</Box>
						</Box>
					</Box>
				</Box>
			) }
		</Box>
	);
};

export default ToxicityConfig;
