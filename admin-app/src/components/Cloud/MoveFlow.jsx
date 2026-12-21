/**
 * "Move to Quelora Cloud": the guided move (task 5.9) over the migration's state machine (specs/cloud-mode.md §6.5,
 * stage 5.7), in steps the administrator can leave and resume. Each step's state is read from what the site reports
 * (`GET /cloud/migration`), so a reload, another administrator or WP-CLI find the move where it is:
 *
 * 1. Plan and account: a link out to the cloud's plans and sign-up page (a setting of the build, app/cloudLinks.js).
 * 2. Connect: paste the connection string and test the connection.
 * 3. Checklist: what can block the switch before the package exists (the old plugin, the connection, the privacy
 *    routes of decision D98), each warning acknowledged; then the move starts (`migrating`).
 * 4. Package: the export, with its progress (it resumes after a reload: the export runs on the site's job queue),
 *    then its upload to Quelora Cloud, also from the job queue, and the cloud's import of it, which is the hand-over
 *    (decision D158; CloudUpload): progress, the cloud's report, and what it did not import. The package can still be
 *    downloaded, as a copy of the site's data.
 * 5. Switch: Quelora Cloud's report again (what it did not import is a warning to acknowledge), the whole checklist,
 *    the warnings acknowledged, and the switch, after which the cloud sends the notification e-mails (decision D106). The page then reloads, so every tab works in cloud mode.
 *
 * Every step that sends something to Quelora Cloud or makes something for it (connect, test, start, export, upload,
 * switch) waits for the acceptance of its terms above the flow (decision D149). While the site moves, the move can be
 * cancelled (back to local mode; nothing is lost).
 *
 * SPDX-License-Identifier: MIT
 */
import { useCallback, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Alert,
	Box,
	Button,
	CircularProgress,
	LinearProgress,
	Step,
	StepContent,
	StepLabel,
	Stepper,
	Typography,
} from '@mui/material';
import {
	ContentCopy as CopyIcon,
	Download as DownloadIcon,
	OpenInNew as OpenInNewIcon,
} from '@mui/icons-material';
import {
	cancelMigration,
	exportForMigration,
	getMigration,
	retryExport,
	startMigration,
	switchMode,
	testConnection,
	uploadPackage,
} from '../../api/cloud';
import useProgressPoll from '../../hooks/useProgressPoll';
import { getBootstrap } from '../../platform/bootstrap';
import { useConfirm } from '../../platform/notify/useConfirm';
import { useNotify } from '../../platform/notify/useNotify';
import Checklist from './Checklist';
import {
	checklistSummary,
	cloudLinks,
	earlyChecks,
	failureOf,
	flowState,
	formatBytes,
	MODES,
	percent,
	readAcknowledged,
	writeAcknowledged,
} from './cloud';
import CloudUpload, { CloudImportReport } from './CloudUpload';
import ConnectForm from './ConnectForm';
import { formatTime } from './format';
import { visuallyHidden } from './PromotionCard';
import StorageNotice from './StorageNotice';
import TestResults from './TestResults';
import useCloudText from './useCloudText';

/**
 * The browser storage key of "I have an account" for a site.
 *
 * @param {string} cid The site's `cid`.
 * @return {string} The key.
 */
const accountKey = ( cid ) => `qlc-cloud-account-${ cid }`;

/**
 * The browser's local storage, or null where it is refused.
 *
 * @return {?Storage} The storage.
 */
function storage() {
	try {
		return window.localStorage;
	} catch {
		return null;
	}
}

/**
 * The page after a switch: the Cloud tab, loaded again so every tab reads the new mode.
 */
function reloadIntoCloudTab() {
	window.location.assign(
		`${ getBootstrap().adminPageUrl }&tab=cloud&section=overview`
	);
}

/**
 * Step 1: a plan and an account.
 *
 * @param {Object}     props
 * @param {() => void} props.onReady      The administrator has an account.
 * @param {?Object}    props.availability `GET /cloud/status` `availability`: the sign-up page it names.
 * @return {Element} The step.
 */
