/**
 * Settings → CAPTCHA: Cloudflare Turnstile or Google reCAPTCHA v3, with the site key and the secret key. Ported from
 * quelora-dashboard (src/components/Client/CaptchaConfig.jsx).
 *
 * Port change: reCAPTCHA is the classic v3 (decision D29), which verifies with a secret key like Turnstile, so the
 * secret key field serves both providers and the reCAPTCHA Enterprise credentials JSON field is gone.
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
	FormControl,
	InputLabel,
	Select,
	MenuItem,
	InputAdornment,
	IconButton,
	Typography,
} from '@mui/material';
import {
	Visibility,
	VisibilityOff,
	Lock as LockIcon,
} from '@mui/icons-material';
import CustomTextField from '../Common/CustomTextField';

/**
 * @param {Object}                                                props
 * @param {Object}                                                props.config          The settings form (useSiteConfig).
 * @param {(next: Object|((previous: Object) => Object)) => void} props.setConfig       Its setter.
 * @param {boolean}                                               props.isFormSubmitted Whether a save was tried, to show the field errors.
 * @return {Element} The panel.
 */
const CaptchaConfig = ( { config, setConfig, isFormSubmitted } ) => {
	const { t } = useTranslation();
	const [ showApiKeys, setShowApiKeys ] = useState( {} );

	const MAX_API_KEY_LENGTH = 250;

	const DEFAULT_CONFIGS = {
		turnstile: {
			siteKey: '',
			secretKey: '',
			enabled: false,
			provider: 'turnstile',
		},
		recaptcha: {
			siteKey: '',
			secretKey: '',
			enabled: false,
			provider: 'recaptcha',
		},
	};

	const toggleShowApiKey = ( field ) => {
		setShowApiKeys( ( prev ) => ( {
			...prev,
			[ field ]: ! prev[ field ],
		} ) );
	};

	const handleProviderChange = ( provider ) => {
		const defaultConfig = DEFAULT_CONFIGS[ provider ] || {};
		setConfig( ( prev ) => ( {
			...prev,
			config: {
				...prev.config,
				captcha: {
					...defaultConfig,
					...prev.config.captcha,
					provider,
					enabled: prev.config.captcha?.enabled || false,
				},
			},
		} ) );
	};

	const handleApiKeyChange = ( field, value ) => {
		if ( value.length <= MAX_API_KEY_LENGTH ) {
			setConfig( ( prev ) => ( {
				...prev,
				config: {
					...prev.config,
					captcha: {
						...prev.config.captcha,
						[ field ]: value,
					},
				},
			} ) );
		}
	};

	const isSiteKeyInvalid =
		! config.config.captcha?.siteKey?.trim() ||
		config.config.captcha?.siteKey?.length > MAX_API_KEY_LENGTH;
	const isSecretKeyInvalid =
		! config.config.captcha?.secretKey?.trim() ||
		config.config.captcha?.secretKey?.length > MAX_API_KEY_LENGTH;

	return (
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
				{ t( 'client.captcha_config' ) }
			</Typography>

			<Box className="client-config-details">
				<FormControlLabel
					control={
						<Checkbox
							checked={ config.config.captcha?.enabled || false }
							onChange={ ( e ) =>
								setConfig( ( prev ) => ( {
									...prev,
									config: {
										...prev.config,
										captcha: {
											...prev.config.captcha,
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
							{ t( 'client.captcha_enabled' ) }
						</Typography>
					}
					className="client-form-control-label"
				/>

				{ ( config.config.captcha?.enabled || false ) && (
					<>
						<FormControl
							fullWidth
							className="client-form-control"
							sx={ { mt: 2 } }
						>
							<InputLabel
								id="qlc-captcha-provider-label"
								className="client-input-label"
							>
								{ t( 'client.provider' ) }
							</InputLabel>
							<Select
								labelId="qlc-captcha-provider-label"
								label={ t( 'client.provider' ) }
								value={ config.config.captcha?.provider || '' }
								onChange={ ( e ) =>
									handleProviderChange( e.target.value )
								}
								size="small"
								className="client-select"
							>
								<MenuItem value="turnstile">
									Cloudflare Turnstile
								</MenuItem>
								<MenuItem value="recaptcha">
									Google reCAPTCHA v3
								</MenuItem>
							</Select>
						</FormControl>

						<Box sx={ { mt: 2 } }>
							<CustomTextField
								label={ t( 'client.captcha_site_key' ) }
								fullWidth
								variant="outlined"
								value={ config.config.captcha?.siteKey || '' }
								onChange={ ( e ) =>
									handleApiKeyChange(
										'siteKey',
										e.target.value
									)
								}
								error={ isFormSubmitted && isSiteKeyInvalid }
								helperText={
									isFormSubmitted && isSiteKeyInvalid
										? isSiteKeyInvalid &&
											! config.config.captcha?.siteKey?.trim()
											? t(
													'client.captcha_site_key_required'
												)
											: t( 'client.api_key_max_length', {
													max: MAX_API_KEY_LENGTH,
												} )
										: ''
								}
								inputProps={ { maxLength: MAX_API_KEY_LENGTH } }
								sx={ { mb: 2 } }
							/>
							<Typography
								variant="caption"
								color={
									config.config.captcha?.siteKey?.length >
									MAX_API_KEY_LENGTH
										? 'error'
										: 'textSecondary'
								}
								align="right"
								display="block"
								sx={ { mb: 2 } }
							>
								{ config.config.captcha?.siteKey?.length || 0 }/
								{ MAX_API_KEY_LENGTH }
							</Typography>

							{ /* Port change: classic reCAPTCHA v3 (decision D29) verifies with a secret key too. */ }
							<>
								<CustomTextField
									label={ t( 'client.captcha_secret_key' ) }
									fullWidth
									variant="outlined"
									value={
										config.config.captcha?.secretKey || ''
									}
									onChange={ ( e ) =>
										handleApiKeyChange(
											'secretKey',
											e.target.value
										)
									}
									error={
										isFormSubmitted && isSecretKeyInvalid
									}
									helperText={
										isFormSubmitted && isSecretKeyInvalid
											? isSecretKeyInvalid &&
												! config.config.captcha?.secretKey?.trim()
												? t(
														'client.captcha_secret_key_required'
													)
												: t(
														'client.api_key_max_length',
														{
															max: MAX_API_KEY_LENGTH,
														}
													)
											: ''
									}
									type={
										showApiKeys.secretKey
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
														showApiKeys.secretKey
															? t(
																	'admin.hide_secret'
																)
															: t(
																	'admin.show_secret'
																)
													}
													onClick={ () =>
														toggleShowApiKey(
															'secretKey'
														)
													}
													edge="end"
												>
													{ showApiKeys.secretKey ? (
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
										config.config.captcha?.secretKey
											?.length > MAX_API_KEY_LENGTH
											? 'error'
											: 'textSecondary'
									}
									align="right"
									display="block"
								>
									{ config.config.captcha?.secretKey
										?.length || 0 }
									/{ MAX_API_KEY_LENGTH }
								</Typography>
							</>
						</Box>
					</>
				) }
			</Box>
		</Box>
	);
};

export default CaptchaConfig;
