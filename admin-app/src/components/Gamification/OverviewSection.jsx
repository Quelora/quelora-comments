/**
 * Gamification → Overview (specs/gamification.md §6.3): the coins in circulation and the XP earned overall, then the
 * coins minted and burned over a range of days, in total and per day. Takes the place of the economy half of the
 * cloud dashboard's Dashboard tab.
 *
 * SPDX-License-Identifier: MIT
 */
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Alert,
	Box,
	CircularProgress,
	ToggleButton,
	ToggleButtonGroup,
	Typography,
	useTheme,
} from '@mui/material';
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
import { getEconomy } from '../../api/gamification';
import StatsCard from '../Dashboard/StatsCard';
import { TOOLTIP_STYLE } from '../Dashboard/ChartPanel';
import { failureText } from '../Moderation/moderationText';
import { RANGES, rangeStart } from './gamification';

/**
 * @return {Element} The section.
 */
export default function OverviewSection() {
	const { t, i18n } = useTranslation();
	const theme = useTheme();
	const [ days, setDays ] = useState( 30 );
	const [ stats, setStats ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ loading, setLoading ] = useState( true );
	const number = new Intl.NumberFormat( i18n.language );

	useEffect( () => {
		let current = true;
		setLoading( true );
		getEconomy( { from: rangeStart( days ) } )
			.then( ( data ) => {
				if ( current ) {
					setStats( data );
					setError( '' );
				}
			} )
			.catch( ( failure ) => {
				if ( current ) {
					setError(
						failureText( failure, t( 'gamification.load_error' ) )
					);
				}
			} )
			.finally( () => current && setLoading( false ) );
		return () => {
			current = false;
		};
	}, [ days, t ] );

	const currency = stats?.currency?.name || t( 'gamification.coins' );
	const tiles = stats
		? [
				[
					'gamification.overview.circulation',
					stats.totalCirculation,
					'qlc-gamification-circulation',
				],
				[ 'gamification.overview.total_xp', stats.totalLifetimeMinted ],
				[
					'gamification.overview.minted',
					stats.flowStats?.minted_period,
				],
				[
					'gamification.overview.burned',
					stats.flowStats?.burned_period,
				],
				[
					'gamification.overview.transactions',
					stats.flowStats?.transactions_period,
				],
			]
		: [];

	return (
		<Box data-testid="qlc-gamification-overview">
			<Typography variant="body2" color="text.secondary" sx={ { mb: 2 } }>
				{ t( 'gamification.overview.help', { currency } ) }
			</Typography>
			<Box
				sx={ {
					display: 'flex',
					alignItems: 'center',
					flexWrap: 'wrap',
					gap: 1,
					mb: 2,
				} }
			>
				<Typography
					variant="body2"
					component="span"
					id="qlc-gamification-range-label"
				>
					{ t( 'gamification.overview.range' ) }
				</Typography>
				<ToggleButtonGroup
					size="small"
					exclusive
					value={ days }
					onChange={ ( event, value ) => value && setDays( value ) }
					aria-labelledby="qlc-gamification-range-label"
				>
					{ RANGES.map( ( value ) => (
						<ToggleButton
							key={ value }
							value={ value }
							data-testid={ `qlc-gamification-range-${ value }` }
						>
							{ t( `gamification.overview.days_${ value }` ) }
						</ToggleButton>
					) ) }
				</ToggleButtonGroup>
				{ loading && <CircularProgress size={ 20 } /> }
			</Box>
			{ error && (
				<Alert severity="error" sx={ { mb: 2 } }>
					{ error }
				</Alert>
			) }
			{ stats && (
				<>
					<Box
						sx={ {
							display: 'grid',
							gridTemplateColumns:
								'repeat(auto-fill, minmax(180px, 1fr))',
							gap: 2,
							mb: 3,
						} }
					>
						{ tiles.map( ( [ title, value, testId ] ) => (
							<StatsCard
								key={ title }
								title={ title }
								value={ number.format( Number( value ) || 0 ) }
								testId={ testId }
							/>
						) ) }
					</Box>
					<Typography
						variant="subtitle1"
						component="h3"
						sx={ { fontWeight: 600, mb: 1 } }
					>
						{ t( 'gamification.overview.daily' ) }
					</Typography>
					<Box
						sx={ { height: 280, width: '100%', direction: 'ltr' } }
						role="img"
						aria-label={ t( 'gamification.overview.chart_label', {
							minted: number.format(
								stats.flowStats?.minted_period || 0
							),
							burned: number.format(
								stats.flowStats?.burned_period || 0
							),
						} ) }
						data-testid="qlc-gamification-chart"
					>
						<ResponsiveContainer width="100%" height="100%">
							<BarChart
								data={ stats.dailyStats || [] }
								margin={ {
									top: 10,
									right: 10,
									left: 0,
									bottom: 0,
								} }
							>
								<CartesianGrid
									strokeDasharray="3 3"
									vertical={ false }
								/>
								<XAxis
									dataKey="date"
									tick={ { fontSize: 11 } }
									axisLine={ false }
									tickLine={ false }
									tickFormatter={ ( value ) =>
										value.slice( 5 )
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
								/>
								<Legend />
								<Bar
									dataKey="minted"
									name={ t( 'gamification.overview.minted' ) }
									fill={ theme.wp.chart.series[ 0 ] }
								/>
								<Bar
									dataKey="burned"
									name={ t( 'gamification.overview.burned' ) }
									fill={ theme.wp.chart.series[ 1 ] }
								/>
							</BarChart>
						</ResponsiveContainer>
					</Box>
				</>
			) }
		</Box>
	);
}