function AccountStep( { onReady, availability } ) {
	const { t, i18n } = useTranslation();
	const { signUpUrl } = cloudLinks( undefined, availability, i18n.language );
	return (
		<Box data-testid="qlc-cloud-step-account-content">
			<Typography variant="body2" sx={ { mb: 1.5 } }>
				{ t( 'cloud.flow.account_text' ) }
			</Typography>
			{ ! signUpUrl && (
				<Typography
					variant="body2"
					color="text.secondary"
					sx={ { mb: 1.5 } }
				>
					{ t( 'cloud.flow.account_no_link' ) }
				</Typography>
			) }
			<Box sx={ { display: 'flex', flexWrap: 'wrap', gap: 1 } }>
				{ signUpUrl && (
					<Button
						variant="outlined"
						href={ signUpUrl }
						target="_blank"
						rel="noopener noreferrer"
						endIcon={ <OpenInNewIcon fontSize="small" /> }
						data-testid="qlc-cloud-sign-up"
					>
						{ t( 'cloud.flow.sign_up' ) }
						<Box component="span" sx={ visuallyHidden }>
							{ t( 'cloud.new_tab' ) }
						</Box>
					</Button>
				) }
				<Button
					variant="contained"
					onClick={ onReady }
					data-testid="qlc-cloud-account-ready"
				>
					{ t( 'cloud.flow.account_ready' ) }
				</Button>
			</Box>
		</Box>
	);
}

/**
 * Step 2: connect and test.
 *
 * @param {Object}     props
 * @param {Object}     props.migration The migration.
 * @param {() => void} props.onChanged Reloads the tab.
 * @param {boolean}    props.locked    Whether Quelora Cloud's terms wait for an acceptance (decision D149).
 * @return {Element} The step.
 */
function ConnectStep( { migration, onChanged, locked } ) {
	const { t } = useTranslation();
	const notify = useNotify();
	const { codeText, errorText } = useCloudText();
	const [ testing, setTesting ] = useState( false );
	const [ result, setResult ] = useState( null );
	const checks = migration.checks || [];
	const connected =
		checks.find( ( check ) => check.id === 'connection' )?.status ===
		'pass';
	const failing = checks.filter(
		( check ) =>
			[ 'widget_secret', 'public_api', 'site_key' ].includes(
				check.id
			) && check.status === 'fail'
	);

	const test = async () => {
		setTesting( true );
		try {
			setResult( await testConnection() );
			onChanged();
		} catch ( failure ) {
			notify( errorText( failure ), 'error' );
		} finally {
			setTesting( false );
		}
	};

	return (
		<Box data-testid="qlc-cloud-step-connect-content">
			{ ! connected ? (
				<>
					<Typography variant="body2" sx={ { mb: 1.5 } }>
						{ t( 'cloud.flow.connect_text' ) }
					</Typography>
					<ConnectForm
						locked={ locked }
						onConnected={ () => {
							notify( t( 'cloud.connect.done' ), 'success' );
							onChanged();
						} }
					/>
				</>
			) : (
				<>
					{ failing.length > 0 && (
						<Alert
							severity="error"
							sx={ { mb: 1.5 } }
							data-testid="qlc-cloud-connect-blockers"
						>
							{ failing.map( ( check ) => (
								<div key={ check.id }>
									{ codeText( check.code ) }
								</div>
							) ) }
						</Alert>
					) }
					<Typography variant="body2" sx={ { mb: 1.5 } }>
						{ t( 'cloud.flow.test_text' ) }
					</Typography>
					<Box
						sx={ { display: 'flex', alignItems: 'center', gap: 1 } }
					>
						<Button
							variant="contained"
							onClick={ test }
							disabled={ testing || locked }
							data-testid="qlc-cloud-flow-test"
						>
							{ t( 'cloud.connection.test' ) }
						</Button>
						{ testing && (
							<CircularProgress
								size={ 20 }
								aria-label={ t( 'cloud.connection.testing' ) }
							/>
						) }
					</Box>
					{ result && <TestResults result={ result } /> }
					<Typography
						variant="body2"
						color="text.secondary"
						sx={ { mt: 1.5 } }
					>
						{ t( 'cloud.flow.replace_hint' ) }
					</Typography>
				</>
			) }
		</Box>
	);
}

/**
 * Step 3: the checks that need no package, the warnings acknowledged, then the move starts.
 *
 * @param {Object}                              props
 * @param {Object}                              props.migration     The migration.
 * @param {Array<string>}                       props.acknowledged  The warnings acknowledged.
 * @param {(code: string, on: boolean) => void} props.onAcknowledge Acknowledges a warning.
 * @param {(migration: Object) => void}         props.onMigration   Receives the migration after a change.
 * @param {boolean}                             props.locked        Whether Quelora Cloud's terms wait for an
 *                                                                  acceptance (decision D149).
 * @return {Element} The step.
 */
