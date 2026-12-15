/**
 * Settings → Embeds and code (plugin addition, decision D133, plan specs/rich-content.md §6.2): which services' links
 * show as click-to-load players in comments (`config.richContent.embeds.<provider>`) and whether fenced code blocks are
 * highlighted (`config.richContent.codeHighlighting`). Part of the one form and Save bar of the Settings tab.
 *
 * In cloud mode Quelora Cloud's settings decide (the site's `/config` is the cloud's): the section shows the values
 * the server answers there (all off), read-only, with a note.
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import {
	Alert,
	Box,
	Checkbox,
	FormControlLabel,
	FormGroup,
	Typography,
} from '@mui/material';
import { getBootstrap } from '../../platform/bootstrap';

/**
 * The providers in the screen's order, with the host each player loads from after a click.
 */
export const EMBED_PROVIDERS = [
	{ key: 'youtube', label: 'YouTube', host: 'www.youtube-nocookie.com' },
	{ key: 'vimeo', label: 'Vimeo', host: 'player.vimeo.com' },
	{ key: 'spotify', label: 'Spotify', host: 'open.spotify.com' },
	{ key: 'soundcloud', label: 'SoundCloud', host: 'w.soundcloud.com' },
	{ key: 'tiktok', label: 'TikTok', host: 'www.tiktok.com' },
];

/**
 * @param {Object}                                                props
 * @param {Object}                                                props.config    The settings form (useSiteConfig).
 * @param {(next: Object|((previous: Object) => Object)) => void} props.setConfig Its setter.
 * @return {Element} The section.
 */
const RichContentConfig = ( { config, setConfig } ) => {
	const { t } = useTranslation();
	const cloud = getBootstrap().mode === 'cloud';
	const richContent = config.config?.richContent || {};
	const embeds = richContent.embeds || {};

	const update = ( change ) =>
		setConfig( ( prev ) => {
			const current = prev.config.richContent || {};
			return {
				...prev,
				config: { ...prev.config, richContent: change( current ) },
			};
		} );

	const setEmbed = ( provider, on ) =>
		update( ( current ) => ( {
			...current,
			embeds: { ...current.embeds, [ provider ]: on },
		} ) );

	const headingSx = { fontWeight: 600, mt: 1, mb: 0.5 };

	return (
		<Box data-testid="qlc-settings-embeds">
			{ cloud && (
				<Alert
					severity="info"
					sx={ { mb: 2 } }
					data-testid="qlc-settings-embeds-cloud"
				>
					{ t( 'admin.settings.embeds_cloud_note' ) }
				</Alert>
			) }

			<Typography variant="subtitle1" component="h3" sx={ headingSx }>
				{ t( 'admin.settings.embeds_heading' ) }
			</Typography>
			<Typography variant="body2" color="text.secondary" sx={ { mb: 1 } }>
				{ t( 'admin.settings.embeds_lead' ) }
			</Typography>
			<FormGroup>
				{ EMBED_PROVIDERS.map( ( { key, label, host } ) => (
					<Box key={ key } sx={ { mb: 1 } }>
						<FormControlLabel
							control={
								<Checkbox
									checked={ embeds[ key ] === true }
									disabled={ cloud }
									onChange={ ( e ) =>
										setEmbed( key, e.target.checked )
									}
									slotProps={ {
										input: {
											'data-testid': `qlc-settings-embed-${ key }`,
											'aria-describedby': `qlc-settings-embed-${ key }-help`,
										},
									} }
								/>
							}
							label={ label }
						/>
						<Typography
							id={ `qlc-settings-embed-${ key }-help` }
							variant="caption"
							color="text.secondary"
							display="block"
							sx={ { mt: -0.5, ml: 4 } }
						>
							{ t( 'admin.settings.embeds_provider_help', {
								host,
							} ) }
						</Typography>
					</Box>
				) ) }
			</FormGroup>
			<Typography
				variant="body2"
				color="text.secondary"
				sx={ { mt: 1, mb: 2 } }
			>
				{ t( 'admin.settings.embeds_deferred_note' ) }
			</Typography>

			<Typography variant="subtitle1" component="h3" sx={ headingSx }>
				{ t( 'admin.settings.code_heading' ) }
			</Typography>
			<FormControlLabel
				control={
					<Checkbox
						checked={ richContent.codeHighlighting === true }
						disabled={ cloud }
						onChange={ ( e ) =>
							update( ( current ) => ( {
								...current,
								codeHighlighting: e.target.checked,
							} ) )
						}
						slotProps={ {
							input: {
								'data-testid': 'qlc-settings-code-highlighting',
								'aria-describedby':
									'qlc-settings-code-highlighting-help',
							},
						} }
					/>
				}
				label={ t( 'admin.settings.code_highlighting' ) }
			/>
			<Typography
				id="qlc-settings-code-highlighting-help"
				variant="caption"
				color="text.secondary"
				display="block"
				sx={ { mt: -0.5, ml: 4 } }
			>
				{ t( 'admin.settings.code_highlighting_help' ) }
			</Typography>
		</Box>
	);
};

export default RichContentConfig;
