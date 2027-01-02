/**
 * The app's shell (specs/admin-ui-porting.md §4.4, T5): the tab bar of the sections the user may open with the link to
 * the Status page (administrators; a page of WordPress's, outside the app), the "What's new" button and the light/dark
 * switch at its end, the one notice slot under it (task 5.9, ./NoticeSlot.jsx), the current section, and the
 * expired-session notice. It replaces the dashboard's `DashboardLayout`, `Sidebar` and the header that held the switch:
 * wp-admin draws the page frame and the menu, which has one entry for the whole app.
 *
 * While the site is not set up (bootstrap `configured`, src/Infrastructure/Settings/SetupState.php), a user who
 * manages options gets the setup wizard whatever section the URL names, without the tab bar, until the wizard saves
 * (specs/admin-ui-porting.md T19). Moderators are never sent there: they could not save it.
 *
 * SPDX-License-Identifier: MIT
 */
import { lazy, Suspense, useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import Box from '@mui/material/Box';
import Button from '@mui/material/Button';
import CircularProgress from '@mui/material/CircularProgress';
import IconButton from '@mui/material/IconButton';
import Tooltip from '@mui/material/Tooltip';
import MonitorHeartIcon from '@mui/icons-material/MonitorHeart';
import NewReleasesIcon from '@mui/icons-material/NewReleases';
import Tab from '@mui/material/Tab';
import Tabs from '@mui/material/Tabs';
import ThemeSwitcher from '../components/Common/ThemeSwitcher';
import AdminLink from '../platform/router/AdminLink';
import { navigate } from '../platform/router/navigate';
import { useAdminRoute } from '../platform/router/useAdminRoute';
import { useThemeModeContext } from '../platform/theme/useThemeMode';
import { catalogPage } from './catalog';
import NoticeSlot from './NoticeSlot';
import SessionNotice from './SessionNotice';
import { DEFAULT_TAB, isAllowed, tabOf, tabsWith } from './tabs';

const Dashboard = lazy(
	() => import( /* webpackChunkName: "dashboard" */ '../pages/Dashboard' )
);
const AnalyticsPage = lazy(
	() => import( /* webpackChunkName: "analytics" */ '../pages/AnalyticsPage' )
);
const SettingsPage = lazy(
	() => import( /* webpackChunkName: "settings" */ '../pages/SettingsPage' )
);
const PostsPage = lazy(
	() => import( /* webpackChunkName: "posts" */ '../pages/PostsPage' )
);
const PostCommentsPage = lazy(
	() =>
		import(
			/* webpackChunkName: "post-comments" */ '../pages/PostCommentsPage'
		)
);
const ReportsPage = lazy(
	() => import( /* webpackChunkName: "reports" */ '../pages/ReportsPage' )
);
const UserPage = lazy(
	() => import( /* webpackChunkName: "users" */ '../pages/UserPage' )
);
const TrashPage = lazy(
	() => import( /* webpackChunkName: "trash" */ '../pages/TrashPage' )
);
const CloudPage = lazy(
	() => import( /* webpackChunkName: "cloud" */ '../pages/CloudPage' )
);
const JobsPage = lazy(
	() => import( /* webpackChunkName: "jobs" */ '../pages/JobsPage' )
);
const UsagePage = lazy(
	() => import( /* webpackChunkName: "usage" */ '../pages/UsagePage' )
);
const SetupWizard = lazy(
	() =>
		import(
			/* webpackChunkName: "setup" */ '../components/Setup/SetupWizard'
		)
);
const NotAllowed = lazy(
	() => import( /* webpackChunkName: "not-allowed" */ './NotAllowed' )
);
const ExtensionScreen = lazy(
	() =>
		import( /* webpackChunkName: "extension-screen" */ './ExtensionScreen' )
);
const GamificationPage = lazy(
	() =>
		import(
			/* webpackChunkName: "gamification" */ '../pages/GamificationPage'
		)
);

/**
 * The screen of a section: a post's comments for `tab=posts&view=comments`.
 *
 * @param {Object}  props
 * @param {string}  props.slug        The section.
 * @param {string}  [props.view]      The section's view (`view` parameter).
 * @param {Object}  props.setup       The setup wizard's props (`bootstrap`, `configured`, `onConfigured`).
 * @param {boolean} [props.extension] Whether an extension draws the section.
 * @return {Element} The screen.
 */
function Section( { slug, view, setup, extension } ) {
	if ( extension ) {
		return (
			<Suspense fallback={ <CircularProgress /> }>
				<ExtensionScreen slug={ slug } bootstrap={ setup.bootstrap } />
			</Suspense>
		);
	}
	if ( slug === 'setup' ) {
		return (
			<Suspense fallback={ <CircularProgress /> }>
				<SetupWizard { ...setup } />
			</Suspense>
		);
	}
	if ( slug === 'dashboard' ) {
		return (
			<Suspense fallback={ <CircularProgress /> }>
				<Dashboard />
			</Suspense>
		);
	}
	if ( slug === 'analytics' ) {
		return (
			<Suspense fallback={ <CircularProgress /> }>
				<AnalyticsPage />
			</Suspense>
		);
	}
	if ( slug === 'posts' && view === 'comments' ) {
		return (
			<Suspense fallback={ <CircularProgress /> }>
				<PostCommentsPage />
			</Suspense>
		);
	}
	if ( slug === 'posts' ) {
		return (
			<Suspense fallback={ <CircularProgress /> }>
				<PostsPage />
			</Suspense>
		);
	}
	if ( slug === 'reports' ) {
		return (
			<Suspense fallback={ <CircularProgress /> }>
				<ReportsPage />
			</Suspense>
		);
	}
	if ( slug === 'users' ) {
		return (
			<Suspense fallback={ <CircularProgress /> }>
				<UserPage />
			</Suspense>
		);
	}
	if ( slug === 'trash' ) {
		return (
			<Suspense fallback={ <CircularProgress /> }>
				<TrashPage />
			</Suspense>
		);
	}
	if ( slug === 'settings' ) {
		return (
			<Suspense fallback={ <CircularProgress /> }>
				<SettingsPage />
			</Suspense>
		);
	}
	if ( slug === 'cloud' ) {
		return (
			<Suspense fallback={ <CircularProgress /> }>
				<CloudPage />
			</Suspense>
		);
	}
	if ( slug === 'jobs' ) {
		return (
			<Suspense fallback={ <CircularProgress /> }>
				<JobsPage />
			</Suspense>
		);
	}
	if ( slug === 'usage' ) {
		return (
			<Suspense fallback={ <CircularProgress /> }>
				<UsagePage />
			</Suspense>
		);
	}
	if ( slug === 'gamification' ) {
		return (
			<Suspense fallback={ <CircularProgress /> }>
				<GamificationPage />
			</Suspense>
		);
	}
	const KitchenSinkPage = slug === 'components' ? catalogPage() : null;
	if ( KitchenSinkPage ) {
		return (
			<Suspense fallback={ <CircularProgress /> }>
				<KitchenSinkPage />
			</Suspense>
		);
	}
	return null;
}

/**
 * @param {Object} props
 * @param {Object} props.bootstrap The bootstrap object (platform/bootstrap.js).
 * @return {Element} The app.
 */
export default function AdminApp( { bootstrap } ) {
	const { t } = useTranslation();
	const route = useAdminRoute();
	const { mode, toggleMode } = useThemeModeContext();
	const [ configured, setConfigured ] = useState(
		bootstrap.configured !== false
	);
	const [ whatsNew, setWhatsNew ] = useState( false );
	const forceSetup = ! configured && Boolean( bootstrap.caps.manage_options );
	const tabs = tabsWith( bootstrap.screens, bootstrap.appScreens );
	const tab = tabOf(
		forceSetup ? 'setup' : route.tab,
		bootstrap.debug,
		tabs
	);
	const bar = tabs.filter(
		( item ) =>
			item.inBar &&
			( bootstrap.debug || ! item.debug ) &&
			isAllowed( item, bootstrap.caps )
	);

	// The URL follows the wizard the user is sent to, so a reload opens it again at its step.
	useEffect( () => {
		if ( forceSetup && route.tab !== 'setup' ) {
			navigate( { tab: 'setup' }, { replace: true } );
		}
	}, [ forceSetup, route.tab ] );

	const setup = {
		bootstrap,
		configured,
		onConfigured: () => setConfigured( true ),
	};

	return (
		<Box sx={ { py: 2 } }>
			<SessionNotice />
			<Box
				sx={ {
					display: forceSetup ? 'none' : 'flex',
					alignItems: 'center',
					borderBottom: 1,
					borderColor: 'divider',
				} }
			>
				<Tabs
					value={
						bar.some( ( item ) => item.slug === tab.slug )
							? tab.slug
							: false
					}
					variant="scrollable"
					scrollButtons="auto"
					aria-label={ t( 'admin.sections' ) }
					sx={ { flexGrow: 1, minWidth: 0 } }
				>
					{ bar.map( ( item ) => (
						<Tab
							key={ item.slug }
							value={ item.slug }
							label={
								item.extension ? item.label : t( item.label )
							}
							icon={
								item.icon ? (
									<item.icon fontSize="small" />
								) : undefined
							}
							iconPosition="start"
							component={ AdminLink }
							to={ {
								tab:
									item.slug === DEFAULT_TAB
										? null
										: item.slug,
							} }
							data-testid={ `qlc-tab-${ item.slug }` }
							sx={ { minHeight: 48 } }
						/>
					) ) }
				</Tabs>
				{ bootstrap.statusUrl && (
					<Button
						size="small"
						color="inherit"
						href={ bootstrap.statusUrl }
						aria-label={ t( 'admin.status' ) }
						data-testid="qlc-status-link"
						sx={ { minWidth: 0, flexShrink: 0, gap: 0.5 } }
					>
						<MonitorHeartIcon fontSize="small" />
						<Box
							component="span"
							sx={ { display: { xs: 'none', sm: 'inline' } } }
						>
							{ t( 'admin.status' ) }
						</Box>
					</Button>
				) }
				<Tooltip title={ t( 'admin.whats_new.button' ) }>
					<IconButton
						size="small"
						onClick={ () => setWhatsNew( true ) }
						aria-label={ t( 'admin.whats_new.button' ) }
						data-testid="qlc-whats-new-button"
					>
						<NewReleasesIcon fontSize="small" />
					</IconButton>
				</Tooltip>
				<ThemeSwitcher
					theme={ mode }
					toggleTheme={ toggleMode }
					inputProps={ {
						'aria-label': t( 'admin.dark_mode' ),
						'data-testid': 'qlc-theme-switch',
					} }
				/>
			</Box>
			{ ! forceSetup && (
				<NoticeSlot
					bootstrap={ { ...bootstrap, configured } }
					tab={ tab.slug }
					whatsNew={ whatsNew }
					onWhatsNew={ setWhatsNew }
				/>
			) }
			<Box sx={ { pt: 3 } }>
				{ isAllowed( tab, bootstrap.caps ) ? (
					<Section
						key={ tab.slug }
						slug={ tab.slug }
						view={ route.view }
						setup={ setup }
						extension={ Boolean( tab.extension ) }
					/>
				) : (
					<Suspense fallback={ <CircularProgress /> }>
						<NotAllowed />
					</Suspense>
				) }
			</Box>
		</Box>
	);
}
