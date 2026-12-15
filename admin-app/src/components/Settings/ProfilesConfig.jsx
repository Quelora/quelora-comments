/**
 * Settings → Profiles (plugin addition, decision D145, plan specs/social-accounts.md §3.3): members' social accounts,
 * `config.profiles.socialLinks`. The switch, the networks the site allows (each off until checked) and who may show
 * them: everyone, members from a gamification level (offered while gamification is on: its levels are read from the
 * gamification screen's route, which answers only then), or members with a number of approved comments. Part of the
 * one form and Save bar of the Settings tab.
 *
 * In cloud mode the profiles are the cloud's: the section shows its defaults, read-only, with a note.
 *
 * SPDX-License-Identifier: MIT
 */
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Alert,
	Box,
	Checkbox,
	FormControl,
	FormControlLabel,
	FormGroup,
	FormLabel,
	MenuItem,
	Radio,
	RadioGroup,
	Switch,
	TextField,
	Typography,
} from '@mui/material';
import { getBootstrap } from '../../platform/bootstrap';
import { getConfig, getLevels } from '../../api/gamification';

/** The networks in the screen's order; the names are not translated, except the website's. */
export const SOCIAL_NETWORKS = [
	{ key: 'instagram', label: 'Instagram' },
	{ key: 'x', label: 'X' },
	{ key: 'tiktok', label: 'TikTok' },
	{ key: 'youtube', label: 'YouTube' },
	{ key: 'linkedin', label: 'LinkedIn' },
	{ key: 'website', labelKey: 'admin.settings.social_website' },
	{ key: 'whatsapp', label: 'WhatsApp' },
];

/**
 * The levels of gamification for the level rule, or null while gamification is off: its settings route answers on
 * or off, and the levels are read only while it is on (their route does not answer otherwise).
 *
 * @return {Array<{order: number, name: string}>|null|undefined} Undefined while loading.
 */
function useLevels() {
	const [ levels, setLevels ] = useState( undefined );
	useEffect( () => {
		let live = true;
		getConfig()
			.then( ( config ) =>
				config?.enabled === true ? getLevels() : null
			)
			.then( ( list ) => {
				if ( ! live ) {
					return;
				}
				const rows = Array.isArray( list ) ? list : list?.levels;
				setLevels(
					Array.isArray( rows )
						? rows
								.filter( ( level ) =>
									Number.isInteger( level?.order )
								)
								.map( ( level ) => ( {
									order: level.order,
									name: String( level.name ?? level.order ),
								} ) )
						: null
				);
			} )
			.catch( () => live && setLevels( null ) );
		return () => {
			live = false;
		};
	}, [] );
	return levels;
}

/**
 * @param {Object}                                                props
 * @param {Object}                                                props.config    The settings form (useSiteConfig).
 * @param {(next: Object|((previous: Object) => Object)) => void} props.setConfig Its setter.
 * @return {Element} The section.
 */
