/**
 * The site's settings on the Settings tab: a navigation with every section, the open section and the Save and Cancel
 * bar. Ported from quelora-dashboard (src/components/Client/ConfigDialog.jsx).
 *
 * Port changes (specs/admin-ui-porting.md §1.1, decision D117):
 * - Inline, not a dialog, and without the Basic/Advanced switch: the dashboard served many sites, each a card that
 *   opened its settings; the plugin has one, so every section is listed at once, in four groups (Basics;
 *   Moderation and security; Rich content; Notifications; D147). The URL's `section` parameter names the open section; without one, or with an unknown one, the
 *   first is open. Each entry is a link (`&section=<key>`), so it opens in a new browser tab too.
 * - The comment defaults (`section=defaults`), the dashboard's separate "general comment configuration" dialog, are
 *   a section like the others: the post form's tabs in general mode (PostFormTabs), with the same bar.
 * - The bar stays at the bottom of the window (sticky) and says when something is unsaved; Cancel goes back to the
 *   saved values of every section. Switching sections keeps unsaved values: they are one form (pages/SettingsPage.jsx).
 * - The Login and CORS tabs are gone (WordPress owns logins, the widget calls its own site), and so are the client
 *   id chip and the API and site URL fields (the site is the WordPress site); the GIF section receives the server's
 *   field errors (C10). Plugin additions: the General section also holds the following switch, "Members can follow
 *   each other" (`config.followers.enabled`, decision D89), "Show comments" in a panel or in the page on desktop
 *   (`config.thread.display`, decision D146, ThreadDisplaySetting, with the comments box's maximum height
 *   `config.thread.inlineMaxHeight` while in the page), and "Delete all data on uninstall"
 *   (UninstallDataSwitch, which applies at once through its own route); the Embeds and code section (`config.richContent`, decision D133)
 *   follows the GIF section, and Audio (`postConfig.audio`, stage 11.3, AudioConfig) follows it; Profiles
 *   (`config.profiles.socialLinks`, decision D145, ProfilesConfig) follows the comment defaults; Access protection
 *   (AccessSection, decision D140), E-mail notifications (EmailConfig, decision D155) and Push notifications
 *   (PushConfig, decision D141), last, apply through their own routes.
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import {
	Alert,
	Box,
	FormControlLabel,
	Paper,
	Switch,
	Typography,
} from '@mui/material';
import CustomTextField from '../Common/CustomTextField';
import SaveBar from '../Common/SaveBar';
import SectionNav from '../Common/SectionNav';
import PostFormTabs from '../Post/PostFormTabs';
import AuthWidgetConfig from './AuthWidgetConfig';
import CaptchaConfig from './CaptchaConfig';
import CommentsConfig from './CommentsConfig';
import EmailConfig from './EmailConfig';
import EntityConfig from './EntityConfig';
import GiphyConfig from './GiphyConfig';
import AudioConfig from './AudioConfig';
import OtherConfig from './OtherConfig';
import ProfilesConfig from './ProfilesConfig';
import PushConfig from './PushConfig';
import RichContentConfig from './RichContentConfig';
import ThreadDisplaySetting from './ThreadDisplaySetting';
import ToxicityConfig from './ToxicityConfig';
import UninstallDataSwitch from './UninstallDataSwitch';
import AccessSection from './AccessSection';
import { SECTION_GROUPS, sectionOf } from './settingsSections';

/**
 * The General section: the site's description, the followers switch and where comments show (D146).
 *
 * @param {Object} props
 * @param {Object} props.form The form (useSiteConfig).
 * @return {Element} The section's fields.
 */
function GeneralSection( { form } ) {
	const { t } = useTranslation();
	const { config, setConfig, isFormSubmitted } = form;
	const descriptionInvalid =
		isFormSubmitted &&
		( ! config.description || ! config.description.trim() );

	return (
		<Box>
			<CustomTextField
				fullWidth
				label={ t( 'client.description' ) }
				name="description"
				value={ config.description }
				onChange={ ( e ) =>
					setConfig( ( prev ) => ( {
						...prev,
						description: e.target.value,
					} ) )
				}
				margin="normal"
				error={ descriptionInvalid }
				helperText={
					descriptionInvalid ? t( 'client.description_required' ) : ''
				}
				inputProps={ { 'data-testid': 'qlc-settings-description' } }
			/>
			<FormControlLabel
				sx={ { mt: 2 } }
				control={
					<Switch
						checked={ config.config.followers?.enabled !== false }
						onChange={ ( e ) =>
							setConfig( ( prev ) => ( {
								...prev,
								config: {
									...prev.config,
									followers: {
										...prev.config.followers,
										enabled: e.target.checked,
									},
								},
							} ) )
						}
						inputProps={ {
							'data-testid': 'qlc-settings-followers-enabled',
						} }
					/>
				}
				label={ t( 'client.followers_enabled' ) }
			/>
			<Typography variant="caption" color="textSecondary" display="block">
				{ t( 'client.followers_enabled_help' ) }
			</Typography>
			<ThreadDisplaySetting config={ config } setConfig={ setConfig } />
			<UninstallDataSwitch />
		</Box>
	);
}

