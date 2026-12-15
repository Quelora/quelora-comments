/**
 * A run's status as a chip (specs/admin-ui-porting.md T18). Ported from quelora-dashboard (src/pages/JobsPage.jsx).
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import Chip from '@mui/material/Chip';
import { EMPTY, statusColor } from './jobList';

/**
 * @param {Object} props
 * @param {string} [props.status] The run's status; none shows a dash.
 * @return {Element} The chip.
 */
export default function StatusChip( { status } ) {
	const { t } = useTranslation();

	return (
		<Chip
			label={ status ? t( `jobs.status.${ status }`, status ) : EMPTY }
			size="small"
			color={ statusColor( status ) }
			variant="outlined"
			data-testid="qlc-job-status"
			data-status={ status || '' }
		/>
	);
}