function ChecklistStep( {
	migration,
	acknowledged,
	onAcknowledge,
	onMigration,
	locked,
} ) {
	const { t } = useTranslation();
	const notify = useNotify();
	const { errorText } = useCloudText();
	const [ busy, setBusy ] = useState( false );
	const checks = earlyChecks( migration.checks );
	const summary = checklistSummary( checks, acknowledged );

	const start = async () => {
		setBusy( true );
		try {
			onMigration( await startMigration() );
			notify( t( 'cloud.flow.started' ), 'success' );
		} catch ( failure ) {
			notify( errorText( failure ), 'error' );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Box data-testid="qlc-cloud-step-checklist-content">
			<Typography variant="body2" sx={ { mb: 1 } }>
				{ t( 'cloud.flow.checklist_text' ) }
			</Typography>
			<Checklist
				checks={ checks }
				acknowledged={ acknowledged }
				onAcknowledge={ onAcknowledge }
				testId="qlc-cloud-early-checks"
			/>
			<Alert severity="info" sx={ { my: 1.5 } }>
				{ t( 'cloud.flow.start_effects' ) }
			</Alert>
			<Box sx={ { display: 'flex', alignItems: 'center', gap: 1 } }>
				<Button
					variant="contained"
					onClick={ start }
					disabled={ busy || locked || ! summary.allowed }
					data-testid="qlc-cloud-start"
				>
					{ t( 'cloud.flow.start' ) }
				</Button>
				{ busy && <CircularProgress size={ 20 } /> }
				{ ! summary.allowed && (
					<Typography variant="body2" color="text.secondary">
						{ summary.blockers.length
							? t( 'cloud.flow.start_blocked' )
							: t( 'cloud.flow.start_acknowledge' ) }
					</Typography>
				) }
			</Box>
		</Box>
	);
}

/**
 * Step 4: the export and its upload to Quelora Cloud.
 *
 * @param {Object}                      props
 * @param {Object}                      props.migration   The migration.
 * @param {?Object}                     props.storage     Where packages are kept (`GET /cloud/status` `storage`).
 * @param {(migration: Object) => void} props.onMigration Receives the migration after a change.
 * @param {() => void}                  props.onChanged   Reloads the tab.
 * @param {boolean}                     props.locked      Whether Quelora Cloud's terms wait for an acceptance
 *                                                        (decision D149).
 * @return {Element} The step.
 */
function PackageStep( {
	migration,
	storage: kept,
	onMigration,
	onChanged,
	locked,
} ) {
	const { t, i18n } = useTranslation();
	const notify = useNotify();
	const confirm = useConfirm();
	const { errorText } = useCloudText();
	const [ busy, setBusy ] = useState( false );
	const step = Object.fromEntries(
		( migration.steps || [] ).map( ( entry ) => [ entry.id, entry.status ] )
	);
	const exported = migration.export || {};
	const pack = exported.package;
	const progress = percent( exported.progress );

	const act = async ( action, success ) => {
		setBusy( true );
		try {
			const answer = await action();
			if ( answer?.steps ) {
				onMigration( answer );
			} else {
				onChanged();
			}
			if ( success ) {
				notify( success, 'success' );
			}
		} catch ( failure ) {
			notify( errorText( failure ), 'error' );
			onChanged();
		} finally {
			setBusy( false );
		}
	};

	const exportAgain = async () => {
		if (
			step.export === 'done' &&
			! ( await confirm( {
				title: t( 'cloud.flow.export_again_title' ),
				text: t( 'cloud.flow.export_again_text' ),
				confirmText: t( 'cloud.flow.export_again' ),
				cancelText: t( 'client.cancel' ),
				tone: 'danger',
			} ) )
		) {
			return;
		}
		act( exportForMigration );
	};

	const copy = async () => {
		try {
			await window.navigator.clipboard.writeText( pack.sha256 );
			notify( t( 'cloud.flow.copied' ), 'success' );
		} catch {
			notify( t( 'cloud.flow.copy_failed' ), 'error' );
		}
	};

	return (
		<Box data-testid="qlc-cloud-step-package-content">
			<Typography variant="body2" sx={ { mb: 1.5 } }>
				{ t( 'cloud.flow.package_text' ) }
			</Typography>
			{ step.export === 'todo' && (
				<Button
					variant="contained"
					onClick={ () => act( exportForMigration ) }
					disabled={ busy || locked }
					data-testid="qlc-cloud-export"
				>
					{ t( 'cloud.flow.export' ) }
				</Button>
			) }
			{ step.export === 'running' && (
				<Box
					data-testid="qlc-cloud-export-progress"
					sx={ { maxWidth: 520 } }
				>
					<Typography
						variant="body2"
						sx={ { mb: 0.5 } }
						role="status"
					>
						{ progress === null
							? t( 'cloud.flow.exporting' )
							: t( 'cloud.flow.exporting_percent', {
									percent: progress,
								} ) }
					</Typography>
					<LinearProgress
						variant={
							progress === null ? 'indeterminate' : 'determinate'
						}
						value={ progress ?? undefined }
						aria-label={ t( 'cloud.flow.exporting' ) }
					/>
					<Typography
						variant="body2"
						color="text.secondary"
						sx={ { mt: 0.5 } }
					>
						{ t( 'cloud.flow.exporting_help' ) }
					</Typography>
				</Box>
			) }
			{ step.export === 'failed' && (
				<Alert
					severity="error"
					data-testid="qlc-cloud-export-failed"
					action={
						<Box
							sx={ { display: 'flex', gap: 1, flexWrap: 'wrap' } }
						>
							<Button
								color="inherit"
								size="small"
								onClick={ () => act( retryExport ) }
								disabled={ busy || locked }
								data-testid="qlc-cloud-export-retry"
							>
								{ t( 'cloud.flow.export_retry' ) }
							</Button>
							<Button
								color="inherit"
								size="small"
								onClick={ exportAgain }
								disabled={ busy || locked }
							>
								{ t( 'cloud.flow.export_again' ) }
							</Button>
						</Box>
					}
				>
					{ t( 'cloud.flow.export_failed' ) }
					{ exported.error ? ` (${ exported.error })` : '' }
				</Alert>
			) }
			{ step.export === 'done' && pack && (
				<Box
					data-testid="qlc-cloud-package"
					sx={ ( theme ) => ( {
						border: `1px solid ${ theme.wp.border }`,
						p: 2,
						mb: 2,
						maxWidth: 720,
					} ) }
				>
					<Typography
						variant="body2"
						sx={ { fontWeight: 600 } }
						dir="ltr"
					>
						{ pack.file }
					</Typography>
					<Typography
						variant="body2"
						color="text.secondary"
						sx={ { mb: 1 } }
					>
						{ t( 'cloud.flow.package_meta', {
							size: formatBytes( pack.size, i18n.language ),
							created: formatTime(
								pack.createdAt,
								i18n.language
							),
							expires: formatTime(
								pack.expiresAt,
								i18n.language
							),
						} ) }
					</Typography>
					<Typography
						variant="body2"
						component="div"
						sx={ { mb: 1.5 } }
					>
						{ t( 'cloud.flow.sha256' ) }{ ' ' }
						<Box
							component="code"
							dir="ltr"
							data-testid="qlc-cloud-sha256"
							sx={ { overflowWrap: 'anywhere' } }
						>
							{ pack.sha256 }
						</Box>
					</Typography>
					<Box sx={ { display: 'flex', flexWrap: 'wrap', gap: 1 } }>
						<Button
							variant="contained"
							href={ pack.downloadUrl }
							startIcon={ <DownloadIcon /> }
							data-testid="qlc-cloud-download"
						>
							{ t( 'cloud.flow.download' ) }
						</Button>
						<Button startIcon={ <CopyIcon /> } onClick={ copy }>
							{ t( 'cloud.flow.copy_sha256' ) }
						</Button>
						<Button
							onClick={ exportAgain }
							disabled={ busy || locked }
							data-testid="qlc-cloud-export-again"
						>
							{ t( 'cloud.flow.export_again' ) }
						</Button>
					</Box>
				</Box>
			) }
			{ step.export === 'done' && (
				<CloudUpload
					migration={ migration }
					disabled={ busy || locked }
					onUpload={ ( cancel ) =>
						act( () => uploadPackage( cancel ) )
					}
				/>
			) }
			<StorageNotice storage={ kept } />
		</Box>
	);
}

/**
 * Step 5: the whole checklist and the switch.
 *
 * @param {Object}                              props
 * @param {Object}                              props.migration     The migration.
 * @param {Array<string>}                       props.acknowledged  The warnings acknowledged.
 * @param {(code: string, on: boolean) => void} props.onAcknowledge Acknowledges a warning.
 * @param {(migration: Object) => void}         props.onMigration   Receives the migration after a change.
 * @param {() => void}                          props.onSwitched    The site is in cloud mode.
 * @param {boolean}                             props.locked        Whether Quelora Cloud's terms wait for an
 *                                                                  acceptance (decision D149).
 * @return {Element} The step.
 */
function SwitchStep( {
	migration,
	acknowledged,
	onAcknowledge,
	onMigration,
	onSwitched,
	locked,
} ) {
	const { t } = useTranslation();
	const confirm = useConfirm();
	const { codeText, errorText } = useCloudText();
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const checks = migration.checks || [];
	const summary = checklistSummary( checks, acknowledged );

	const run = async () => {
		if (
			! ( await confirm( {
				title: t( 'cloud.flow.switch_title' ),
				text: t( 'cloud.flow.switch_confirm_text' ),
				confirmText: t( 'cloud.flow.switch' ),
				cancelText: t( 'client.cancel' ),
			} ) )
		) {
			return;
		}
		setBusy( true );
		setError( '' );
		try {
			await switchMode( MODES.cloud, summary.warnings );
			onSwitched();
		} catch ( failure ) {
			const { code, data } = failureOf( failure );
			const listed = data.blockers || data.warnings || [];
			setError(
				[
					code === 'cloud_settings'
						? t( 'cloud.flow.cloud_settings', {
								code: data.cloudCode || '',
							} )
						: errorText( failure ),
					...listed.map( ( entry ) => codeText( entry ) ),
				].join( ' ' )
			);
			try {
				onMigration( await getMigration() );
			} catch {
				// The error above stays.
			}
			setBusy( false );
		}
	};

	return (
		<Box data-testid="qlc-cloud-step-switch-content">
			<Typography variant="body2" sx={ { mb: 1 } }>
				{ t( 'cloud.flow.switch_text' ) }
			</Typography>
			{ migration.migration?.handover?.report && (
				<CloudImportReport
					report={ migration.migration.handover.report }
				/>
			) }
			<Checklist
				checks={ checks }
				acknowledged={ acknowledged }
				onAcknowledge={ onAcknowledge }
				disabled={ busy }
				testId="qlc-cloud-checks"
			/>
			<Alert
				severity="info"
				sx={ { my: 1.5 } }
				data-testid="qlc-cloud-switch-emails"
			>
				{ t( 'cloud.flow.switch_effects' ) }
			</Alert>
			{ error && (
				<Alert
					severity="error"
					sx={ { mb: 1.5 } }
					data-testid="qlc-cloud-switch-error"
				>
					{ error }
				</Alert>
			) }
			<Box sx={ { display: 'flex', alignItems: 'center', gap: 1 } }>
				<Button
					variant="contained"
					onClick={ run }
					disabled={ busy || locked || ! summary.allowed }
					data-testid="qlc-cloud-switch"
				>
					{ t( 'cloud.flow.switch' ) }
				</Button>
				{ busy && <CircularProgress size={ 20 } /> }
			</Box>
		</Box>
	);
}

/**
 * @param {Object}                      props
 * @param {Object}                      props.status      `GET /cloud/status`.
 * @param {Object}                      props.migration   `GET /cloud/migration`.
 * @param {(migration: Object) => void} props.onMigration Receives the migration after a change.
 * @param {() => Promise<void>}         props.onChanged   Reloads the status and the migration.
 * @return {Element} The flow.
 */
export default function MoveFlow( {
	status,
	migration,
	onMigration,
	onChanged,
} ) {
	const { t } = useTranslation();
	const confirm = useConfirm();
	const notify = useNotify();
	const { errorText } = useCloudText();
	const cid = status.cid;
	const [ accountReady, setAccountReady ] = useState(
		() => storage()?.getItem( accountKey( cid ) ) === '1'
	);
	const [ acknowledged, setAcknowledged ] = useState( () =>
		readAcknowledged( storage(), cid )
	);
	const flow = flowState( migration, accountReady );
	// Nothing is sent to Quelora Cloud, or made for it, before its terms are accepted (decision D149).
	const locked = ! status.terms?.current;
	const stepStatus = ( id ) =>
		( migration.steps || [] ).find( ( step ) => step.id === id )?.status;
	// The export and the upload run on the site's job queue: followed until they end.
	const working =
		stepStatus( 'export' ) === 'running' ||
		stepStatus( 'upload' ) === 'running';

	const refresh = useCallback( async () => {
		onMigration( await getMigration() );
	}, [ onMigration ] );
	useProgressPoll( refresh, working );

	// A finished export or upload: the status (the checklist summary) reads it too.
	const wasWorking = useRef( working );
	useEffect( () => {
		if ( wasWorking.current && ! working ) {
			onChanged();
		}
		wasWorking.current = working;
	}, [ working, onChanged ] );

	const acknowledge = ( code, on ) => {
		const next = on
			? [ ...new Set( [ ...acknowledged, code ] ) ]
			: acknowledged.filter( ( entry ) => entry !== code );
		setAcknowledged( next );
		writeAcknowledged( storage(), cid, next );
	};

	const ready = () => {
		try {
			storage()?.setItem( accountKey( cid ), '1' );
		} catch {
			// Private browsing: the step is shown again after a reload.
		}
		setAccountReady( true );
	};

	const cancel = async () => {
		if (
			! ( await confirm( {
				title: t( 'cloud.flow.cancel_title' ),
				text: t( 'cloud.flow.cancel_text' ),
				confirmText: t( 'cloud.flow.cancel' ),
				cancelText: t( 'cloud.flow.keep' ),
				tone: 'danger',
			} ) )
		) {
			return;
		}
		try {
			onMigration( await cancelMigration() );
			writeAcknowledged( storage(), cid, [] );
			setAcknowledged( [] );
			notify( t( 'cloud.flow.cancelled' ), 'success' );
			onChanged();
		} catch ( failure ) {
			notify( errorText( failure ), 'error' );
		}
	};

	const switched = () => {
		writeAcknowledged( storage(), cid, [] );
		try {
			storage()?.removeItem( accountKey( cid ) );
		} catch {
			// Nothing kept.
		}
		reloadIntoCloudTab();
	};

	const content = {
		account: (
			<AccountStep
				onReady={ ready }
				availability={ status.availability }
			/>
		),
		connect: (
			<ConnectStep
				migration={ migration }
				onChanged={ onChanged }
				locked={ locked }
			/>
		),
		checklist: (
			<ChecklistStep
				migration={ migration }
				acknowledged={ acknowledged }
				onAcknowledge={ acknowledge }
				onMigration={ onMigration }
				locked={ locked }
			/>
		),
		package: (
			<PackageStep
				migration={ migration }
				storage={ status.storage }
				onMigration={ onMigration }
				onChanged={ onChanged }
				locked={ locked }
			/>
		),
		switch: (
			<SwitchStep
				migration={ migration }
				acknowledged={ acknowledged }
				onAcknowledge={ acknowledge }
				onMigration={ onMigration }
				onSwitched={ switched }
				locked={ locked }
			/>
		),
	};
	const activeStep = flow.current
		? flow.steps.findIndex( ( step ) => step.id === flow.current )
		: flow.steps.length;

	return (
		<Box data-testid="qlc-cloud-flow" data-step={ flow.current || 'done' }>
			<Typography variant="body2" sx={ { mb: 2 } }>
				{ t( 'cloud.flow.lead' ) }
			</Typography>
			<Stepper activeStep={ activeStep } orientation="vertical">
				{ flow.steps.map( ( step ) => (
					<Step
						key={ step.id }
						completed={ step.done }
						data-testid={ `qlc-cloud-step-${ step.id }` }
					>
						<StepLabel
							optional={
								step.done ? (
									<Typography
										variant="caption"
										color="text.secondary"
									>
										{ t( 'cloud.flow.step_done' ) }
									</Typography>
								) : null
							}
						>
							{ t( `cloud.flow.step.${ step.id }` ) }
						</StepLabel>
						<StepContent
							slotProps={ {
								transition: { unmountOnExit: true },
							} }
						>
							{ content[ step.id ] }
						</StepContent>
					</Step>
				) ) }
			</Stepper>
			{ migration.mode === MODES.migrating && (
				<Box
					sx={ ( theme ) => ( {
						mt: 3,
						pt: 2,
						borderTop: `1px solid ${ theme.wp.border }`,
					} ) }
				>
					<Typography variant="body2" sx={ { mb: 1 } }>
						{ t( 'cloud.flow.cancel_help' ) }
					</Typography>
					<Button
						color="error"
						variant="outlined"
						onClick={ cancel }
						data-testid="qlc-cloud-cancel"
					>
						{ t( 'cloud.flow.cancel' ) }
					</Button>
				</Box>
			) }
		</Box>
	);
}
