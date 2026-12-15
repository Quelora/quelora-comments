/**
 * The Usage tab (`tab=usage`, stage 10, specs/usage-capacity.md §4): what the plugin costs this server over the last
 * 90 days, with a trend line on each chart, the hosting facts, the route families of the last week, and the advice in
 * its fixed order (object cache, real cron, less optional work, Quelora Cloud), then the top readers (10.4). In cloud
 * mode it says that the cloud carries the comments' load and shows the measures that still apply to the site.
 *
 * The plugin's own screen (no dashboard original); its charts are drawn as the Dashboard's (ChartPanel, recharts).
 *
 * SPDX-License-Identifier: MIT
 */
import { useCallback, useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Alert,
	Box,
	CircularProgress,
	IconButton,
	Tooltip,
	Typography,
	useTheme,
} from '@mui/material';
import { Refresh as RefreshIcon } from '@mui/icons-material';
import { getUsage } from '../api/usage';
import { failureText } from '../components/Moderation/moderationText';
import AdviceList from '../components/Usage/AdviceList';
import FamiliesTable from '../components/Usage/FamiliesTable';
import HostingFacts from '../components/Usage/HostingFacts';
import TopReaders from '../components/Usage/TopReaders';
import UsageChart from '../components/Usage/UsageChart';
import {
	activeServices,
	hasMeasures,
	megabytes,
	usagePoints,
} from '../components/Usage/usageData';

/**
 * @return {Element} The page.
 */
export default function UsagePage() {
	const { t } = useTranslation();
	const colors = useTheme().wp.chart;
	const [ usage, setUsage ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ loading, setLoading ] = useState( true );

	const load = useCallback( async () => {
		setLoading( true );
		try {
			setUsage( await getUsage() );
			setError( '' );
		} catch ( err ) {
			setError( failureText( err, t( 'usage.error' ) ) );
		} finally {
			setLoading( false );
		}
	}, [ t ] );

	useEffect( () => {
		load();
	}, [ load ] );

	const points = useMemo( () => usagePoints( usage?.days ), [ usage ] );
	const services = useMemo( () => activeServices( points ), [ points ] );
	const series = colors.series;
	const trend = {
		trendName: t( 'usage.charts.trend' ),
		trendColor: series[ 4 ],
	};
	const limit = megabytes( usage?.facts?.memoryLimit );

	return (
		<Box
			sx={ { display: 'flex', flexDirection: 'column', gap: 2 } }
			data-testid="qlc-usage"
		>
			<Box sx={ { display: 'flex', alignItems: 'center', gap: 1 } }>
				<Typography variant="h4" component="h1" sx={ { flex: 1 } }>
					{ t( 'usage.title' ) }
				</Typography>
				<Tooltip title={ t( 'usage.refresh' ) }>
					<span>
						<IconButton
							onClick={ load }
							disabled={ loading }
							aria-label={ t( 'usage.refresh' ) }
							data-testid="qlc-usage-refresh"
						>
							<RefreshIcon />
						</IconButton>
					</span>
				</Tooltip>
			</Box>
			<Box>
				<Typography variant="body1" sx={ { mb: 1 } }>
					{ t( 'usage.lead' ) }
				</Typography>
				<Typography variant="body1">{ t( 'usage.order' ) }</Typography>
			</Box>
			{ error && (
				<Alert severity="error" data-testid="qlc-usage-error">
					{ error }
				</Alert>
			) }
			{ ! usage && ! error && (
				<Box sx={ { display: 'flex', justifyContent: 'center', p: 4 } }>
					<CircularProgress />
				</Box>
			) }
			{ usage && (
				<>
					{ usage.mode === 'cloud' && (
						<Alert severity="info" data-testid="qlc-usage-cloud">
							{ t( 'usage.cloud_note' ) }
						</Alert>
					) }
					<AdviceList items={ usage.advice } />
					<HostingFacts
						facts={ usage.facts || {} }
						queue={ usage.queue || {} }
						week={ usage.week || {} }
						memoryShare={ usage.memoryShare }
						storage={ usage.storage || {} }
					/>
					<Typography variant="body2" color="text.secondary">
						{ usage.sampleRate > 0
							? t( 'usage.sampling', {
									rate: usage.sampleRate,
									days: usage.retentionDays,
								} )
							: t( 'usage.sampling_off' ) }
					</Typography>
					{ ! hasMeasures( points ) && (
						<Alert severity="info" data-testid="qlc-usage-empty">
							{ t( 'usage.empty' ) }
						</Alert>
					) }
					<Box
						sx={ { display: 'flex', flexWrap: 'wrap', gap: 3 } }
						data-testid="qlc-usage-charts"
					>
						<UsageChart
							title={ t( 'usage.charts.requests' ) }
							testId="qlc-usage-chart-requests"
							points={ points }
							series={ [
								{
									key: 'reads',
									name: t( 'usage.charts.reads' ),
									color: series[ 0 ],
									stack: 'requests',
								},
								{
									key: 'writes',
									name: t( 'usage.charts.writes' ),
									color: series[ 1 ],
									stack: 'requests',
								},
							] }
							trend="requestsTrend"
							{ ...trend }
						/>
						<UsageChart
							title={ t( 'usage.charts.time' ) }
							testId="qlc-usage-chart-time"
							points={ points }
							series={ [
								{
									key: 'timeMs',
									name: t( 'usage.charts.time_ms' ),
									color: series[ 0 ],
									kind: 'line',
								},
								{
									key: 'queries',
									name: t( 'usage.charts.queries' ),
									color: series[ 2 ],
									kind: 'line',
									axis: 'right',
								},
							] }
							rightUnit="queries"
							trend="timeMsTrend"
							{ ...trend }
						/>
						<UsageChart
							title={ t( 'usage.charts.memory' ) }
							testId="qlc-usage-chart-memory"
							points={ points }
							series={ [
								{
									key: 'memoryMb',
									name: t( 'usage.charts.memory_mb' ),
									color: series[ 0 ],
									kind: 'line',
								},
							] }
							trend="memoryMbTrend"
							reference={
								limit === null
									? null
									: {
											value: limit,
											label: t( 'usage.charts.limit', {
												limit,
											} ),
										}
							}
							{ ...trend }
						/>
						<UsageChart
							title={ t( 'usage.charts.jobs' ) }
							testId="qlc-usage-chart-jobs"
							points={ points }
							series={ [
								{
									key: 'backlog',
									name: t( 'usage.charts.backlog' ),
									color: series[ 1 ],
									kind: 'bar',
								},
								{
									key: 'lateMinutes',
									name: t( 'usage.charts.late' ),
									color: series[ 0 ],
									kind: 'line',
									axis: 'right',
								},
							] }
							rightUnit="minutes"
							trend={ null }
							{ ...trend }
						/>
						<UsageChart
							title={ t( 'usage.charts.calls' ) }
							testId="qlc-usage-chart-calls"
							points={ points }
							series={ services.map( ( service, index ) => ( {
								key: service,
								name: t( `usage.service.${ service }` ),
								color: series[ index % 4 ],
								stack: 'calls',
							} ) ) }
							trend="callsTrend"
							{ ...trend }
						/>
					</Box>
					<FamiliesTable families={ usage.families || [] } />
					<TopReaders />
				</>
			) }
		</Box>
	);
}
