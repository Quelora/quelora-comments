/**
 * The time-of-day row under a dashboard chart: per period an icon and its share of the first count, with both
 * counts in a tooltip. Ported from quelora-dashboard (ActivityOverTimeChart.jsx and HourlyActivityChart.jsx, which
 * repeated it).
 *
 * SPDX-License-Identifier: MIT
 */
import { Fragment } from 'react';
import { Box, Stack, Tooltip, Typography } from '@mui/material';
import {
	Brightness4 as EveningIcon,
	Brightness5 as AfternoonIcon,
	NightsStay as NightIcon,
	WbSunny as MorningIcon,
} from '@mui/icons-material';

/** The icon of each period. */
export const PERIOD_ICONS = {
	earlymorning: NightIcon,
	morning: MorningIcon,
	afternoon: AfternoonIcon,
	evening: EveningIcon,
};

/**
 * @param {Object}                  props
 * @param {Object<string, Object>}  props.breakdown The breakdown (statsData.js `dashboardBreakdown`).
 * @param {[string, string]}        props.counts    The two counts shown, the first one under the icons.
 * @param {(key: string) => string} props.t         Translates.
 * @return {Element} The row.
 */
export default function TimeBreakdown( { breakdown, counts, t } ) {
	return (
		<Box sx={ { mt: 2 } }>
			<Typography variant="subtitle2" gutterBottom>
				{ t( 'dashboard.statistics.time_breakdown' ) }
			</Typography>
			<Stack direction="row" spacing={ 2 } justifyContent="space-between">
				{ Object.entries( breakdown ).map( ( [ period, data ] ) => {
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
									{ counts.map( ( count ) => (
										<Typography
											key={ count }
											variant="caption"
											display="block"
										>
											{ t(
												`dashboard.statistics.${ count }`
											) }
											: { data[ count ] }%
										</Typography>
									) ) }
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
									{ data[ counts[ 0 ] ] }%
								</Typography>
							</Box>
						</Tooltip>
					);
				} ) }
			</Stack>
		</Box>
	);
}
