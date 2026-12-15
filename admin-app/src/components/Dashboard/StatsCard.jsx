/**
 * A KPI tile: a translated title, a value and an icon. Ported from quelora-dashboard
 * (src/components/Dashboard/StatsCard.jsx); its `.stats-card*` rules are in styles/overrides.css.
 *
 * Port change (decision D79): the figure takes wp-admin's heading size and the title its secondary text, from the
 * theme's type scale (the dashboard's sizes in `.stats-card-*` lost to MUI's own).
 *
 * SPDX-License-Identifier: MIT
 */
import { Box, CardContent, Typography, useTheme } from '@mui/material';
import { useTranslation } from 'react-i18next';

/**
 * @param {Object}          props
 * @param {string}          props.title    The title's translation key.
 * @param {React.ReactNode} props.value    The value.
 * @param {Element}         [props.icon]   The icon.
 * @param {string}          [props.testId] `data-testid` of the value.
 * @return {Element} The tile.
 */
const StatsCard = ( { title, value, icon, testId } ) => {
	const { t } = useTranslation();
	const theme = useTheme();

	return (
		<Box
			className="stats-card"
			sx={ {
				backgroundColor: theme.palette.background.paper,
				borderColor: theme.palette.divider,
			} }
		>
			<CardContent
				sx={ {
					display: 'flex',
					justifyContent: 'space-between',
					alignItems: 'flex-start',
					padding: '16px !important',
					'&:last-child': { paddingBottom: '16px !important' },
				} }
			>
				<div>
					<Typography
						className="stats-card-title"
						variant="subtitle2"
						sx={ { fontWeight: 400, color: 'text.secondary' } }
					>
						{ t( title ) }
					</Typography>
					<Typography
						className="stats-card-value"
						variant="h4"
						component="p"
						data-testid={ testId }
					>
						{ value }
					</Typography>
				</div>
				{ icon && <Box className="stats-card-icon">{ icon }</Box> }
			</CardContent>
		</Box>
	);
};

export default StatsCard;
