/**
 * The compared posts' interactions per hour, one line per post, for the metric chosen above it, with the
 * time-of-day breakdown of that metric. Ported from quelora-dashboard (src/components/Dashboard/PostTimeChart.jsx).
 *
 * Port changes:
 * - With no interactions in the range it says so; the original drew a made-up "Simulation Data" series.
 * - Day labels follow the interface language (the original always wrote them in Spanish) and the tooltip's label is
 *   the point's date alone (the original prefixed the Spanish "Fecha:").
 * - The chart sizes itself to its panel (`ResponsiveContainer`); the original measured the panel by hand because it
 *   sat in a tab that could be hidden, and the geographic tab is not ported (decision D48).
 *
 * SPDX-License-Identifier: MIT
 */
import { Fragment, useMemo } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Box,
	Button,
	ButtonGroup,
	CircularProgress,
	Paper,
	Stack,
	Tooltip,
	Typography,
	useTheme,
} from '@mui/material';
import {
	CartesianGrid,
	Legend,
	Line,
	LineChart,
	ResponsiveContainer,
	Tooltip as RechartsTooltip,
	XAxis,
	YAxis,
} from 'recharts';
import { TOOLTIP_STYLE } from './ChartPanel';
import { PERIOD_ICONS } from './TimeBreakdown';
import {
	POST_METRICS,
	postBreakdown,
	postChartData,
	postYDomain,
} from './statsData';

/**
 * A metric's label.
 *
 * @param {string}                  metric A key of POST_METRICS.
 * @param {(key: string) => string} t      Translates.
 * @return {string} The label.
 */
const metricLabel = ( metric, t ) =>
	metric === 'total'
		? t( 'dashboard.postStats.metric.total' )
		: t( `dashboard.statistics.${ metric }` );

/**
 * @param {Object}                   props
 * @param {Object<string, Object>}   props.analyzedPostsData T3 answers, by entity.
 * @param {Object<string, string>}   props.postTitlesMap     Post titles, by entity.
 * @param {boolean}                  props.loading           Whether the answers are loading.
 * @param {string}                   props.chartMetric       A key of POST_METRICS.
 * @param {(metric: string) => void} props.onMetricChange    Chooses a metric.
 * @return {Element} The chart.
 */
