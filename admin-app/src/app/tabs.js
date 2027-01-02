/**
 * The app's sections (specs/admin-ui-porting.md §4.4, §4.8): the tab registry that replaces the dashboard's routes
 * and its `utils/permissions.js`. The wp-admin menu has one entry for the app (src/Admin/AdminMenu.php): these tabs are
 * the only list of sections. Labels are the dashboard's sidebar labels; icons are its sidebar icons.
 *
 * Capabilities follow decision D47; the admin API checks them again on every request.
 *
 * SPDX-License-Identifier: MIT
 */
import AnalyticsIcon from '@mui/icons-material/Analytics';
import CloudIcon from '@mui/icons-material/Cloud';
import ArticleIcon from '@mui/icons-material/Article';
import DashboardIcon from '@mui/icons-material/Dashboard';
import DeleteIcon from '@mui/icons-material/Delete';
import EmojiEventsIcon from '@mui/icons-material/EmojiEvents';
import FlagIcon from '@mui/icons-material/Flag';
import GroupIcon from '@mui/icons-material/Group';
import ScheduleIcon from '@mui/icons-material/Schedule';
import SettingsIcon from '@mui/icons-material/Settings';
import SpeedIcon from '@mui/icons-material/Speed';
import { screenTabs } from './extensionScreens';

/** The section shown without a `tab` parameter. */
export const DEFAULT_TAB = 'dashboard';

/**
 * Every section. `inBar: false` sections have no tab (the setup wizard is reached from the settings; the component
 * catalog the end-to-end tests use, `tab=components`, only by its URL); `debug` sections exist only on sites with
 * WP_DEBUG; `appScreen` sections are those of the plugin's own extensions, which exist only while the bootstrap's
 * `appScreens` lists them (src/Admin/App/AdminBootstrap.php: the gamification extension is known), whether the extension
 * is on or off.
 *
 * @type {Array<{slug: string, label?: string, cap: string, icon?: Object, inBar: boolean, debug?: boolean,
 *               appScreen?: boolean}>}
 */
export const TABS = [
	{
		slug: 'dashboard',
		label: 'dashboard.title',
		cap: 'moderate_comments',
		icon: DashboardIcon,
		inBar: true,
	},
	{
		slug: 'posts',
		label: 'sidebar.posts',
		cap: 'moderate_comments',
		icon: ArticleIcon,
		inBar: true,
	},
	{
		slug: 'reports',
		label: 'sidebar.reports',
		cap: 'moderate_comments',
		icon: FlagIcon,
		inBar: true,
	},
	{
		slug: 'users',
		label: 'sidebar.profiles',
		cap: 'moderate_comments',
		icon: GroupIcon,
		inBar: true,
	},
	{
		slug: 'trash',
		label: 'sidebar.trash',
		cap: 'moderate_comments',
		icon: DeleteIcon,
		inBar: true,
	},
	{
		slug: 'analytics',
		label: 'sidebar.analytics',
		cap: 'moderate_comments',
		icon: AnalyticsIcon,
		inBar: true,
	},
	{
		slug: 'settings',
		label: 'sidebar.settings',
		cap: 'manage_options',
		icon: SettingsIcon,
		inBar: true,
	},
	{
		slug: 'cloud',
		label: 'cloud.tab',
		cap: 'manage_options',
		icon: CloudIcon,
		inBar: true,
	},
	{
		slug: 'jobs',
		label: 'jobs.sidebar',
		cap: 'manage_options',
		icon: ScheduleIcon,
		inBar: true,
	},
	{
		slug: 'usage',
		label: 'usage.tab',
		cap: 'manage_options',
		icon: SpeedIcon,
		inBar: true,
	},
	{
		slug: 'gamification',
		label: 'gamification.tab',
		cap: 'manage_options',
		icon: EmojiEventsIcon,
		inBar: true,
		appScreen: true,
	},
	{
		slug: 'setup',
		cap: 'manage_options',
		inBar: false,
	},
	{
		slug: 'components',
		label: 'admin.components',
		cap: 'manage_options',
		inBar: false,
		debug: true,
	},
];

/**
 * Every section: the app's own (those of the plugin's extensions while the bootstrap's `appScreens` lists them), then
 * the enabled extensions' (bootstrap `screens`, extensionScreens.js).
 *
 * @param {Array<Object>|undefined} screens    The bootstrap's `screens`.
 * @param {Array<string>|undefined} appScreens The bootstrap's `appScreens`.
 * @return {Array<Object>} Every section.
 */
export function tabsWith( screens, appScreens ) {
	const offered = Array.isArray( appScreens ) ? appScreens : [];
	const own = TABS.filter(
		( tab ) => ! tab.appScreen || offered.includes( tab.slug )
	);
	const extra = screenTabs(
		screens,
		TABS.map( ( tab ) => tab.slug )
	);
	return extra.length ? [ ...own, ...extra ] : own;
}

/**
 * The section of a route: the `tab` parameter's, or the default one for a missing or unknown `tab` (also a debug
 * section on a site without WP_DEBUG).
 *
 * @param {string|undefined} slug  The `tab` parameter.
 * @param {boolean}          debug Whether the site runs with WP_DEBUG.
 * @param {Array<Object>}    tabs  Every section (tabsWith()).
 * @return {Object} The section.
 */
export function tabOf( slug, debug, tabs = TABS ) {
	return (
		tabs.find( ( tab ) => tab.slug === slug && ( debug || ! tab.debug ) ) ||
		tabs.find( ( tab ) => tab.slug === DEFAULT_TAB )
	);
}

/**
 * Whether the user may open a section.
 *
 * @param {Object}                  tab  The section.
 * @param {Object<string, boolean>} caps The user's capabilities (bootstrap `caps`).
 * @return {boolean} Whether it is allowed.
 */
export function isAllowed( tab, caps ) {
	return Boolean( caps[ tab.cap ] );
}
