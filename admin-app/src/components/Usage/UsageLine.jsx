/**
 * One line that points to the Usage tab (stage 10): on the Dashboard, for administrators, and on the Cloud tab's
 * "About Quelora Cloud" card, each with its own text about growth and the hosting.
 *
 * SPDX-License-Identifier: MIT
 */
import { Link, Typography } from '@mui/material';
import AdminLink from '../../platform/router/AdminLink';

/**
 * @param {Object} props
 * @param {string} props.text   The line.
 * @param {string} props.link   The link's text.
 * @param {string} props.testId `data-testid` of the line.
 * @return {Element} The line.
 */
export default function UsageLine( { text, link, testId } ) {
	return (
		<Typography
			variant="body2"
			color="text.secondary"
			data-testid={ testId }
		>
			{ text }{ ' ' }
			<Link
				component={ AdminLink }
				to={ { tab: 'usage' } }
				underline="hover"
				data-testid={ `${ testId }-link` }
			>
				{ link }
			</Link>
		</Typography>
	);
}
