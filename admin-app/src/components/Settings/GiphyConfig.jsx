/**
 * Settings → GIF: the public GIF switch (`postConfig.comments.allowGif`) and the Giphy key and URLs. Ported from
 * quelora-dashboard (src/components/Client/GiphyConfig.jsx), unchanged: the settings panel now passes it the
 * server's field errors (`fieldErrors`, `onClearFieldError`), which the dashboard's dialog dropped (C10).
 *
 * SPDX-License-Identifier: MIT
 */
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Box,
	FormControlLabel,
	Checkbox,
	Typography,
	Alert,
	InputAdornment,
	IconButton,
	Divider,
	Link,
} from '@mui/material';
import {
	Visibility,
	VisibilityOff,
	Lock as LockIcon,
} from '@mui/icons-material';
import CustomTextField from '../Common/CustomTextField';
import { afterUrlChange } from './secretMask';

/**
 * Configuration panel for Giphy integration.
 *
 * Manages two distinct slices of client state:
 * - `config.config.giphy`      — API credentials (apiKey, searchUrl, trendingUrl).
 *                                The apiKey is stored encrypted (pre-save hook in Client.js).
 * - `config.postConfig.comments.allowGif` — public toggle surfaced in QUELORA_CONFIG.
 *
 * Rendered as an Advanced tab of the settings panel.
 *
 * @param {Object}                                                props
 * @param {Object}                                                props.config              The settings form (useSiteConfig).
 * @param {(next: Object|((previous: Object) => Object)) => void} props.setConfig           Its setter.
 * @param {Object<string, string>}                                [props.fieldErrors]       Server-side field errors keyed by field name.
 * @param {(field: string) => void}                               [props.onClearFieldError] Clears one field error when the user edits it.
 * @return {Element} The panel.
 */
const GiphyConfig = ( {
	config,
	setConfig,
	fieldErrors = {},
	onClearFieldError,
} ) => {
	const { t } = useTranslation();
	const [ showApiKey, setShowApiKey ] = useState( false );
	/** Whether a new URL dropped the stored key (finding S-12). */
	const [ retypeKey, setRetypeKey ] = useState( false );

	const giphyConfig = config.config?.giphy || {};
	const allowGif = config.postConfig?.comments?.allowGif ?? false;

	const handleGiphyFieldChange = ( field, value ) => {
		onClearFieldError?.( field );
		setConfig( ( prev ) => {
			let giphy = { ...prev.config.giphy, [ field ]: value };
			// Plugin change (finding S-12): a stored key is not sent to a new URL, so a masked key is cleared and its
			// field asks for the key again.
			if ( field === 'searchUrl' || field === 'trendingUrl' ) {
				const { entry, cleared } = afterUrlChange( giphy );
				giphy = entry;
				if ( cleared ) {
					setRetypeKey( true );
				}
			}
			return { ...prev, config: { ...prev.config, giphy } };
		} );
	};

	const handleAllowGifChange = ( checked ) => {
		setConfig( ( prev ) => ( {
			...prev,
			postConfig: {
				...prev.postConfig,
				comments: { ...prev.postConfig?.comments, allowGif: checked },
			},
		} ) );
	};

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
				{ t( 'client.giphy_config' ) }
			</Typography>

			<Alert severity="info" sx={ { mb: 2 } }>
				{ t( 'client.giphy_get_key_instructions' ) }{ ' ' }
				<Link
					href="https://developers.giphy.com"
					target="_blank"
					rel="noopener noreferrer"
				>
					developers.giphy.com
				</Link>
			</Alert>

			<Box className="client-config-details">
				<FormControlLabel
					control={
						<Checkbox
							checked={ allowGif }
							onChange={ ( e ) =>
								handleAllowGifChange( e.target.checked )
							}
							className="client-checkbox"
						/>
					}
					label={
						<Typography>
							{ t( 'client.giphy_enable_gif_label' ) }
						</Typography>
					}
					className="client-form-control-label"
				/>

				{ allowGif && (
					<Box sx={ { mt: 2 } }>
						<Divider sx={ { mb: 2 } } />

						<CustomTextField
							label={ t( 'client.giphy_api_key' ) }
							fullWidth
							value={ giphyConfig.apiKey || '' }
							onChange={ ( e ) =>
								handleGiphyFieldChange(
									'apiKey',
									e.target.value
								)
							}
							type={ showApiKey ? 'text' : 'password' }
							error={ !! fieldErrors.apiKey }
							helperText={
								fieldErrors.apiKey ||
								( retypeKey &&
									! giphyConfig.apiKey &&
									t( 'admin.settings.secret_retype' ) ) ||
								t( 'client.giphy_api_key_help' )
							}
							inputProps={ { maxLength: 255 } }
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
												showApiKey
													? t( 'admin.hide_secret' )
													: t( 'admin.show_secret' )
											}
											onClick={ () =>
												setShowApiKey( ( p ) => ! p )
											}
											edge="end"
										>
											{ showApiKey ? (
												<VisibilityOff />
											) : (
												<Visibility />
											) }
										</IconButton>
									</InputAdornment>
								),
							} }
						/>

						<CustomTextField
							label={ t( 'client.giphy_search_url' ) }
							fullWidth
							value={ giphyConfig.searchUrl || '' }
							onChange={ ( e ) =>
								handleGiphyFieldChange(
									'searchUrl',
									e.target.value
								)
							}
							error={ !! fieldErrors.searchUrl }
							helperText={
								fieldErrors.searchUrl ||
								t( 'client.giphy_search_url_help' )
							}
							inputProps={ { maxLength: 500 } }
							sx={ { mt: 2 } }
						/>

						<CustomTextField
							label={ t( 'client.giphy_trending_url' ) }
							fullWidth
							value={ giphyConfig.trendingUrl || '' }
							onChange={ ( e ) =>
								handleGiphyFieldChange(
									'trendingUrl',
									e.target.value
								)
							}
							error={ !! fieldErrors.trendingUrl }
							helperText={
								fieldErrors.trendingUrl ||
								t( 'client.giphy_trending_url_help' )
							}
							inputProps={ { maxLength: 500 } }
							sx={ { mt: 2 } }
						/>
					</Box>
				) }
			</Box>
		</Box>
	);
};

export default GiphyConfig;
