/**
 * The Usage tab's "Top readers" (stage 10.4, specs/usage-capacity.md §4.4): the addresses with the most anonymous
 * comment list reads over the last hour, day or week, from the read counts of task 6.9, as a bar chart and a table
 * with a "Block" action that adds the address to Settings → Access protection's block list. The route answers only
 * an administrator (`manage_options`), and so is the tab shown.
 *
 * SPDX-License-Identifier: MIT
 */
import { useCallback, useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Alert,
	Box,
	Button,
	Chip,
	Paper,
	Table,
	TableBody,
	TableCell,
	TableContainer,
	TableHead,
	TableRow,
	ToggleButton,
	ToggleButtonGroup,
	Typography,
	useTheme,
} from '@mui/material';
import {
	Bar,
	BarChart,
	CartesianGrid,
	ResponsiveContainer,
	Tooltip as RechartsTooltip,
	XAxis,
	YAxis,
} from 'recharts';
import { addBlockEntry } from '../../api/access';
import { getTopReaders } from '../../api/usage';
import { failureText } from '../Moderation/moderationText';
import { TOOLTIP_STYLE } from '../Dashboard/ChartPanel';
import { useConfirm } from '../../platform/notify/useConfirm';
import { useNotify } from '../../platform/notify/useNotify';

/** The windows, as the route names them. */
export const WINDOWS = [ 'hour', 'day', 'week' ];

/** Addresses the chart shows; the table lists every one the route answers. */
const CHART_ROWS = 10;

/**
 * @return {Element} The panel.
 */
