/**
 * The dashboard's body: the date range bar, when the figures were loaded, the five KPI cards and the two activity
 * charts. Ported from quelora-dashboard (src/components/Dashboard/StatsCharts.jsx).
 *
 * Port changes:
 * - No geographic distribution chart, no city list and no map (geolocation is out of scope, decision D48).
 * - The chart points come from statsData.js `dashboardChartData`, which fixes the one-day chart's day and the
 *   time-of-day breakdown (see there).
 * - Real-time mode says it refreshes every 30 seconds (decision D59).
 *
 * SPDX-License-Identifier: MIT
 */
import { useMemo } from 'react';
import { useTranslation } from 'react-i18next';
import { Box, useTheme } from '@mui/material';
import {
	Article as PostsIcon,
	Comment as CommentsIcon,
	People as UsersIcon,
	Share as SharesIcon,
	ThumbUp as LikesIcon,
} from '@mui/icons-material';
import DateRangeSelector from '../Common/DateRangeSelector';
import ActivityOverTimeChart from './ActivityOverTimeChart';
import HourlyActivityChart from './HourlyActivityChart';
import RefreshStatus from './RefreshStatus';
import StatsCard from './StatsCard';
import { dashboardChartData } from './statsData';

/** The KPI cards: T1 field, title and icon. */
const CARDS = [
	[ 'totalUsers', 'dashboard.statistics.total_users', UsersIcon ],
	[ 'totalPosts', 'dashboard.statistics.total_posts', PostsIcon ],
	[ 'totalComments', 'dashboard.statistics.total_comments', CommentsIcon ],
	[ 'totalLikes', 'dashboard.statistics.total_likes', LikesIcon ],
	[ 'totalShares', 'dashboard.statistics.total_shares', SharesIcon ],
];

/**
 * @param {Object}                         props
 * @param {Object|null}                    props.stats             T1's answer.
 * @param {(from: Date, to: Date) => void} props.onDateRangeChange Receives a new range.
 * @param {Date}                           props.propDateFrom      Start of the range.
 * @param {Date}                           props.propDateTo        End of the range.
 * @param {Date|null}                      props.lastUpdated       When the figures were loaded.
 * @param {boolean}                        props.isRealTimeActive  Whether real-time mode is on.
 * @param {(active: boolean) => void}      props.onRealTimeToggle  Receives the new real-time state.
 * @return {Element} The body.
 */
const StatsCharts = ( {
	stats,
	onDateRangeChange,
	propDateFrom,
	propDateTo,
	lastUpdated,
	isRealTimeActive,
	onRealTimeToggle,
} ) => {
	const { t } = useTranslation();
	// The series colors follow the admin color scheme (platform/theme/chartColors.js).
	const colors = useTheme().wp.chart;
	const { chartData, timeBreakdown } = useMemo(
		() =>
			dashboardChartData( stats?.statsByHour, {
				dateFrom: propDateFrom,
				dateTo: propDateTo,
			} ),
		[ stats, propDateFrom, propDateTo ]
	);
	const dateRange = { dateFrom: propDateFrom, dateTo: propDateTo };

	return (
		<Box
			sx={ {
				width: '100%',
				gap: 2,
				display: 'flex',
				flexDirection: 'column',
			} }
		>
			<DateRangeSelector
				onDateRangeChange={ onDateRangeChange }
				dateFrom={ propDateFrom }
				dateTo={ propDateTo }
				isRealTimeActive={ isRealTimeActive }
				onRealTimeToggle={ onRealTimeToggle }
			/>

			<RefreshStatus
				isRealTimeActive={ isRealTimeActive }
				lastUpdated={ lastUpdated }
			/>

			<Box
				sx={ {
					display: 'flex',
					flexWrap: 'wrap',
					gap: 1,
					'& > *': {
						flex: '1 1 0px',
						minWidth: {
							xs: 'calc(50% - 8px)',
							sm: 'calc(33% - 8px)',
							md: 'calc(20% - 8px)',
						},
					},
				} }
			>
				{ CARDS.map( ( [ field, title, Icon ] ) => (
					<StatsCard
						key={ field }
						title={ title }
						value={ stats?.[ field ] || 0 }
						icon={ <Icon fontSize="small" /> }
						testId={ `qlc-kpi-${ field }` }
					/>
				) ) }
			</Box>

			<Box sx={ { display: 'flex', flexWrap: 'wrap', gap: 3, mb: 3 } }>
				<ActivityOverTimeChart
					chartData={ chartData }
					timeBreakdown={ timeBreakdown }
					dateRange={ dateRange }
					colors={ colors }
					t={ t }
				/>
				<HourlyActivityChart
					chartData={ chartData }
					timeBreakdown={ timeBreakdown }
					dateRange={ dateRange }
					colors={ colors }
					t={ t }
				/>
			</Box>
		</Box>
	);
};

export default StatsCharts;
