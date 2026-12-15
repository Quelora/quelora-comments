/**
 * A row of the jobs table (specs/admin-ui-porting.md T18): the job, its WP-Cron hook, its switch, its recurrence,
 * its last run, and its actions. Ported from quelora-dashboard (`JobsTable` in src/pages/JobsPage.jsx).
 *
 * Port changes: a read-only job (queued by the plugin itself) shows its badge and a disabled switch; the edit
 * button only shows for a job with parameters (no cron editor, decision D50); no enterprise badge.
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import {
	Chip,
	IconButton,
	Stack,
	Switch,
	TableCell,
	TableRow,
	Tooltip,
	Typography,
	styled,
} from '@mui/material';
import {
	Edit as EditIcon,
	PlayArrow as TriggerIcon,
} from '@mui/icons-material';
import StatusChip from './StatusChip';
import { EMPTY, formatDate, formatDuration, hasParams } from './jobList';

export const StyledTableRow = styled( TableRow )( ( { theme } ) => ( {
	borderBottom: `1px solid ${ theme.palette.divider }`,
	'&:last-child': { borderBottom: 'none' },
	'&:nth-of-type(odd)': { backgroundColor: 'rgba(0, 0, 0, 0.02)' },
	'&:hover': { backgroundColor: theme.palette.action.hover },
	'[data-theme="dark"] &:nth-of-type(odd)': {
		backgroundColor: 'rgba(255, 255, 255, 0.05)',
	},
} ) );

/**
 * @param {Object}                props
 * @param {Object}                props.job       A job of J1.
 * @param {boolean}               props.busy      Whether a change of this job is being saved.
 * @param {(job: Object) => void} props.onToggle  Called with the job when its switch is flipped.
 * @param {(job: Object) => void} props.onEdit    Called with the job to edit its parameters.
 * @param {(job: Object) => void} props.onTrigger Called with the job to run it now.
 * @return {Element} The row.
 */
export default function JobRow( { job, busy, onToggle, onEdit, onTrigger } ) {
	const { t } = useTranslation();

	return (
		<StyledTableRow data-testid={ `qlc-job-${ job.key }` }>
			<TableCell>
				<Stack
					direction="row"
					spacing={ 0.5 }
					alignItems="center"
					flexWrap="wrap"
				>
					<Typography variant="body2" fontFamily="monospace">
						{ job.key }
					</Typography>
					{ job.readOnly && (
						<Chip
							label={ t( 'jobs.readonly_badge' ) }
							size="small"
							variant="outlined"
							color="warning"
						/>
					) }
				</Stack>
			</TableCell>
			<TableCell>
				<Typography
					variant="caption"
					color="text.secondary"
					fontFamily="monospace"
				>
					{ job.queueName }
				</Typography>
			</TableCell>
			<TableCell>
				<Switch
					size="small"
					checked={ !! job.enabled }
					disabled={ job.readOnly || busy }
					onChange={ () => onToggle( job ) }
					slotProps={ {
						input: {
							'aria-label': `${ t( 'jobs.columns.enabled' ) } ${
								job.key
							}`,
							'data-testid': `qlc-job-switch-${ job.key }`,
						},
					} }
				/>
			</TableCell>
			<TableCell>
				<Typography variant="caption" fontFamily="monospace">
					{ job.cronExpression || EMPTY }
				</Typography>
			</TableCell>
			<TableCell>
				<StatusChip status={ job.lastLog?.status } />
			</TableCell>
			<TableCell>
				<Typography variant="caption">
					{ formatDate( job.lastLog?.startedAt ) }
				</Typography>
			</TableCell>
			<TableCell>
				<Typography variant="caption">
					{ formatDuration(
						job.lastLog?.durationMs,
						t( 'jobs.ms' )
					) }
				</Typography>
			</TableCell>
			<TableCell align="right">
				<Stack
					direction="row"
					spacing={ 0.5 }
					justifyContent="flex-end"
				>
					{ hasParams( job ) && (
						<Tooltip title={ t( 'jobs.actions.edit' ) }>
							<IconButton
								size="small"
								onClick={ () => onEdit( job ) }
								aria-label={ t( 'jobs.actions.edit' ) }
							>
								<EditIcon fontSize="small" />
							</IconButton>
						</Tooltip>
					) }
					<Tooltip title={ t( 'jobs.actions.trigger' ) }>
						<IconButton
							size="small"
							color="primary"
							onClick={ () => onTrigger( job ) }
							aria-label={ t( 'jobs.actions.trigger' ) }
							data-testid={ `qlc-job-trigger-${ job.key }` }
						>
							<TriggerIcon fontSize="small" />
						</IconButton>
					</Tooltip>
				</Stack>
			</TableCell>
		</StyledTableRow>
	);
}
