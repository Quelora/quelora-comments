/**
 * The Dashboard tab (the default section, specs/admin-ui-porting.md T16): the site's totals and its activity per
 * hour over a date range, today by default (T1). Ported from quelora-dashboard (src/pages/Dashboard.jsx).
 *
 * Port changes:
 * - No client selector (one site, decision D45), no geographic data (decision D48), and no `document.title`: the
 *   title is wp-admin's.
 * - A failure to load shows the API's message; the original kept showing the spinner.
 * - Administrators get one line about what the comments cost the server as the site grows, with a link to the Usage
 *   tab (stage 10).
 * - Administrators get one warning while an essential setup item is missing (SetupAlert, task 3.16, decision D147),
 *   with links to its settings section and to the setup wizard; nothing once the setup is complete.
 * - Administrators get one warning while WordPress keeps comments closed (CommentsClosedAlert).
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import { Alert, Box, CircularProgress, Typography } from '@mui/material';
import StatsCharts from '../components/Dashboard/StatsCharts';
import CommentsClosedAlert from '../components/Settings/CommentsClosedAlert';
import SetupAlert from '../components/Settings/SetupAlert';
import { failureText } from '../components/Moderation/moderationText';
import UsageLine from '../components/Usage/UsageLine';
import useDashboardStats from '../hooks/useDashboardStats';
import useSavedSite from '../hooks/useSavedSite';
import { getBootstrap } from '../platform/bootstrap';

/**
 * @return {Element} The screen.
 */
const Dashboard = () => {
	const { t } = useTranslation();
	const {
		stats,
		dateRange,
		lastUpdated,
		error,
		isRealTimeActive,
		onDateRangeChange,
		onRealTimeToggle,
	} = useDashboardStats();
	const isAdmin = Boolean( getBootstrap().caps?.manage_options );
	const site = useSavedSite( isAdmin );

	return (
		<Box
			sx={ { display: 'flex', flexDirection: 'column', gap: 1 } }
			data-testid="qlc-dashboard"
		>
			<Typography variant="h4" sx={ { mb: 1 } }>
				{ t( 'dashboard.welcome' ) }
			</Typography>
			<CommentsClosedAlert />
			<SetupAlert client={ site } />
			{ isAdmin && (
				<UsageLine
					text={ t( 'usage.welcome' ) }
					link={ t( 'usage.welcome_link' ) }
					testId="qlc-dashboard-usage"
				/>
			) }
			{ error && (
				<Alert severity="error" data-testid="qlc-dashboard-error">
					{ failureText( error, t( 'common.error' ) ) }
				</Alert>
			) }
			{ ! stats && ! error ? (
				<Box sx={ { display: 'flex', justifyContent: 'center', p: 4 } }>
					<CircularProgress />
				</Box>
			) : (
				<StatsCharts
					stats={ stats }
					onDateRangeChange={ onDateRangeChange }
					propDateFrom={ dateRange.dateFrom }
					propDateTo={ dateRange.dateTo }
					lastUpdated={ lastUpdated }
					isRealTimeActive={ isRealTimeActive }
					onRealTimeToggle={ onRealTimeToggle }
				/>
			) }
		</Box>
	);
};

export default Dashboard;
