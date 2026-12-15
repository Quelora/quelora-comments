/**
 * The frame of a dashboard chart: a titled panel with the chart's area and the time-of-day row. Ported from
 * quelora-dashboard (ActivityOverTimeChart.jsx and HourlyActivityChart.jsx, which repeated it); the panel is the
 * theme's (a wp-admin panel, decision D79), so it fits the dark theme too.
 *
 * SPDX-License-Identifier: MIT
 */
import { Box, Paper, Typography } from '@mui/material';

/** The tooltip's style: a WordPress popover (decision D79), in the mode's colors (styles/variables.css). */
export const TOOLTIP_STYLE = {
	fontSize: '12px',
	padding: '8px 12px',
	borderRadius: '4px',
	border: 'none',
	background: 'var(--surface-color)',
	color: 'var(--text-color)',
	boxShadow: 'var(--qlc-popover-shadow)',
};

/**
 * The tooltip's text of a point: the value, and the series name with the point's date.
 *
 * @param {number} value The value.
 * @param {string} name  The series.
 * @param {Object} props The point (`payload`).
 * @return {[string, string]} The value and the label.
 */
export const pointTooltip = ( value, name, props ) => [
	`${ value }`,
	`${ name } on ${ props.payload.fullDate || props.payload.hour }`,
];

/**
 * @param {Object}          props
 * @param {string}          props.title    The title.
 * @param {string}          props.testId   `data-testid` of the panel.
 * @param {React.ReactNode} props.children The chart.
 * @param {React.ReactNode} props.footer   Under the chart.
 * @return {Element} The panel.
 */
export default function ChartPanel( { title, testId, children, footer } ) {
	return (
		<Box
			sx={ {
				flex: '1 1 calc(33.333% - 24px)',
				minWidth: 300,
			} }
			data-testid={ testId }
		>
			<Paper
				elevation={ 0 }
				sx={ {
					p: 2,
					display: 'flex',
					flexDirection: 'column',
					height: '100%',
				} }
			>
				<Typography variant="subtitle1" gutterBottom>
					{ title }
				</Typography>
				<Box
					sx={ {
						flex: 1,
						minHeight: 300,
						height: 300,
						width: '100%',
						position: 'relative',
					} }
				>
					{ children }
				</Box>
				{ footer }
			</Paper>
		</Box>
	);
}
