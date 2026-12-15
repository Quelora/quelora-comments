/**
 * One chart of the Usage tab (stage 10): the daily points of a measure over the last 90 days, drawn as the
 * dashboard draws its series (ChartPanel, recharts, the admin color scheme's colors, decision D79), with the measure's
 * least-squares trend as a dashed line.
 *
 * SPDX-License-Identifier: MIT
 */
import {
	Area,
	Bar,
	CartesianGrid,
	ComposedChart,
	Legend,
	Line,
	ReferenceLine,
	ResponsiveContainer,
	Tooltip as RechartsTooltip,
	XAxis,
	YAxis,
} from 'recharts';
import ChartPanel, { TOOLTIP_STYLE } from '../Dashboard/ChartPanel';

/**
 * A date as the axis shows it: month and day.
 *
 * @param {string} value `YYYY-MM-DD`.
 * @return {string} `MM-DD`.
 */
const shortDate = ( value ) =>
	typeof value === 'string' ? value.slice( 5 ) : value;

/**
 * @param {Object}          props
 * @param {string}          props.title       The title.
 * @param {string}          props.testId      `data-testid` of the panel.
 * @param {Array<Object>}   props.points      The points (usageData.js `usagePoints`).
 * @param {Array<Object>}   props.series      Each `{key, name, color, kind: 'area'|'line'|'bar', stack?, axis?}`.
 * @param {?string}         props.trend       The key of the trend values, or null for none.
 * @param {string}          props.trendName   The trend's legend name.
 * @param {string}          props.trendColor  The trend's color.
 * @param {?Object}         [props.reference] A horizontal line `{value, label}` (drawn when in range).
 * @param {?string}         [props.rightUnit] Whether a right axis exists, for the series with `axis: 'right'`.
 * @param {React.ReactNode} [props.footer]    Under the chart.
 * @return {Element} The chart.
 */
export default function UsageChart( {
	title,
	testId,
	points,
	series,
	trend,
	trendName,
	trendColor,
	reference = null,
	rightUnit = null,
	footer = null,
} ) {
	return (
		<ChartPanel title={ title } testId={ testId } footer={ footer }>
			<ResponsiveContainer width="100%" height="100%">
				<ComposedChart
					data={ points }
					margin={ { top: 10, right: 10, left: 0, bottom: 0 } }
				>
					<CartesianGrid strokeDasharray="3 3" vertical={ false } />
					<XAxis
						dataKey="date"
						tick={ { fontSize: 11 } }
						axisLine={ false }
						tickLine={ false }
						tickFormatter={ shortDate }
						minTickGap={ 16 }
					/>
					<YAxis
						yAxisId="left"
						tick={ { fontSize: 11 } }
						axisLine={ false }
						tickLine={ false }
					/>
					{ rightUnit && (
						<YAxis
							yAxisId="right"
							orientation="right"
							tick={ { fontSize: 11 } }
							axisLine={ false }
							tickLine={ false }
						/>
					) }
					<RechartsTooltip contentStyle={ TOOLTIP_STYLE } />
					<Legend />
					{ series.map( ( item ) => {
						const common = {
							dataKey: item.key,
							name: item.name,
							yAxisId: item.axis || 'left',
							isAnimationActive: false,
						};
						if ( item.kind === 'bar' ) {
							return (
								<Bar
									key={ item.key }
									{ ...common }
									fill={ item.color }
									stackId={ item.stack }
								/>
							);
						}
						if ( item.kind === 'line' ) {
							return (
								<Line
									key={ item.key }
									{ ...common }
									type="monotone"
									stroke={ item.color }
									strokeWidth={ 2 }
									dot={ false }
								/>
							);
						}
						return (
							<Area
								key={ item.key }
								{ ...common }
								type="monotone"
								stroke={ item.color }
								fill={ item.color }
								fillOpacity={ 0.1 }
								strokeWidth={ 2 }
								stackId={ item.stack }
							/>
						);
					} ) }
					{ trend && (
						<Line
							dataKey={ trend }
							name={ trendName }
							yAxisId="left"
							type="linear"
							stroke={ trendColor }
							strokeDasharray="6 4"
							strokeWidth={ 2 }
							dot={ false }
							isAnimationActive={ false }
						/>
					) }
					{ reference && (
						<ReferenceLine
							yAxisId="left"
							y={ reference.value }
							stroke={ trendColor }
							strokeDasharray="2 2"
							label={ {
								value: reference.label,
								fontSize: 11,
								position: 'insideTopRight',
							} }
						/>
					) }
				</ComposedChart>
			</ResponsiveContainer>
		</ChartPanel>
	);
}