export default function TopReaders() {
	const { t } = useTranslation();
	const color = useTheme().wp.chart.series[ 0 ];
	const [ range, setRange ] = useState( 'day' );
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ blocking, setBlocking ] = useState( '' );
	const confirm = useConfirm();
	const notify = useNotify();

	const load = useCallback(
		async ( name ) => {
			try {
				setData( await getTopReaders( name ) );
				setError( '' );
			} catch ( err ) {
				setError( failureText( err, t( 'usage.readers.error' ) ) );
			}
		},
		[ t ]
	);

	useEffect( () => {
		load( range );
	}, [ load, range ] );

	const block = async ( address ) => {
		const confirmed = await confirm( {
			title: t( 'usage.readers.confirm_title', { address } ),
			text: t( 'usage.readers.confirm_text' ),
			confirmText: t( 'usage.readers.block' ),
			cancelText: t( 'client.cancel' ),
			tone: 'danger',
		} );
		if ( ! confirmed ) {
			return;
		}
		setBlocking( address );
		try {
			await addBlockEntry( address, t( 'usage.readers.note' ) );
			notify(
				t( 'usage.readers.blocked_notice', { address } ),
				'success'
			);
			await load( range );
		} catch ( err ) {
			notify(
				failureText( err, t( 'usage.readers.block_error' ) ),
				'error'
			);
		} finally {
			setBlocking( '' );
		}
	};

	const readers = data?.readers || [];
	const rounded = data && data.counting !== 'database';
	const hours = Math.round( ( data?.retentionSeconds || 0 ) / 3600 );

	return (
		<Paper elevation={ 0 } sx={ { p: 2 } } data-testid="qlc-usage-readers">
			<Box
				sx={ {
					display: 'flex',
					alignItems: 'center',
					flexWrap: 'wrap',
					gap: 1,
					mb: 1,
				} }
			>
				<Typography
					variant="h6"
					component="h2"
					sx={ { flex: '1 1 auto' } }
				>
					{ t( 'usage.readers.title' ) }
				</Typography>
				<ToggleButtonGroup
					size="small"
					exclusive
					value={ range }
					onChange={ ( event, value ) => value && setRange( value ) }
					aria-label={ t( 'usage.readers.window' ) }
				>
					{ WINDOWS.map( ( name ) => (
						<ToggleButton
							key={ name }
							value={ name }
							disabled={ data?.windows?.[ name ] === false }
							data-testid={ `qlc-usage-readers-${ name }` }
						>
							{ t( `usage.readers.windows.${ name }` ) }
						</ToggleButton>
					) ) }
				</ToggleButtonGroup>
			</Box>
			<Typography variant="body2" color="text.secondary" sx={ { mb: 1 } }>
				{ t( 'usage.readers.lead', { hours } ) }
				{ data && ' ' }
				{ data &&
					( rounded
						? t( 'usage.readers.rounded' )
						: t( 'usage.readers.sampled' ) ) }
			</Typography>
			{ error && (
				<Alert severity="error" sx={ { mb: 1 } }>
					{ error }
				</Alert>
			) }
			{ data && readers.length === 0 && (
				<Typography
					variant="body2"
					color="text.secondary"
					data-testid="qlc-usage-readers-empty"
				>
					{ t( 'usage.readers.none' ) }
				</Typography>
			) }
			{ readers.length > 0 && (
				<>
					<Box
						sx={ {
							height:
								40 +
								28 * Math.min( CHART_ROWS, readers.length ),
							width: '100%',
						} }
						data-testid="qlc-usage-readers-chart"
					>
						<ResponsiveContainer width="100%" height="100%">
							<BarChart
								data={ readers.slice( 0, CHART_ROWS ) }
								layout="vertical"
								margin={ {
									top: 0,
									right: 16,
									left: 8,
									bottom: 0,
								} }
							>
								<CartesianGrid
									strokeDasharray="3 3"
									horizontal={ false }
								/>
								<XAxis
									type="number"
									tick={ { fontSize: 11 } }
									axisLine={ false }
									tickLine={ false }
									allowDecimals={ false }
								/>
								<YAxis
									type="category"
									dataKey="address"
									width={ 150 }
									tick={ { fontSize: 11 } }
									axisLine={ false }
									tickLine={ false }
								/>
								<RechartsTooltip
									contentStyle={ TOOLTIP_STYLE }
								/>
								<Bar
									dataKey="reads"
									name={ t( 'usage.readers.reads' ) }
									fill={ color }
									isAnimationActive={ false }
								/>
							</BarChart>
						</ResponsiveContainer>
					</Box>
					<TableContainer>
						<Table size="small">
							<TableHead>
								<TableRow>
									<TableCell>
										{ t( 'usage.readers.address' ) }
									</TableCell>
									<TableCell align="right">
										{ t( 'usage.readers.reads' ) }
									</TableCell>
									<TableCell>
										{ t( 'usage.readers.last_seen' ) }
									</TableCell>
									<TableCell align="right">
										<span className="screen-reader-text">
											{ t( 'usage.readers.action' ) }
										</span>
									</TableCell>
								</TableRow>
							</TableHead>
							<TableBody>
								{ readers.map( ( row ) => (
									<TableRow
										key={ row.address }
										data-testid={ `qlc-usage-reader-${ row.address }` }
									>
										<TableCell>
											<code>{ row.address }</code>
										</TableCell>
										<TableCell align="right">
											{ row.reads }
										</TableCell>
										<TableCell>
											{ new Date(
												row.lastSeen
											).toLocaleString() }
										</TableCell>
										<TableCell align="right">
											{ row.blocked ? (
												<Chip
													size="small"
													label={ t(
														'usage.readers.blocked'
													) }
												/>
											) : (
												<Button
													size="small"
													variant="outlined"
													color="error"
													disabled={ blocking !== '' }
													onClick={ () =>
														block( row.address )
													}
													aria-label={ t(
														'usage.readers.block_label',
														{ address: row.address }
													) }
												>
													{ t(
														'usage.readers.block'
													) }
												</Button>
											) }
										</TableCell>
									</TableRow>
								) ) }
							</TableBody>
						</Table>
					</TableContainer>
				</>
			) }
		</Paper>
	);
}
