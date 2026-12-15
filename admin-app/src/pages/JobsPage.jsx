/**
 * The Jobs tab (`tab=jobs`, specs/admin-ui-porting.md T18; specs/admin-api.md §3.6): the plugin's background jobs
 * with their switch, last run and "run now", and the execution log. Ported from quelora-dashboard
 * (src/pages/JobsPage.jsx), same layout, simplified.
 *
 * Port changes: one table of the site's jobs (no system jobs, no enterprise badge, no roles: the tab is for
 * administrators, decision D47); no cron editor, WP-Cron recurrences are fixed (decision D50); the parameters dialog
 * only for a job with a `configSchema`; the switch saves at once; confirmations and results use the app's text-only
 * dialogs and notices (useConfirm, useNotify) with the API's message on failure; a failed load shows in place of
 * the table.
 *
 * "Run now" queues the job; WP-Cron runs it at its next spawn, so its run shows in the log a moment later (the
 * refresh button reads it again).
 *
 * SPDX-License-Identifier: MIT
 */
import { useCallback, useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Alert,
	Box,
	CircularProgress,
	IconButton,
	Paper,
	Tab,
	Table,
	TableBody,
	TableCell,
	TableContainer,
	TableHead,
	TableRow,
	Tabs,
	Typography,
} from '@mui/material';
import { Refresh as RefreshIcon } from '@mui/icons-material';
import { getJobs, triggerJob, updateJob } from '../api/jobs';
import JobLogs from '../components/Jobs/JobLogs';
import JobParamsDialog from '../components/Jobs/JobParamsDialog';
import JobRow from '../components/Jobs/JobRow';
import { failureText } from '../components/Moderation/moderationText';
import { useConfirm } from '../platform/notify/useConfirm';
import { useNotify } from '../platform/notify/useNotify';

const COLUMNS = [
	'job',
	'queue',
	'enabled',
	'cron',
	'last_status',
	'last_run',
	'duration',
];

/**
 * @return {Element} The page.
 */
export default function JobsPage() {
	const { t } = useTranslation();
	const confirm = useConfirm();
	const notify = useNotify();
	const [ tab, setTab ] = useState( 'jobs' );
	const [ jobs, setJobs ] = useState( [] );
	const [ loading, setLoading ] = useState( true );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( '' );
	const [ editing, setEditing ] = useState( null );
	const [ reload, setReload ] = useState( 0 );

	const fetchJobs = useCallback( async () => {
		try {
			const data = await getJobs();
			setJobs( data.jobs || [] );
			setError( '' );
		} catch ( err ) {
			setError( failureText( err, t( 'jobs.errors.load' ) ) );
		} finally {
			setLoading( false );
		}
	}, [ t ] );

	useEffect( () => {
		fetchJobs();
	}, [ fetchJobs ] );

	const save = async ( job, patch ) => {
		setBusy( job.key );
		try {
			await updateJob( job.key, patch );
			await fetchJobs();
			notify( t( 'jobs.success.update' ), 'success' );
			return true;
		} catch ( err ) {
			notify( failureText( err, t( 'jobs.errors.update' ) ), 'error' );
			return false;
		} finally {
			setBusy( '' );
		}
	};

	const handleToggle = ( job ) => save( job, { enabled: ! job.enabled } );

	const handleSaveParams = async ( params ) => {
		if ( await save( editing, { params } ) ) {
			setEditing( null );
		}
	};

	const handleTrigger = async ( job ) => {
		const confirmed = await confirm( {
			title: t( 'jobs.trigger_dialog.title' ),
			text: t( 'jobs.trigger_dialog.message', { jobKey: job.key } ),
			confirmText: t( 'jobs.trigger_dialog.confirm' ),
			cancelText: t( 'jobs.trigger_dialog.cancel' ),
		} );
		if ( ! confirmed ) {
			return;
		}
		setBusy( job.key );
		try {
			await triggerJob( job.key );
			notify( t( 'jobs.success.trigger' ), 'success' );
		} catch ( err ) {
			notify( failureText( err, t( 'jobs.errors.trigger' ) ), 'error' );
		} finally {
			setBusy( '' );
		}
	};

	const handleRefresh = () => {
		if ( tab === 'jobs' ) {
			setLoading( true );
			fetchJobs();
		} else {
			setReload( ( value ) => value + 1 );
		}
	};

	const renderJobs = () => {
		if ( loading ) {
			return (
				<Box
					sx={ { display: 'flex', justifyContent: 'center', py: 4 } }
				>
					<CircularProgress />
				</Box>
			);
		}
		if ( error ) {
			return (
				<Alert severity="error" data-testid="qlc-jobs-error">
					{ error }
				</Alert>
			);
		}

		return (
			<Paper variant="outlined">
				<TableContainer>
					<Table size="small" data-testid="qlc-jobs-table">
						<TableHead>
							<TableRow>
								{ COLUMNS.map( ( column ) => (
									<TableCell key={ column }>
										{ t( `jobs.columns.${ column }` ) }
									</TableCell>
								) ) }
								<TableCell align="right">
									{ t( 'jobs.columns.actions' ) }
								</TableCell>
							</TableRow>
						</TableHead>
						<TableBody>
							{ jobs.map( ( job ) => (
								<JobRow
									key={ job.key }
									job={ job }
									busy={ busy === job.key }
									onToggle={ handleToggle }
									onEdit={ setEditing }
									onTrigger={ handleTrigger }
								/>
							) ) }
						</TableBody>
					</Table>
				</TableContainer>
			</Paper>
		);
	};

	return (
		<Box data-testid="qlc-jobs">
			<Box
				sx={ {
					display: 'flex',
					justifyContent: 'space-between',
					alignItems: 'center',
					mb: 3,
					py: 1,
				} }
			>
				<Box>
					<Typography variant="h4" className="title">
						{ t( 'jobs.title' ) }
					</Typography>
					<Typography variant="body2" color="text.secondary">
						{ t( 'jobs.subtitle' ) }
					</Typography>
				</Box>
				<IconButton
					onClick={ handleRefresh }
					aria-label={ t( 'jobs.refresh' ) }
					data-testid="qlc-jobs-refresh"
				>
					<RefreshIcon />
				</IconButton>
			</Box>
			<Paper elevation={ 0 } sx={ { bgcolor: 'transparent' } }>
				<Tabs
					value={ tab }
					onChange={ ( event, value ) => setTab( value ) }
					sx={ { borderBottom: 1, borderColor: 'divider', mb: 2 } }
				>
					<Tab
						value="jobs"
						label={ t( 'jobs.tabs.jobs' ) }
						data-testid="qlc-jobs-tab-jobs"
					/>
					<Tab
						value="logs"
						label={ t( 'jobs.tabs.logs' ) }
						data-testid="qlc-jobs-tab-logs"
					/>
				</Tabs>
				{ tab === 'jobs' ? (
					renderJobs()
				) : (
					<JobLogs
						jobNames={ jobs.map( ( job ) => job.key ) }
						reload={ reload }
					/>
				) }
			</Paper>
			{ editing && (
				<JobParamsDialog
					job={ editing }
					saving={ busy === editing.key }
					onSave={ handleSaveParams }
					onClose={ () => setEditing( null ) }
				/>
			) }
		</Box>
	);
}
