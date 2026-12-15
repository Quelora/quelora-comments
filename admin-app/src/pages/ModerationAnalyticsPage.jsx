/**
 * Moderation analytics (`tab=analytics&section=moderation`, specs/admin-ui-porting.md T17): the language models'
 * token consumption over the range (T4), as totals, a series per day and a share per task. Ported from
 * quelora-dashboard (src/pages/ModerationAnalyticsPage.jsx).
 *
 * Port changes:
 * - No client selector (one site, decision D45). The date range belongs to the analytics tab (AnalyticsPage), so it
 *   stays when the section changes.
 * - Real-time mode refreshes every 30 seconds instead of 5, and not while the browser tab is hidden (usePolling,
 *   decision D59).
 * - The day labels read T4's days as they are (statsData.js `shortDay`); the original showed the day before west of
 *   UTC. A failure shows the API's message.
 * - Grid items use MUI 7's `size` instead of the removed `item xs md` props.
 *
 * SPDX-License-Identifier: MIT
 */
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Alert,
	Box,
	CircularProgress,
	FormControl,
	Grid,
	InputLabel,
	MenuItem,
	Paper,
	Select,
	Stack,
	Typography,
	useTheme,
} from '@mui/material';
import {
	CheckCircleOutline as CompletionIcon,
	DataUsage as TokenIcon,
	Input as PromptIcon,
} from '@mui/icons-material';
import {
	Area,
	AreaChart,
	CartesianGrid,
	Cell,
	Legend,
	Pie,
	PieChart,
	ResponsiveContainer,
	Tooltip as RechartsTooltip,
	XAxis,
	YAxis,
} from 'recharts';
import { fetchModerationAnalytics } from '../api/stats';
import DateRangeSelector from '../components/Common/DateRangeSelector';
import RefreshStatus from '../components/Dashboard/RefreshStatus';
import StatsCard from '../components/Dashboard/StatsCard';
import {
	shortDay,
	taskSlices,
	tokenChartData,
} from '../components/Dashboard/statsData';
import { failureText } from '../components/Moderation/moderationText';
import usePolling from '../hooks/usePolling';

/** The tasks T4 filters by (specs/admin-api.md T4). */
const TASKS = [ 'moderation', 'nolan_analysis' ];

/**
 * A panel's "no data" line.
 *
 * @param {Object} props
 * @param {string} props.text The text.
 * @return {Element} The line.
 */
const NoData = ( { text } ) => (
	<Typography
		color="text.secondary"
		sx={ {
			textAlign: 'center',
			height: 280,
			display: 'flex',
			alignItems: 'center',
			justifyContent: 'center',
		} }
	>
		{ text }
	</Typography>
);

/**
 * @param {Object}                                          props
 * @param {{dateFrom: Date, dateTo: Date}}                  props.dateRange         The analytics tab's range.
 * @param {(range: {dateFrom: Date, dateTo: Date}) => void} props.onDateRangeChange Changes it.
 * @return {Element} The screen.
 */
