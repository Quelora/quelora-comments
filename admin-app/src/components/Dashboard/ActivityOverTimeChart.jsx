/**
 * The dashboard's likes and shares over the range, as areas. Ported from quelora-dashboard
 * (src/components/Dashboard/ActivityOverTimeChart.jsx); its frame and time-of-day row are shared with the comments
 * chart (ChartPanel, TimeBreakdown).
 *
 * SPDX-License-Identifier: MIT
 */
import {
	Area,
	AreaChart,
	CartesianGrid,
	Legend,
	ResponsiveContainer,
	Tooltip as RechartsTooltip,
	XAxis,
	YAxis,
} from 'recharts';
import ChartPanel, { TOOLTIP_STYLE, pointTooltip } from './ChartPanel';
import TimeBreakdown from './TimeBreakdown';
import { axisFormat, axisLabel } from './statsData';

/**
 * @param {Object}                  props
 * @param {Array<Object>}           props.chartData     The points (statsData.js `dashboardChartData`).
 * @param {Object}                  props.timeBreakdown The time-of-day breakdown.
 * @param {Object}                  props.dateRange     The range shown.
 * @param {Object<string, string>}  props.colors        The series colours.
 * @param {(key: string) => string} props.t             Translates.
 * @return {Element} The chart.
 */
const ActivityOverTimeChart = ( {
	chartData,
	timeBreakdown,
	dateRange,
	colors,
	t,
} ) => {
	const format = axisFormat( dateRange );

	return (
		<ChartPanel
			title={ t( 'dashboard.statistics.likes_shares' ) }
			testId="qlc-activity-chart"
			footer={
				<TimeBreakdown
					breakdown={ timeBreakdown }
					counts={ [ 'likes', 'shares' ] }
					t={ t }
				/>
			}
		>
			<ResponsiveContainer width="100%" height="100%">
				<AreaChart
					data={ chartData }
					margin={ { top: 10, right: 10, left: 0, bottom: 0 } }
				>
					<CartesianGrid strokeDasharray="3 3" vertical={ false } />
					<XAxis
						dataKey="hour"
						tick={ { fontSize: 11 } }
						axisLine={ false }
						tickLine={ false }
						tickFormatter={ ( value ) =>
							axisLabel( value, format )
						}
					/>
					<YAxis
						tick={ { fontSize: 11 } }
						axisLine={ false }
						tickLine={ false }
						allowDecimals={ false }
					/>
					<RechartsTooltip
						contentStyle={ TOOLTIP_STYLE }
						formatter={ pointTooltip }
					/>
					<Legend />
					<Area
						type="monotone"
						dataKey="likes"
						stroke={ colors.likes }
						fill={ colors.likes }
						fillOpacity={ 0.1 }
						strokeWidth={ 2 }
						name={ t( 'dashboard.statistics.likes' ) }
					/>
					<Area
						type="monotone"
						dataKey="shares"
						stroke={ colors.shares }
						fill={ colors.shares }
						fillOpacity={ 0.1 }
						strokeWidth={ 2 }
						name={ t( 'dashboard.statistics.shares' ) }
					/>
				</AreaChart>
			</ResponsiveContainer>
		</ChartPanel>
	);
};

export default ActivityOverTimeChart;