const PostTimeChart = ( {
	analyzedPostsData = {},
	postTitlesMap = {},
	loading = false,
	chartMetric,
	onMetricChange,
} ) => {
	const { t, i18n } = useTranslation();
	// One color per compared post, from the admin color scheme (platform/theme/chartColors.js).
	const postColors = useTheme().wp.chart.series;

	const formatDay = useMemo( () => {
		const format = new Intl.DateTimeFormat( i18n.language, {
			day: '2-digit',
			month: '2-digit',
			timeZone: 'UTC',
		} );
		return ( day ) => format.format( new Date( `${ day }T00:00:00Z` ) );
	}, [ i18n.language ] );

	const entities = useMemo(
		() => Object.keys( analyzedPostsData ),
		[ analyzedPostsData ]
	);
	const data = useMemo(
		() =>
			postChartData(
				analyzedPostsData,
				postTitlesMap,
				chartMetric,
				formatDay
			),
		[ analyzedPostsData, postTitlesMap, chartMetric, formatDay ]
	);
	const breakdown = useMemo(
		() =>
			postBreakdown(
				Object.values( analyzedPostsData ).flatMap(
					( answer ) => answer?.postStatsByHour || []
				),
				chartMetric
			),
		[ analyzedPostsData, chartMetric ]
	);
	const yDomain = useMemo(
		() => postYDomain( data, entities ),
		[ data, entities ]
	);
	const hasData = data.length > 0;

	let content;
	if ( loading && entities.length > 0 ) {
		content = <CircularProgress />;
	} else if ( entities.length === 0 ) {
		content = (
			<Typography variant="body1">
				{ t( 'dashboard.postStats.selectPostPrompt' ) }
			</Typography>
		);
	} else if ( ! hasData ) {
		content = (
			<Typography variant="body1" data-testid="qlc-post-chart-empty">
				{ t( 'dashboard.postStats.noHourlyData' ) }
			</Typography>
		);
	} else {
		content = (
			<Box sx={ { width: '100%', height: 350 } }>
				<ResponsiveContainer width="100%" height="100%">
					<LineChart
						data={ data }
						margin={ { top: 10, right: 10, left: 0, bottom: 0 } }
					>
						<CartesianGrid
							strokeDasharray="3 3"
							vertical={ false }
						/>
						<XAxis
							dataKey="label"
							tick={ { fontSize: 11 } }
							axisLine={ false }
							tickLine={ false }
							interval="preserveStartEnd"
							angle={ -45 }
							textAnchor="end"
							height={ 80 }
						/>
						<YAxis
							tick={ { fontSize: 11 } }
							axisLine={ false }
							tickLine={ false }
							domain={ yDomain }
							tickCount={ 6 }
							allowDecimals={ false }
							tickFormatter={ ( value ) =>
								value >= 1000
									? `${ ( value / 1000 ).toFixed( 0 ) }k`
									: value
							}
						/>
						<RechartsTooltip
							contentStyle={ TOOLTIP_STYLE }
							formatter={ ( value, name ) => [
								Number( value ).toLocaleString(),
								name,
							] }
						/>
						<Legend />
						{ entities.map( ( entity, index ) => (
							<Line
								key={ entity }
								type="monotone"
								dataKey={ entity }
								stroke={
									postColors[ index % postColors.length ]
								}
								strokeWidth={ 2 }
								name={ postTitlesMap[ entity ] || entity }
								dot={ data.length <= 2 }
								activeDot={ data.length <= 2 }
								connectNulls
							/>
						) ) }
					</LineChart>
				</ResponsiveContainer>
			</Box>
		);
	}

	return (
		<Paper
			elevation={ 0 }
			data-testid="qlc-post-chart"
			sx={ {
				p: 2,
				display: 'flex',
				flexDirection: 'column',
				height: '100%',
				border: 1,
				borderColor: 'divider',
				borderRadius: '8px',
				boxShadow: '0 1px 2px rgba(0, 0, 0, 0.1)',
			} }
		>
			<Stack
				direction={ { xs: 'column', sm: 'row' } }
				justifyContent="space-between"
				alignItems={ { xs: 'flex-start', sm: 'center' } }
				gap={ 1 }
				mb={ 1 }
			>
				<Typography variant="subtitle1" fontWeight={ 500 }>
					{ t( 'dashboard.postStats.evolutionChartTitle' ) }
				</Typography>
				<ButtonGroup
					variant="outlined"
					size="small"
					aria-label={ t( 'dashboard.postStats.metric.total' ) }
				>
					{ POST_METRICS.map( ( metric ) => (
						<Button
							key={ metric }
							onClick={ () => onMetricChange( metric ) }
							variant={
								chartMetric === metric
									? 'contained'
									: 'outlined'
							}
							data-testid={ `qlc-post-metric-${ metric }` }
						>
							{ metricLabel( metric, t ) }
						</Button>
					) ) }
				</ButtonGroup>
			</Stack>

			<Box
				sx={ {
					flex: 1,
					display: 'flex',
					flexDirection: 'column',
					justifyContent: 'center',
					alignItems: 'center',
					minHeight: '300px',
				} }
			>
				{ content }
			</Box>

			{ hasData && ! loading && (
				<Box sx={ { mt: 2 } }>
					<Typography variant="subtitle2" gutterBottom>
						{ t( 'dashboard.statistics.time_breakdown' ) } (
						{ metricLabel( chartMetric, t ) })
					</Typography>
					<Stack
						direction="row"
						spacing={ 2 }
						justifyContent="space-between"
					>
						{ Object.entries( breakdown ).map(
							( [ period, values ] ) => {
								const Icon = PERIOD_ICONS[ period ];
								return (
									<Tooltip
										key={ period }
										title={
											<Fragment>
												<Typography
													variant="caption"
													display="block"
												>
													{ t(
														`dashboard.statistics.${ period }`
													) }
												</Typography>
												<Typography
													variant="caption"
													display="block"
												>
													{ metricLabel(
														chartMetric,
														t
													) }
													:{ ' ' }
													{ values.total.toLocaleString() }{ ' ' }
													({ values.percent }%)
												</Typography>
											</Fragment>
										}
										arrow
									>
										<Box sx={ { textAlign: 'center' } }>
											<Icon fontSize="small" />
											<Typography
												variant="caption"
												display="block"
												color="text.secondary"
											>
												{ values.percent }%
											</Typography>
										</Box>
									</Tooltip>
								);
							}
						) }
					</Stack>
				</Box>
			) }
		</Paper>
	);
};

export default PostTimeChart;