const ModerationAnalyticsPage = ( { dateRange, onDateRangeChange } ) => {
	const { t } = useTranslation();
	// The series colors follow the admin color scheme (platform/theme/chartColors.js).
	const chart = useTheme().wp.chart;
	const [ taskType, setTaskType ] = useState( 'all' );
	const [ stats, setStats ] = useState( null );
	const [ loading, setLoading ] = useState( false );
	const [ error, setError ] = useState( null );
	const [ isRealTimeActive, setIsRealTimeActive ] = useState( false );
	const [ lastUpdated, setLastUpdated ] = useState( null );
	const lastRequest = useRef( 0 );

	const loadStats = useCallback(
		async ( isBackground ) => {
			const request = ++lastRequest.current;
			if ( ! isBackground ) {
				setLoading( true );
			}
			try {
				const data = await fetchModerationAnalytics(
					null,
					dateRange.dateFrom,
					dateRange.dateTo,
					'all',
					taskType
				);
				if ( request === lastRequest.current ) {
					setStats( data );
					setError( null );
					setLastUpdated( new Date() );
				}
			} catch ( err ) {
				if ( request === lastRequest.current && ! isBackground ) {
					setError( failureText( err, t( 'common.error' ) ) );
					setStats( null );
				}
			} finally {
				if ( request === lastRequest.current ) {
					setLoading( false );
				}
			}
		},
		[ dateRange, taskType, t ]
	);

	useEffect( () => {
		loadStats( false );
	}, [ loadStats ] );

	usePolling( () => loadStats( true ), { enabled: isRealTimeActive } );

	const handleRealTimeToggle = useCallback(
		( isActive ) => {
			setIsRealTimeActive( isActive );
			if ( isActive ) {
				loadStats( true );
			}
		},
		[ loadStats ]
	);

	const totals = stats?.totals || {};
	const byTask = useMemo( () => taskSlices( stats?.byTask ), [ stats ] );
	const chartData = useMemo(
		() => tokenChartData( stats?.timeSeries ),
		[ stats ]
	);

	return (
		<Box data-testid="qlc-moderation-analytics">
			<Box sx={ { mb: 2 } }>
				<Typography variant="h4">
					{ t( 'moderationAnalytics.title' ) }
				</Typography>
				<Typography variant="body1" color="text.secondary">
					{ t( 'moderationAnalytics.subtitle' ) }
				</Typography>
			</Box>

			<Box
				sx={ {
					display: 'flex',
					justifyContent: 'space-between',
					alignItems: 'flex-end',
					mb: 3,
					flexWrap: 'wrap',
					gap: 2,
				} }
			>
				<FormControl size="small" sx={ { minWidth: 200 } }>
					<InputLabel id="qlc-task-filter-label">
						{ t( 'moderationAnalytics.filterByTask' ) }
					</InputLabel>
					<Select
						labelId="qlc-task-filter-label"
						value={ taskType }
						onChange={ ( e ) => {
							setIsRealTimeActive( false );
							setTaskType( e.target.value );
						} }
						label={ t( 'moderationAnalytics.filterByTask' ) }
						data-testid="qlc-task-filter"
					>
						<MenuItem value="all">
							{ t( 'moderationAnalytics.allTasks' ) }
						</MenuItem>
						{ TASKS.map( ( task ) => (
							<MenuItem key={ task } value={ task }>
								{ t( 'moderationAnalytics.task' ) }: { task }
							</MenuItem>
						) ) }
					</Select>
				</FormControl>

				<Box
					sx={ {
						display: 'flex',
						flexDirection: 'column',
						alignItems: 'flex-end',
						gap: 1,
					} }
				>
					<DateRangeSelector
						onRangeChange={ ( range ) => {
							setIsRealTimeActive( false );
							onDateRangeChange( range );
						} }
						dateFrom={ dateRange.dateFrom }
						dateTo={ dateRange.dateTo }
						isRealTimeActive={ isRealTimeActive }
						onRealTimeToggle={ handleRealTimeToggle }
					/>
					<RefreshStatus
						isRealTimeActive={ isRealTimeActive }
						lastUpdated={ lastUpdated }
					/>
				</Box>
			</Box>

			{ loading && ! stats && (
				<Box sx={ { display: 'flex', justifyContent: 'center', p: 4 } }>
					<CircularProgress />
				</Box>
			) }

			{ error && (
				<Alert severity="error" sx={ { mb: 2 } }>
					{ error }
				</Alert>
			) }

			{ stats && (
				<Grid
					container
					spacing={ 3 }
					sx={ {
						opacity: loading ? 0.7 : 1,
						transition: 'opacity 0.3s',
					} }
				>
					<Grid size={ { xs: 12, md: 4 } } sx={ { minWidth: 300 } }>
						<Stack spacing={ 2 }>
							<StatsCard
								title="moderationAnalytics.totalTokens"
								value={ (
									totals.totalTokens || 0
								).toLocaleString() }
								icon={ <TokenIcon /> }
								testId="qlc-kpi-totalTokens"
							/>
							<StatsCard
								title="moderationAnalytics.promptTokens"
								value={ (
									totals.promptTokens || 0
								).toLocaleString() }
								icon={ <PromptIcon /> }
								testId="qlc-kpi-promptTokens"
							/>
							<StatsCard
								title="moderationAnalytics.completionTokens"
								value={ (
									totals.completionTokens || 0
								).toLocaleString() }
								icon={ <CompletionIcon /> }
								testId="qlc-kpi-completionTokens"
							/>
						</Stack>
					</Grid>

					<Grid size={ { xs: 12, md: 4 } } sx={ { minWidth: 300 } }>
						<Paper
							sx={ { p: 2, width: '100%' } }
							data-testid="qlc-token-chart"
						>
							<Typography variant="h6" gutterBottom>
								{ t( 'moderationAnalytics.tokensOverTime' ) }
							</Typography>
							{ chartData.length === 0 ? (
								<NoData
									text={ t( 'common.no_data_available' ) }
								/>
							) : (
								<ResponsiveContainer
									width="100%"
									height={ 380 }
								>
									<AreaChart
										data={ chartData }
										margin={ {
											top: 10,
											right: 30,
											left: 0,
											bottom: 0,
										} }
									>
										<CartesianGrid strokeDasharray="3 3" />
										<XAxis
											dataKey="date"
											tick={ { fontSize: 12 } }
											tickFormatter={ shortDay }
										/>
										<YAxis
											tick={ { fontSize: 12 } }
											allowDecimals={ false }
										/>
										<RechartsTooltip
											formatter={ ( value ) =>
												Number( value ).toLocaleString()
											}
										/>
										<Legend />
										<Area
											type="monotone"
											dataKey="promptTokens"
											name={ t(
												'moderationAnalytics.promptTokens'
											) }
											stackId="1"
											stroke={ chart.likes }
											fill={ chart.likes }
											strokeWidth={ 2 }
										/>
										<Area
											type="monotone"
											dataKey="completionTokens"
											name={ t(
												'moderationAnalytics.completionTokens'
											) }
											stackId="1"
											stroke={ chart.shares }
											fill={ chart.shares }
											strokeWidth={ 2 }
										/>
									</AreaChart>
								</ResponsiveContainer>
							) }
						</Paper>
					</Grid>

					<Grid size={ { xs: 12, md: 4 } } sx={ { minWidth: 300 } }>
						<Paper
							sx={ { p: 2, width: '100%' } }
							data-testid="qlc-task-chart"
						>
							<Typography variant="h6" gutterBottom>
								{ t( 'moderationAnalytics.tokensByTask' ) }
							</Typography>
							{ byTask.length === 0 ? (
								<NoData
									text={ t( 'common.no_data_available' ) }
								/>
							) : (
								<ResponsiveContainer
									width="100%"
									height={ 380 }
								>
									<PieChart>
										<Pie
											data={ byTask }
											dataKey="totalTokens"
											nameKey="_id"
											cx="50%"
											cy="50%"
											outerRadius={ 90 }
											label={ ( {
												_id: task,
												totalTokens,
											} ) =>
												`${ task }: ${ totalTokens.toLocaleString() }`
											}
										>
											{ byTask.map( ( entry, index ) => (
												<Cell
													key={ entry._id }
													fill={
														chart.series[
															index %
																chart.series
																	.length
														]
													}
												/>
											) ) }
										</Pie>
										<RechartsTooltip
											formatter={ ( value ) =>
												Number( value ).toLocaleString()
											}
										/>
										<Legend />
									</PieChart>
								</ResponsiveContainer>
							) }
						</Paper>
					</Grid>
				</Grid>
			) }
		</Box>
	);
};

export default ModerationAnalyticsPage;