/**
 * The Comment defaults section: the post form's Comments and Advanced tabs in general mode.
 *
 * @param {Object} props
 * @param {Object} props.defaults The comment defaults form (usePostForm in general mode).
 * @return {Element} The section's fields.
 */
function CommentDefaultsSection( { defaults } ) {
	const { t } = useTranslation();
	return (
		<Box data-testid="qlc-settings-defaults">
			<Typography variant="body2" color="text.secondary" sx={ { mb: 2 } }>
				{ t( 'admin.settings.comment_defaults_help' ) }
			</Typography>
			{ defaults.error && (
				<Alert
					severity="error"
					sx={ { mb: 2 } }
					data-testid="qlc-post-form-error"
				>
					{ defaults.error }
				</Alert>
			) }
			<PostFormTabs
				formData={ defaults.formData }
				handleChange={ defaults.handleChange }
				handleNumberChange={ defaults.handleNumberChange }
				validationErrors={ defaults.validationErrors }
				mode="edit"
				isGeneralConfig
			/>
		</Box>
	);
}

/**
 * The open section's fields.
 *
 * @param {Object} props
 * @param {string} props.section  The section's key.
 * @param {Object} props.form     The form (useSiteConfig).
 * @param {Object} props.defaults The comment defaults form.
 * @return {Element|null} The fields.
 */
function SectionContent( { section, form, defaults } ) {
	const { config, setConfig, isFormSubmitted, fieldErrors, clearFieldError } =
		form;
	const props = { config, setConfig, isFormSubmitted };
	switch ( section ) {
		case 'general':
			return <GeneralSection form={ form } />;
		case 'entity':
			return <EntityConfig { ...props } />;
		case 'widget':
			return <AuthWidgetConfig { ...props } />;
		case 'defaults':
			return <CommentDefaultsSection defaults={ defaults } />;
		case 'profiles':
			return <ProfilesConfig { ...props } />;
		case 'toxicity':
			return <ToxicityConfig { ...props } />;
		case 'moderation':
			return <CommentsConfig { ...props } />;
		case 'captcha':
			return <CaptchaConfig { ...props } />;
		case 'giphy':
			return (
				<GiphyConfig
					config={ config }
					setConfig={ setConfig }
					fieldErrors={ fieldErrors.giphy || {} }
					onClearFieldError={ ( field ) =>
						clearFieldError( 'giphy', field )
					}
				/>
			);
		case 'embeds':
			return <RichContentConfig { ...props } />;
		case 'audio':
			return <AudioConfig { ...props } />;
		case 'email':
			return <EmailConfig />;
		case 'push':
			return <PushConfig />;
		case 'translation':
			return <OtherConfig { ...props } />;
		case 'access':
			return <AccessSection />;
		default:
			return null;
	}
}

/**
 * @param {Object}     props
 * @param {Object}     props.form       The form (useSiteConfig).
 * @param {Object}     props.defaults   The comment defaults form (usePostForm in general mode).
 * @param {string}     props.section    The open section's key (sectionOf).
 * @param {boolean}    props.dirty      Whether something is unsaved.
 * @param {() => void} props.onSave     Saves.
 * @param {() => void} props.onCancel   Goes back to the saved values.
 * @param {Object}     props.headingRef Receives the open section's heading.
 * @return {Element} The settings.
 */
export default function SettingsPanel( {
	form,
	defaults,
	section,
	dirty,
	onSave,
	onCancel,
	headingRef,
} ) {
	const { t } = useTranslation();
	const { saving } = form;
	const open = sectionOf( section );

	return (
		<Box
			data-testid="qlc-settings"
			sx={ {
				display: 'grid',
				gridTemplateColumns: {
					xs: 'minmax(0, 1fr)',
					md: '220px minmax(0, 1fr)',
				},
				gap: 3,
				alignItems: 'start',
			} }
		>
			<SectionNav
				groups={ SECTION_GROUPS }
				current={ open.key }
				routeOf={ ( key ) => ( { tab: 'settings', section: key } ) }
				label={ t( 'admin.settings.sections' ) }
				idPrefix="qlc-settings"
			/>

			<Paper
				elevation={ 0 }
				component="section"
				aria-labelledby="qlc-settings-heading"
				data-testid="qlc-settings-panel"
				data-section={ open.key }
				sx={ { p: { xs: 2, md: 3 }, minWidth: 0 } }
			>
				<Typography
					variant="h6"
					component="h2"
					id="qlc-settings-heading"
					ref={ headingRef }
					tabIndex={ -1 }
					data-testid="qlc-settings-heading"
					sx={ {
						fontWeight: 600,
						mb: 1,
						scrollMarginTop: '48px',
						'&:focus': { outline: 'none' },
					} }
				>
					{ t( open.labelKey ) }
				</Typography>
				<SectionContent
					key={ open.key }
					section={ open.key }
					form={ form }
					defaults={ defaults }
				/>
			</Paper>

			<SaveBar
				dirty={ dirty }
				saving={ saving }
				onSave={ onSave }
				onCancel={ onCancel }
				testId="qlc-settings"
				sx={ { gridColumn: { xs: '1 / -1', md: '2' } } }
			/>
		</Box>
	);
}
