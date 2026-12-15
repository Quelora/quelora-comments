/**
 * The line under a statistics screen's date range: when the figures were last loaded, or that real-time mode is on
 * with a spinning icon. Ported from quelora-dashboard, where each statistics screen repeated it inline
 * (StatsCharts.jsx, PostStatsPage.jsx, ModerationAnalyticsPage.jsx). The time is written in the interface
 * language (the original used the browser's, whose "PM" landed at the wrong end of a right-to-left sentence).
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import { Box, Typography } from '@mui/material';
import { Autorenew as AutoRenewIcon } from '@mui/icons-material';
import { MIN_POLL_INTERVAL } from '../../hooks/usePolling';

/**
 * @param {Object}    props
 * @param {boolean}   props.isRealTimeActive Whether real-time mode is on.
 * @param {Date|null} props.lastUpdated      When the figures were last loaded.
 * @return {Element} The line.
 */
export default function RefreshStatus( { isRealTimeActive, lastUpdated } ) {
	const { t, i18n } = useTranslation();

	return (
		<Box
			sx={ {
				display: 'flex',
				alignItems: 'center',
				justifyContent: 'flex-end',
				gap: 1,
			} }
		>
			{ isRealTimeActive && (
				<AutoRenewIcon
					color="primary"
					sx={ {
						fontSize: 16,
						animation: 'qlc-spin 1s linear infinite',
						'@keyframes qlc-spin': {
							from: { transform: 'rotate(0deg)' },
							to: { transform: 'rotate(360deg)' },
						},
					} }
				/>
			) }
			<Typography
				className="last-updated"
				variant="caption"
				data-testid="qlc-last-updated"
			>
				{ isRealTimeActive
					? t( 'dashboard.statistics.realtime_active', {
							interval: MIN_POLL_INTERVAL / 1000,
						} )
					: t( 'dashboard.statistics.last_updated', {
							time:
								lastUpdated?.toLocaleTimeString(
									i18n.language
								) || '--',
						} ) }
			</Typography>
		</Box>
	);
}