const ProfilesConfig = ( { config, setConfig } ) => {
	const { t } = useTranslation();
	const cloud = getBootstrap().mode === 'cloud';
	const levels = useLevels();
	const links = config.config?.profiles?.socialLinks || {};
	const networks = links.networks || {};
	const enabled = links.enabled === true;
	const off = cloud || ! enabled;
	const gamificationOn = Array.isArray( levels ) && levels.length > 0;

	const update = ( change ) =>
		setConfig( ( prev ) => {
			const profiles = prev.config.profiles || {};
			return {
				...prev,
				config: {
					...prev.config,
					profiles: {
						...profiles,
						socialLinks: change( profiles.socialLinks || {} ),
					},
				},
			};
		} );

	const headingSx = { fontWeight: 600, mt: 2, mb: 0.5 };

	return (
		<Box data-testid="qlc-settings-profiles">
			{ cloud && (
				<Alert
					severity="info"
					sx={ { mb: 2 } }
					data-testid="qlc-settings-profiles-cloud"
				>
					{ t( 'admin.settings.social_cloud_note' ) }
				</Alert>
			) }
			<FormControlLabel
				control={
					<Switch
						checked={ enabled }
						disabled={ cloud }
						onChange={ ( e ) =>
							update( ( current ) => ( {
								...current,
								enabled: e.target.checked,
							} ) )
						}
						slotProps={ {
							input: {
								'data-testid': 'qlc-settings-social-enabled',
								'aria-describedby': 'qlc-settings-social-help',
							},
						} }
					/>
				}
				label={ t( 'admin.settings.social_enabled' ) }
			/>
			<Typography
				id="qlc-settings-social-help"
				variant="caption"
				color="text.secondary"
				display="block"
			>
				{ t( 'admin.settings.social_help' ) }
			</Typography>

			<Typography variant="subtitle1" component="h3" sx={ headingSx }>
				{ t( 'admin.settings.social_networks' ) }
			</Typography>
			<Typography variant="body2" color="text.secondary" sx={ { mb: 1 } }>
				{ t( 'admin.settings.social_networks_help' ) }
			</Typography>
			<FormGroup>
				{ SOCIAL_NETWORKS.map( ( { key, label, labelKey } ) => (
					<FormControlLabel
						key={ key }
						control={
							<Checkbox
								checked={ networks[ key ] === true }
								disabled={ off }
								onChange={ ( e ) =>
									update( ( current ) => ( {
										...current,
										networks: {
											...current.networks,
											[ key ]: e.target.checked,
										},
									} ) )
								}
								slotProps={ {
									input: {
										'data-testid': `qlc-settings-social-${ key }`,
									},
								} }
							/>
						}
						label={ labelKey ? t( labelKey ) : label }
					/>
				) ) }
			</FormGroup>
			{ networks.whatsapp === true && (
				<Typography
					variant="caption"
					color="text.secondary"
					display="block"
				>
					{ t( 'admin.settings.social_whatsapp_note' ) }
				</Typography>
			) }

			<FormControl
				component="fieldset"
				sx={ { mt: 2, display: 'block' } }
				disabled={ off }
			>
				<FormLabel
					component="legend"
					id="qlc-settings-social-who"
					sx={ { fontWeight: 600, color: 'text.primary' } }
				>
					{ t( 'admin.settings.social_who' ) }
				</FormLabel>
				<RadioGroup
					name="social-eligibility"
					value={ links.eligibility || 'everyone' }
					onChange={ ( e ) =>
						update( ( current ) => ( {
							...current,
							eligibility: e.target.value,
						} ) )
					}
					aria-labelledby="qlc-settings-social-who"
				>
					<FormControlLabel
						value="everyone"
						control={
							<Radio
								slotProps={ {
									input: {
										'data-testid':
											'qlc-settings-social-everyone',
									},
								} }
							/>
						}
						label={ t( 'admin.settings.social_everyone' ) }
					/>
					<FormControlLabel
						value="level"
						disabled={
							off ||
							( ! gamificationOn &&
								links.eligibility !== 'level' )
						}
						control={
							<Radio
								slotProps={ {
									input: {
										'data-testid':
											'qlc-settings-social-level',
									},
								} }
							/>
						}
						label={ t( 'admin.settings.social_level' ) }
					/>
					{ links.eligibility === 'level' && gamificationOn && (
						<TextField
							select
							size="small"
							sx={ { ml: 4, mb: 1, minWidth: 220 } }
							label={ t( 'admin.settings.social_min_level' ) }
							value={
								Number.isInteger( links.minLevel )
									? links.minLevel
									: 1
							}
							onChange={ ( e ) =>
								update( ( current ) => ( {
									...current,
									minLevel: Number( e.target.value ),
								} ) )
							}
							slotProps={ {
								htmlInput: {
									'data-testid':
										'qlc-settings-social-min-level',
								},
							} }
						>
							{ levels.map( ( level ) => (
								<MenuItem
									key={ level.order }
									value={ level.order }
								>
									{ level.name }
								</MenuItem>
							) ) }
						</TextField>
					) }
					{ ! gamificationOn && levels !== undefined && (
						<Typography
							variant="caption"
							color={
								links.eligibility === 'level'
									? 'warning.main'
									: 'text.secondary'
							}
							display="block"
							sx={ { ml: 4, mt: -0.5 } }
							data-testid="qlc-settings-social-level-off"
						>
							{ t( 'admin.settings.social_level_off' ) }
						</Typography>
					) }
					<FormControlLabel
						value="comments"
						control={
							<Radio
								slotProps={ {
									input: {
										'data-testid':
											'qlc-settings-social-comments',
									},
								} }
							/>
						}
						label={ t( 'admin.settings.social_comments' ) }
					/>
					{ links.eligibility === 'comments' && (
						<TextField
							type="number"
							size="small"
							sx={ { ml: 4, maxWidth: 220 } }
							label={ t( 'admin.settings.social_min_comments' ) }
							value={
								Number.isInteger( links.minComments )
									? links.minComments
									: 5
							}
							onChange={ ( e ) => {
								const value = Math.max(
									0,
									Math.min(
										100000,
										parseInt( e.target.value, 10 ) || 0
									)
								);
								update( ( current ) => ( {
									...current,
									minComments: value,
								} ) );
							} }
							slotProps={ {
								htmlInput: {
									min: 0,
									max: 100000,
									'data-testid':
										'qlc-settings-social-min-comments',
								},
							} }
						/>
					) }
				</RadioGroup>
			</FormControl>
		</Box>
	);
};

export default ProfilesConfig;
