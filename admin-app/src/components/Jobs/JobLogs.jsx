/**
 * The execution log of the jobs screen (specs/admin-ui-porting.md T18; specs/admin-api.md J2): filters by job and
 * status, the runs newest first, and pages. Ported from quelora-dashboard (the logs tab of src/pages/JobsPage.jsx).
 *
 * Port changes: no client column (one site, decision D45); a failed load shows the API's message in place of the
 * table instead of an alert.
 *
 * SPDX-License-Identifier: MIT
 */
import { useCallback, useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Alert,
	CircularProgress,
	FormControl,
	InputLabel,
	MenuItem,
	Paper,
	Select,
	Stack,
	Table,
	TableBody,
	TableCell,
	TableContainer,
	TableHead,
	TablePagination,
	TableRow,
	Tooltip,
	Typography,
} from '@mui/material';
import { getJobLogs } from '../../api/jobs';
import { failureText } from '../Moderation/moderationText';
import { StyledTableRow } from './JobRow';
import StatusChip from './StatusChip';
import {
	DEFAULT_LOG_LIMIT,
	EMPTY,
	errorMessage,
	formatDate,
	formatDuration,
	formatMetadata,
	LOG_PAGE_SIZES,
	LOG_STATUSES,
} from './jobList';

const COLUMNS = [
	'job',
	'status',
	'started',
	'completed',
	'duration',
	'error',
	'output',
];

/**
 * @param {Object}        props
 * @param {Array<string>} props.jobNames The jobs to filter by.
 * @param {number}        props.reload   Changes when the log must be read again (the refresh button).
 * @return {Element} The log.
 */
