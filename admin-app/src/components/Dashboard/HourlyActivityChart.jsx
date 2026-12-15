/**
 * The dashboard's comments and replies over the range, as bars. Ported from quelora-dashboard
 * (src/components/Dashboard/HourlyActivityChart.jsx); its frame and time-of-day row are shared with the likes chart
 * (ChartPanel, TimeBreakdown).
 *
 * SPDX-License-Identifier: MIT
 */
import {
	Bar,
	BarChart,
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
const HourlyActivityChart = ( {
	chartData,
	timeBreakdown,
	dateRange,
	colors,
	t,
} ) => {
	const format = axisFormat( dateRange );

	return (
		<ChartPanel
			title={ t( 'dashboard.statistics.comments_replies' ) }
			testId="qlc-hourly-chart"
			footer={
				<TimeBreakdown
					breakdown={ timeBreakdown }
					counts={ [ 'comments', 'replies' ] }
					t={ t }
				/>
			}
		>
			<ResponsiveContainer width="100%" height="100%">
				<BarChart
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
					<Bar
						dataKey="comments"
						fill={ colors.comments }
						fillOpacity={ 0.8 }
						radius={ [ 4, 4, 0, 0 ] }
						name={ t( 'dashboard.statistics.comments' ) }
					/>
					<Bar
						dataKey="replies"
						fill={ colors.replies }
						fillOpacity={ 0.8 }
						radius={ [ 4, 4, 0, 0 ] }
						name={ t( 'dashboard.statistics.replies' ) }
					/>
				</BarChart>
			</ResponsiveContainer>
		</ChartPanel>
	);
};

export default HourlyActivityChart;
