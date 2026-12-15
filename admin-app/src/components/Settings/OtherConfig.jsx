/**
 * Settings → Translation: the translation and language-detection services. Ported from quelora-dashboard
 * (src/components/Client/OtherConfig.jsx).
 *
 * Port changes: the Geolocation tab, its handlers and its test dialog are gone (decision D48); the remaining tabs
 * keep their values (0 and 2). Every provider listed is one the plugin implements (decision D56); language detection
 * also offers Google Translate, whose key detects as well as translates (decision D83).
 *
 * SPDX-License-Identifier: MIT
 */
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
	Tabs,
	Tab,
} from '@mui/material';
import {
	Visibility,
	VisibilityOff,
	Lock as LockIcon,
} from '@mui/icons-material';
import CustomTextField from '../Common/CustomTextField';

/**
 * @param {Object}                                                props
 * @param {Object}                                                props.config          The settings form
 *                                                                                      (useSiteConfig).
 * @param {(next: Object|((previous: Object) => Object)) => void} props.setConfig       Its setter.
 * @param {boolean}                                               props.isFormSubmitted Whether a save was
 *                                                                                      tried.
 * @return {Element} The panel.
 */
const OtherConfig = ( { config, setConfig, isFormSubmitted } ) => {
	const { t } = useTranslation();
	const [ showApiKeys, setShowApiKeys ] = useState( {} );
	const [ activeTab, setActiveTab ] = useState( 0 );

	const toggleShowApiKey = ( section ) => {
		setShowApiKeys( ( prev ) => ( {
			...prev,
			[ section ]: ! prev[ section ],
		} ) );
	};

	const updateConfigValue = ( section, subsection, field, value ) => {
		setConfig( ( prev ) => {
			const currentSection = prev.config[ section ] || {};
			const updatedSection = { ...currentSection };

			if ( subsection ) {
				updatedSection[ subsection ] = {
					...updatedSection[ subsection ],
					[ field ]: value,
				};
			} else {
				updatedSection[ field ] = value;
			}

			return {
				...prev,
				config: {
					...prev.config,
					[ section ]: updatedSection,
				},
			};
		} );
	};

	const renderSimpleConfig = ( section, title, providerOptions ) => (
		<Box sx={ { mb: 3 } }>
			<Typography variant="h6" sx={ { mb: 2, fontWeight: 500 } }>
				{ t( title ) }
			</Typography>

			<FormControl fullWidth sx={ { mb: 2 } }>
				<InputLabel id={ `qlc-${ section }-provider-label` }>
					{ t( 'client.provider' ) }
				</InputLabel>
				<Select
					labelId={ `qlc-${ section }-provider-label` }
					label={ t( 'client.provider' ) }
					value={ config.config[ section ]?.provider || '' }
					onChange={ ( e ) =>
						updateConfigValue(
							section,
							null,
							'provider',
							e.target.value
						)
					}
					size="small"
				>
					{ providerOptions }
				</Select>
			</FormControl>

			<CustomTextField
				label={ t( 'client.api_key' ) }
				fullWidth
				variant="outlined"
				value={ config.config[ section ]?.apiKey || '' }
				onChange={ ( e ) =>
					updateConfigValue( section, null, 'apiKey', e.target.value )
				}
				sx={ { mb: 2 } }
				error={
					isFormSubmitted &&
					( config.config[ section ]?.enabled || false ) &&
					! config.config[ section ]?.apiKey?.trim()
				}
				helperText={
					isFormSubmitted &&
					( config.config[ section ]?.enabled || false ) &&
					! config.config[ section ]?.apiKey?.trim()
						? t( 'client.api_key_required' )
						: ''
				}
				type={ showApiKeys[ section ] ? 'text' : 'password' }
				InputProps={ {
					endAdornment: (
						<InputAdornment position="end">
							<LockIcon
								sx={ {
									fontSize: 16,
									color: 'text.secondary',
									mr: 1,
								} }
							/>
							<IconButton
								aria-label={
									showApiKeys[ section ]
										? t( 'admin.hide_secret' )
										: t( 'admin.show_secret' )
								}
								onClick={ () => toggleShowApiKey( section ) }
								edge="end"
								size="small"
							>
								{ showApiKeys[ section ] ? (
									<VisibilityOff fontSize="small" />
								) : (
									<Visibility fontSize="small" />
								) }
							</IconButton>
						</InputAdornment>
					),
				} }
			/>

			<FormControlLabel
				control={
					<Checkbox
						checked={ config.config[ section ]?.enabled || false }
						onChange={ ( e ) =>
							updateConfigValue(
								section,
								null,
								'enabled',
								e.target.checked
							)
						}
						size="small"
					/>
				}
				label={
					<Typography variant="body2">
						{ t( 'client.enable_service' ) }
					</Typography>
				}
			/>
		</Box>
	);

	return (
		<Box sx={ { width: '100%' } }>
			<Tabs
				value={ activeTab }
				onChange={ ( _, newValue ) => setActiveTab( newValue ) }
				variant="scrollable"
				scrollButtons="auto"
				sx={ { mb: 3 } }
			>
				<Tab label={ t( 'client.translation_config' ) } value={ 0 } />
				<Tab label={ t( 'client.language_config' ) } value={ 2 } />
			</Tabs>

			<Box sx={ { p: 2 } }>
				{ activeTab === 0 &&
					renderSimpleConfig(
						'translation',
						'client.translation_config',
						[
							<MenuItem key="google" value="Google Translate">
								Google Translate
							</MenuItem>,
						]
					) }

				{ activeTab === 2 &&
					renderSimpleConfig( 'language', 'client.language_config', [
						<MenuItem key="DLA" value="Detect Language API">
							Detect Language API
						</MenuItem>,
						<MenuItem key="google" value="Google Translate">
							Google Translate
						</MenuItem>,
					] ) }
			</Box>
		</Box>
	);
};

export default OtherConfig;