export default function JobLogs( { jobNames, reload } ) {
	const { t } = useTranslation();
	const [ logs, setLogs ] = useState( [] );
	const [ total, setTotal ] = useState( 0 );
	const [ page, setPage ] = useState( 0 );
	const [ limit, setLimit ] = useState( DEFAULT_LOG_LIMIT );
	const [ jobName, setJobName ] = useState( '' );
	const [ status, setStatus ] = useState( '' );
	const [ loading, setLoading ] = useState( true );
	const [ error, setError ] = useState( '' );

	const fetchLogs = useCallback( async () => {
		setLoading( true );
		try {
			const data = await getJobLogs( {
				jobName: jobName || undefined,
				status: status || undefined,
				page: page + 1,
				limit,
			} );
			setLogs( data.logs || [] );
			setTotal( data.total || 0 );
			setError( '' );
		} catch ( err ) {
			setError( failureText( err, t( 'jobs.errors.logs' ) ) );
		} finally {
			setLoading( false );
		}
	}, [ t, jobName, status, page, limit ] );

	useEffect( () => {
		fetchLogs();
	}, [ fetchLogs, reload ] );

	const renderRows = () => {
		if ( loading ) {
			return (
				<TableRow>
					<TableCell colSpan={ COLUMNS.length } align="center">
						<CircularProgress size={ 28 } />
					</TableCell>
				</TableRow>
			);
		}
		if ( logs.length === 0 ) {
			return (
				<TableRow data-testid="qlc-job-logs-empty">
					<TableCell colSpan={ COLUMNS.length } align="center">
						<Typography variant="body2" color="text.secondary">
							{ EMPTY }
						</Typography>
					</TableCell>
				</TableRow>
			);
		}

		return logs.map( ( log ) => {
			const message = errorMessage( log.error );
			const output = formatMetadata( log.metadata );

			return (
				<StyledTableRow
					key={ log._id }
					data-testid="qlc-job-log"
					data-job={ log.jobName }
					data-run={ log.bullJobId }
				>
					<TableCell>
						<Typography variant="caption" fontFamily="monospace">
							{ log.jobName }
						</Typography>
					</TableCell>
					<TableCell>
						<StatusChip status={ log.status } />
					</TableCell>
					<TableCell>
						<Typography variant="caption">
							{ formatDate( log.startedAt ) }
						</Typography>
					</TableCell>
					<TableCell>
						<Typography variant="caption">
							{ formatDate( log.completedAt ) }
						</Typography>
					</TableCell>
					<TableCell>
						<Typography variant="caption">
							{ formatDuration( log.durationMs, t( 'jobs.ms' ) ) }
						</Typography>
					</TableCell>
					<TableCell sx={ { maxWidth: 240 } }>
						{ message ? (
							<Tooltip title={ message }>
								<Typography
									variant="caption"
									color="error"
									noWrap
									component="div"
								>
									{ message }
								</Typography>
							</Tooltip>
						) : (
							<Typography variant="caption" color="text.disabled">
								{ t( 'jobs.logs.no_error' ) }
							</Typography>
						) }
					</TableCell>
					<TableCell sx={ { maxWidth: 280 } }>
						<Typography
							variant="caption"
							color={
								output ? 'text.secondary' : 'text.disabled'
							}
							noWrap
							component="div"
						>
							{ output || EMPTY }
						</Typography>
					</TableCell>
				</StyledTableRow>
			);
		} );
	};

	return (
		<>
			<Stack direction="row" spacing={ 2 } sx={ { mb: 2 } }>
				<FormControl size="small" sx={ { minWidth: 180 } }>
					<InputLabel id="qlc-job-logs-job-label">
						{ t( 'jobs.logs.filters.job_name' ) }
					</InputLabel>
					<Select
						labelId="qlc-job-logs-job-label"
						value={ jobName }
						label={ t( 'jobs.logs.filters.job_name' ) }
						onChange={ ( event ) => {
							setJobName( event.target.value );
							setPage( 0 );
						} }
						data-testid="qlc-job-logs-job"
					>
						<MenuItem value="">
							{ t( 'jobs.logs.filters.all_statuses' ) }
						</MenuItem>
						{ jobNames.map( ( name ) => (
							<MenuItem key={ name } value={ name }>
								{ name }
							</MenuItem>
						) ) }
					</Select>
				</FormControl>
				<FormControl size="small" sx={ { minWidth: 150 } }>
					<InputLabel id="qlc-job-logs-status-label">
						{ t( 'jobs.logs.filters.status' ) }
					</InputLabel>
					<Select
						labelId="qlc-job-logs-status-label"
						value={ status }
						label={ t( 'jobs.logs.filters.status' ) }
						onChange={ ( event ) => {
							setStatus( event.target.value );
							setPage( 0 );
						} }
						data-testid="qlc-job-logs-status"
					>
						<MenuItem value="">
							{ t( 'jobs.logs.filters.all_statuses' ) }
						</MenuItem>
						{ LOG_STATUSES.map( ( value ) => (
							<MenuItem key={ value } value={ value }>
								{ t( `jobs.status.${ value }` ) }
							</MenuItem>
						) ) }
					</Select>
				</FormControl>
			</Stack>
			{ error ? (
				<Alert severity="error" data-testid="qlc-job-logs-error">
					{ error }
				</Alert>
			) : (
				<Paper variant="outlined">
					<TableContainer>
						<Table size="small">
							<TableHead>
								<TableRow>
									{ COLUMNS.map( ( column ) => (
										<TableCell key={ column }>
											{ t(
												`jobs.logs.columns.${ column }`
											) }
										</TableCell>
									) ) }
								</TableRow>
							</TableHead>
							<TableBody>{ renderRows() }</TableBody>
						</Table>
					</TableContainer>
					<TablePagination
						component="div"
						count={ total }
						page={ page }
						rowsPerPage={ limit }
						onPageChange={ ( event, next ) => setPage( next ) }
						onRowsPerPageChange={ ( event ) => {
							setLimit( parseInt( event.target.value, 10 ) );
							setPage( 0 );
						} }
						rowsPerPageOptions={ LOG_PAGE_SIZES }
					/>
				</Paper>
			) }
		</>
	);
}
