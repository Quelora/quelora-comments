/**
 * The import from Quelora Cloud (stage 5.8, specs/migration-format.md "Import"; task 5.9): the way back from cloud mode
 * and the way in for a cloud site moving to its own WordPress.
 *
 * 1. Upload: the package goes up in slices (`POST /cloud/import/chunk`) with its progress. After a reload the site
 *    knows how much it has: choosing the same file again continues from there (a browser cannot keep the file).
 * 2. Check: the manifest, then each file's checksum, on the site's job queue (followed until done).
 * 3. What stays behind: what the package leaves in the cloud (`excluded`: enterprise counts and fields), its warnings
 *    and the collections the plugin does not import; nothing is written before the administrator confirms, with the
 *    choice for members without an account (a closed site must choose) and, in cloud mode, whether the import
 *    switches the site back to local mode at its end.
 * 4. The import, followed until done (a stopped one continues with Retry), then its report.
 *
 * In cloud mode the package need not be a file: "Bring the data back from Quelora Cloud" (decision D158) has the cloud
 * make it and the site download it from its job queue (`fetching`, followed with its progress, resumed with Retry),
 * then the steps above go on from the check. The site can also go back without importing, once the administrator
 * accepts that what the cloud holds since the switch stays there (`cloud_data_not_imported`).
 *
 * SPDX-License-Identifier: MIT
 */
import { useCallback, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Alert,
	Box,
	Button,
	Checkbox,
	CircularProgress,
	FormControl,
	FormControlLabel,
	FormLabel,
	LinearProgress,
	Radio,
	RadioGroup,
	Table,
	TableBody,
	TableCell,
	TableHead,
	TableRow,
	Typography,
} from '@mui/material';
import {
	CloudDownload as CloudDownloadIcon,
	UploadFile as UploadIcon,
} from '@mui/icons-material';
import {
	checkImport,
	confirmImport,
	deleteImport,
	fetchFromCloud,
	getImport,
	retryImport,
	startUpload,
	switchMode,
	uploadChunk,
} from '../../api/cloud';
import useProgressPoll from '../../hooks/useProgressPoll';
import { getBootstrap } from '../../platform/bootstrap';
import { useConfirm } from '../../platform/notify/useConfirm';
import { useNotify } from '../../platform/notify/useNotify';
import { formatBytes, MODES, nextSlice, percent, resumesUpload } from './cloud';
import { formatTime } from './format';
import StorageNotice from './StorageNotice';
import useCloudText from './useCloudText';

/** The import's states that run on the site's job queue. */
const WORKING = [ 'checking', 'importing' ];

/**
 * The page after the site went back to local mode: the Cloud tab, loaded again so every tab reads the new mode.
 */
function reloadIntoCloudTab() {
	window.location.assign(
		`${ getBootstrap().adminPageUrl }&tab=cloud&section=overview`
	);
}

/** Lists longer than this start folded (a report's samples can hold hundreds of lines). */
const FOLDED = 10;

/**
 * A titled list of short items; a long one is folded under its title and count.
 *
 * @param {Object}        props
 * @param {string}        props.title  The title.
 * @param {Array<string>} props.items  The items.
 * @param {string}        props.testId The list's test id.
 * @return {Element|null} The list.
 */
function Items( { title, items, testId } ) {
	const { i18n } = useTranslation();
	if ( ! items.length ) {
		return null;
	}
	const list = (
		<Box component="ul" sx={ { m: 0, pl: 2.5 } }>
			{ items.map( ( item, index ) => (
				<Typography component="li" variant="body2" key={ index }>
					{ item }
				</Typography>
			) ) }
		</Box>
	);
	if ( items.length > FOLDED ) {
		return (
			<Box component="details" sx={ { mb: 1.5 } } data-testid={ testId }>
				<Typography
					component="summary"
					variant="body2"
					sx={ { fontWeight: 600, cursor: 'pointer' } }
				>
					{ `${ title } (${ new Intl.NumberFormat(
						i18n.language
					).format( items.length ) })` }
				</Typography>
				{ list }
			</Box>
		);
	}
	return (
		<Box sx={ { mb: 1.5 } } data-testid={ testId }>
			<Typography variant="body2" sx={ { fontWeight: 600 } }>
				{ title }
			</Typography>
			{ list }
		</Box>
	);
}

/**
 * Step 3: the package, what stays behind and the confirmation.
 *
 * @param {Object}                                     props
 * @param {Object}                                     props.run       The import.
 * @param {string}                                     props.mode      The site's mode.
 * @param {boolean}                                    props.busy      Whether a request runs.
 * @param {(users: ?string, toLocal: boolean) => void} props.onConfirm Starts the import.
 * @param {() => void}                                 props.onDiscard Forgets the package.
 * @return {Element} The step.
 */
function Ready( { run, mode, busy, onConfirm, onDiscard } ) {
	const { t, i18n } = useTranslation();
	const pack = run.package || {};
	const excluded = run.excluded || {};
	const excludedCollections = Object.entries( excluded.collections || {} );
	const [ users, setUsers ] = useState(
		run.users?.choice || ( run.users?.registration ? 'create' : null )
	);
	const [ toLocal, setToLocal ] = useState( true );
	const collections = Object.entries( pack.collections || {} );

	return (
		<Box data-testid="qlc-cloud-import-ready">
			<Typography
				variant="subtitle1"
				component="h3"
				sx={ { fontWeight: 600, mb: 1 } }
			>
				{ t( 'cloud.import.package' ) }
			</Typography>
			<Typography variant="body2" sx={ { mb: 1 } }>
				{ t( 'cloud.import.package_meta', {
					cid: pack.cid,
					created: formatTime( pack.createdAt, i18n.language ),
					generator: [ pack.generator?.name, pack.generator?.version ]
						.filter( Boolean )
						.join( ' ' ),
				} ) }
			</Typography>
			{ pack.adoptsCid && (
				<Alert
					severity="info"
					sx={ { mb: 1.5 } }
					data-testid="qlc-cloud-import-adopts"
				>
					{ t( 'cloud.import.adopts_cid', { cid: pack.cid } ) }
				</Alert>
			) }
			<Table
				size="small"
				sx={ { mb: 2, maxWidth: 520 } }
				data-testid="qlc-cloud-import-collections"
			>
				<TableHead>
					<TableRow>
						<TableCell>
							{ t( 'cloud.import.collection' ) }
						</TableCell>
						<TableCell align="right">
							{ t( 'cloud.import.documents' ) }
						</TableCell>
					</TableRow>
				</TableHead>
				<TableBody>
					{ collections.map( ( [ name, count ] ) => (
						<TableRow key={ name }>
							<TableCell dir="ltr" sx={ { textAlign: 'start' } }>
								{ name }
							</TableCell>
							<TableCell align="right">
								{ Number( count ).toLocaleString(
									i18n.language
								) }
							</TableCell>
						</TableRow>
					) ) }
				</TableBody>
			</Table>
			<Box data-testid="qlc-cloud-import-behind">
				<Typography
					variant="subtitle1"
					component="h3"
					sx={ { fontWeight: 600, mb: 1 } }
				>
					{ t( 'cloud.import.behind_title' ) }
				</Typography>
				<Typography variant="body2" sx={ { mb: 1 } }>
					{ t( 'cloud.import.behind_text' ) }
				</Typography>
				<Items
					title={ t( 'cloud.import.behind_collections' ) }
					items={ excludedCollections.map( ( [ name, count ] ) =>
						t( 'cloud.import.behind_count', {
							name,
							count: Number( count ).toLocaleString(
								i18n.language
							),
						} )
					) }
					testId="qlc-cloud-import-excluded"
				/>
				<Items
					title={ t( 'cloud.import.behind_fields' ) }
					items={ excluded.fields || [] }
					testId="qlc-cloud-import-fields"
				/>
				<Items
					title={ t( 'cloud.import.not_imported' ) }
					items={ run.notImported || [] }
					testId="qlc-cloud-import-not-imported"
				/>
				<Items
					title={ t( 'cloud.import.warnings' ) }
					items={ run.warnings || [] }
					testId="qlc-cloud-import-warnings"
				/>
				{ ! excludedCollections.length &&
					! ( excluded.fields || [] ).length &&
					! ( run.notImported || [] ).length && (
						<Typography
							variant="body2"
							color="text.secondary"
							sx={ { mb: 1.5 } }
						>
							{ t( 'cloud.import.behind_nothing' ) }
						</Typography>
					) }
			</Box>
			<FormControl sx={ { mb: 1.5, display: 'block' } }>
				<FormLabel id="qlc-cloud-import-users-label">
					{ t( 'cloud.import.users_title' ) }
				</FormLabel>
				<RadioGroup
					aria-labelledby="qlc-cloud-import-users-label"
					value={ users || '' }
					onChange={ ( event ) => setUsers( event.target.value ) }
				>
					<FormControlLabel
						value="create"
						control={
							<Radio
								slotProps={ {
									input: {
										'data-testid':
											'qlc-cloud-import-users-create',
									},
								} }
							/>
						}
						label={ t( 'cloud.import.users_create' ) }
					/>
					<FormControlLabel
						value="unlinked"
						control={
							<Radio
								slotProps={ {
									input: {
										'data-testid':
											'qlc-cloud-import-users-unlinked',
									},
								} }
							/>
						}
						label={ t( 'cloud.import.users_unlinked' ) }
					/>
				</RadioGroup>
				{ run.users?.choiceNeeded && (
					<Typography variant="body2" color="text.secondary">
						{ t( 'cloud.import.users_closed' ) }
					</Typography>
				) }
			</FormControl>
			{ mode === MODES.cloud && (
				<FormControlLabel
					sx={ { mb: 1.5 } }
					control={
						<Checkbox
							checked={ toLocal }
							onChange={ ( event ) =>
								setToLocal( event.target.checked )
							}
							slotProps={ {
								input: {
									'data-testid': 'qlc-cloud-import-switch',
								},
							} }
						/>
					}
					label={ t( 'cloud.import.switch' ) }
				/>
			) }
			<Box
				sx={ {
					display: 'flex',
					flexWrap: 'wrap',
					alignItems: 'center',
					gap: 1,
				} }
			>
				<Button
					variant="contained"
					onClick={ () =>
						onConfirm(
							users,
							mode === MODES.cloud ? toLocal : true
						)
					}
					disabled={ busy || ( run.users?.choiceNeeded && ! users ) }
					data-testid="qlc-cloud-import-confirm"
				>
					{ t( 'cloud.import.confirm' ) }
				</Button>
				<Button
					onClick={ onDiscard }
					disabled={ busy }
					data-testid="qlc-cloud-import-discard"
				>
					{ t( 'cloud.import.discard' ) }
				</Button>
				{ busy && <CircularProgress size={ 20 } /> }
			</Box>
		</Box>
	);
}

/**
 * Step 4's outcome: the report.
 *
 * @param {Object} props
 * @param {Object} props.report The import's report.
 * @return {Element} The report.
 */
function Report( { report } ) {
	const { t, i18n } = useTranslation();
	const number = ( value ) =>
		Number( value || 0 ).toLocaleString( i18n.language );
	const collections = Object.entries( report.collections || {} );
	const posts = report.posts || {};
	const profiles = report.profiles || {};
	const skipped = report.skipped || [];
	const settingsErrors = report.settings?.errors || [];
	return (
		<Box data-testid="qlc-cloud-import-report">
			<Table size="small" sx={ { mb: 2, maxWidth: 640 } }>
				<TableHead>
					<TableRow>
						<TableCell>
							{ t( 'cloud.import.collection' ) }
						</TableCell>
						<TableCell align="right">
							{ t( 'cloud.import.read' ) }
						</TableCell>
						<TableCell align="right">
							{ t( 'cloud.import.imported' ) }
						</TableCell>
						<TableCell align="right">
							{ t( 'cloud.import.skipped' ) }
						</TableCell>
					</TableRow>
				</TableHead>
				<TableBody>
					{ collections.map( ( [ name, stats ] ) => (
						<TableRow key={ name }>
							<TableCell dir="ltr" sx={ { textAlign: 'start' } }>
								{ name }
							</TableCell>
							<TableCell align="right">
								{ number( stats.read ) }
							</TableCell>
							<TableCell align="right">
								{ number( stats.imported ) }
							</TableCell>
							<TableCell align="right">
								{ number( stats.skipped ) }
							</TableCell>
						</TableRow>
					) ) }
				</TableBody>
			</Table>
			<Typography
				variant="body2"
				sx={ { mb: 0.5 } }
				data-testid="qlc-cloud-import-posts"
			>
				{ t( 'cloud.import.posts_linked', {
					linked: number( posts.linked ),
					unlinked: number( posts.unlinked ),
				} ) }
			</Typography>
			<Items
				title={ t( 'cloud.import.posts_unlinked' ) }
				items={ ( posts.sample || [] ).map(
					( post ) => post.title || post.link || post.entity
				) }
				testId="qlc-cloud-import-posts-sample"
			/>
			<Typography
				variant="body2"
				sx={ { mb: 0.5 } }
				data-testid="qlc-cloud-import-profiles"
			>
				{ t( 'cloud.import.profiles_linked', {
					linked: number(
						Object.entries( profiles.outcomes || {} )
							.filter( ( [ outcome ] ) =>
								[
									'linked',
									'author',
									'email',
									'created',
								].includes( outcome )
							)
							.reduce( ( sum, [ , count ] ) => sum + count, 0 )
					),
					created: number( profiles.outcomes?.created ),
					unlinked: number( profiles.unlinked ),
				} ) }
			</Typography>
			<Items
				title={ t( 'cloud.import.profiles_unlinked' ) }
				items={ ( profiles.sample || [] ).map( ( profile ) =>
					t( 'cloud.import.profile_reason', {
						name: profile.name || profile.id,
						reason: t(
							`cloud.import.outcome.${ profile.outcome }`
						),
					} )
				) }
				testId="qlc-cloud-import-profiles-sample"
			/>
			<Items
				title={ t( 'cloud.import.skipped_documents' ) }
				items={ skipped.map( ( entry ) =>
					t( 'cloud.import.skipped_line', {
						collection: entry.collection,
						line: entry.line,
						reason: entry.reason,
					} )
				) }
				testId="qlc-cloud-import-skipped"
			/>
			<Items
				title={ t( 'cloud.import.settings_errors' ) }
				items={ settingsErrors }
				testId="qlc-cloud-import-settings-errors"
			/>
			<Items
				title={ t( 'cloud.import.notes' ) }
				items={ report.notes || [] }
				testId="qlc-cloud-import-notes"
			/>
			{ report.switchError && (
				<Alert severity="warning" sx={ { mb: 1.5 } }>
					{ t( 'cloud.import.switch_error', {
						error: report.switchError,
					} ) }
				</Alert>
			) }
		</Box>
	);
}

/**
 * @param {Object}     props
 * @param {string}     props.mode      The site's mode.
 * @param {?Object}    props.migration `GET /cloud/migration` (the way back's warnings), or null.
 * @param {?Object}    props.storage   Where packages are kept (`GET /cloud/status` `storage`).
 * @param {() => void} props.onChanged Reloads the status and the migration.
 * @return {Element} The section.
 */
export default function ImportSection( {
	mode,
	migration,
	storage,
	onChanged,
} ) {
	const { t, i18n } = useTranslation();
	const confirm = useConfirm();
	const notify = useNotify();
	const { codeText, errorText, problemText } = useCloudText();
	const [ run, setRun ] = useState( null );
	const [ loadError, setLoadError ] = useState( '' );
	const [ file, setFile ] = useState( null );
	const [ uploading, setUploading ] = useState( false );
	const [ sent, setSent ] = useState( 0 );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const mounted = useRef( true );
	const input = useRef( null );

	useEffect( () => {
		mounted.current = true;
		return () => {
			mounted.current = false;
		};
	}, [] );

	const load = useCallback( async () => {
		try {
			const next = await getImport();
			if ( mounted.current ) {
				setRun( next );
				setLoadError( '' );
			}
			return next;
		} catch ( failure ) {
			if ( mounted.current ) {
				setLoadError( errorText( failure ) );
			}
			return null;
		}
	}, [ errorText ] );

	useEffect( () => {
		load();
	}, [ load ] );

	const status = run?.status || 'idle';
	const fetchStopped =
		status === 'fetching' &&
		Boolean( run?.fetch?.problem || run?.fetch?.stopped );
	useProgressPoll(
		load,
		( WORKING.includes( status ) ||
			( status === 'fetching' && ! fetchStopped ) ) &&
			! uploading
	);

	// The import switched the site back to local mode: the whole app reloads into it.
	const [ switchedBack, setSwitchedBack ] = useState( false );
	useEffect( () => {
		if (
			mode === MODES.cloud &&
			status === 'done' &&
			run?.report?.switched
		) {
			setSwitchedBack( true );
		}
	}, [ mode, status, run ] );

	const upload = async ( chosen ) => {
		setError( '' );
		setUploading( true );
		try {
			let current = run;
			if ( ! resumesUpload( chosen, current ) ) {
				current = await startUpload( chosen.size, chosen.name );
			}
			const maxChunk = current.maxChunk;
			let slice = nextSlice( chosen.size, current.received, maxChunk );
			while ( slice && mounted.current ) {
				setSent( slice.start );
				const answer = await uploadChunk(
					slice.start,
					chosen.slice( slice.start, slice.end )
				);
				slice = nextSlice( chosen.size, answer.received, maxChunk );
			}
			if ( ! mounted.current ) {
				return;
			}
			setSent( chosen.size );
			setRun( await checkImport() );
			setFile( null );
		} catch ( failure ) {
			if ( mounted.current ) {
				setError( errorText( failure ) );
				await load();
			}
		} finally {
			if ( mounted.current ) {
				setUploading( false );
			}
		}
	};

	const act = async ( action, success ) => {
		setBusy( true );
		setError( '' );
		try {
			setRun( await action() );
			if ( success ) {
				notify( success, 'success' );
			}
		} catch ( failure ) {
			setError( errorText( failure ) );
			await load();
		} finally {
			setBusy( false );
		}
	};

	const discard = async () => {
		if (
			! ( await confirm( {
				title: t( 'cloud.import.discard_title' ),
				text: t( 'cloud.import.discard_text' ),
				confirmText: t( 'cloud.import.discard' ),
				cancelText: t( 'client.cancel' ),
				tone: 'danger',
			} ) )
		) {
			return;
		}
		await act( deleteImport );
		setFile( null );
	};

	const start = async ( users, toLocal ) => {
		if (
			! ( await confirm( {
				title: t( 'cloud.import.confirm_title' ),
				text: t(
					toLocal && mode === MODES.cloud
						? 'cloud.import.confirm_text_switch'
						: 'cloud.import.confirm_text'
				),
				confirmText: t( 'cloud.import.confirm' ),
				cancelText: t( 'client.cancel' ),
			} ) )
		) {
			return;
		}
		await act( () => confirmImport( users, toLocal ) );
	};

	const backWithoutImport = async () => {
		const warnings = migration?.switchToLocal?.warnings || [];
		if (
			! ( await confirm( {
				title: t( 'cloud.import.without_title' ),
				text:
					warnings.map( ( code ) => codeText( code ) ).join( ' ' ) ||
					t( 'cloud.import.without_text' ),
				confirmText: t( 'cloud.import.without' ),
				cancelText: t( 'client.cancel' ),
				tone: 'danger',
			} ) )
		) {
			return;
		}
		setBusy( true );
		try {
			await switchMode( MODES.local, warnings );
			reloadIntoCloudTab();
		} catch ( failure ) {
			notify( errorText( failure ), 'error' );
			onChanged();
			setBusy( false );
		}
	};

	if ( loadError && ! run ) {
		return (
			<Alert
				severity="error"
				action={
					<Button color="inherit" size="small" onClick={ load }>
						{ t( 'admin.reload' ) }
					</Button>
				}
			>
				{ loadError }
			</Alert>
		);
	}
	if ( ! run ) {
		return (
			<Box sx={ { display: 'flex', justifyContent: 'center', py: 4 } }>
				<CircularProgress />
			</Box>
		);
	}

	const interrupted = status === 'uploading' && ! uploading;
	const chooser = ( label ) => (
		<Box
			sx={ {
				display: 'flex',
				flexWrap: 'wrap',
				alignItems: 'center',
				gap: 1,
			} }
		>
			<input
				ref={ input }
				type="file"
				accept=".zip,application/zip"
				hidden
				data-testid="qlc-cloud-import-file"
				onChange={ ( event ) => {
					setFile( event.target.files?.[ 0 ] || null );
					event.target.value = '';
				} }
			/>
			<Button
				variant="outlined"
				startIcon={ <UploadIcon /> }
				onClick={ () => input.current?.click() }
				disabled={ uploading || busy }
				data-testid="qlc-cloud-import-choose"
			>
				{ label }
			</Button>
			{ file && (
				<Typography
					variant="body2"
					dir="ltr"
					data-testid="qlc-cloud-import-chosen"
				>
					{ file.name } ({ formatBytes( file.size, i18n.language ) })
				</Typography>
			) }
			<Button
				variant="contained"
				onClick={ () => upload( file ) }
				disabled={ ! file || uploading || busy }
				data-testid="qlc-cloud-import-upload"
			>
				{ interrupted && resumesUpload( file, run )
					? t( 'cloud.import.continue_upload' )
					: t( 'cloud.import.upload' ) }
			</Button>
		</Box>
	);

	const uploadPercent = file?.size
		? Math.round( ( 100 * sent ) / file.size )
		: 0;

	return (
		<Box data-testid="qlc-cloud-import" data-status={ status }>
			<Typography variant="body2" sx={ { mb: 2 } }>
				{ mode === MODES.cloud
					? t( 'cloud.import.lead_back' )
					: t( 'cloud.import.lead' ) }
			</Typography>
			{ error && (
				<Alert
					severity="error"
					sx={ { mb: 2 } }
					data-testid="qlc-cloud-import-error"
				>
					{ error }
				</Alert>
			) }
			{ switchedBack && (
				<Alert
					severity="success"
					sx={ { mb: 2 } }
					data-testid="qlc-cloud-import-switched"
					action={
						<Button
							color="inherit"
							size="small"
							onClick={ reloadIntoCloudTab }
						>
							{ t( 'admin.reload' ) }
						</Button>
					}
				>
					{ t( 'cloud.import.switched' ) }
				</Alert>
			) }
			{ uploading && (
				<Box
					sx={ { mb: 2, maxWidth: 520 } }
					data-testid="qlc-cloud-import-uploading"
				>
					<Typography
						variant="body2"
						sx={ { mb: 0.5 } }
						role="status"
					>
						{ t( 'cloud.import.uploading', {
							sent: formatBytes( sent, i18n.language ),
							size: formatBytes( file?.size, i18n.language ),
							percent: uploadPercent,
						} ) }
					</Typography>
					<LinearProgress
						variant="determinate"
						value={ uploadPercent }
						aria-label={ t( 'cloud.import.upload' ) }
					/>
				</Box>
			) }
			{ ! uploading &&
				[ 'idle', 'done' ].includes( status ) &&
				run.fetchAvailable && (
					<Box sx={ { mb: 2 } } data-testid="qlc-cloud-fetch">
						<Button
							variant="contained"
							startIcon={ <CloudDownloadIcon /> }
							onClick={ () => act( fetchFromCloud ) }
							disabled={ busy }
							data-testid="qlc-cloud-fetch-start"
						>
							{ t( 'cloud.import.fetch' ) }
						</Button>
						<Typography
							variant="body2"
							color="text.secondary"
							sx={ { mt: 1.5, mb: 1 } }
						>
							{ t( 'cloud.import.or_upload' ) }
						</Typography>
					</Box>
				) }
			{ ! uploading && [ 'idle', 'done' ].includes( status ) && (
				<Box sx={ { mb: 2 } }>
					{ chooser( t( 'cloud.import.choose' ) ) }
				</Box>
			) }
			{ status === 'fetching' && ! fetchStopped && (
				<Box
					sx={ { mb: 2, maxWidth: 520 } }
					data-testid="qlc-cloud-fetch-progress"
				>
					<Typography
						variant="body2"
						sx={ { mb: 0.5 } }
						role="status"
					>
						{ run.fetch?.phase === 'download' && run.size > 0
							? t( 'cloud.import.fetching', {
									received: formatBytes(
										run.received,
										i18n.language
									),
									size: formatBytes(
										run.size,
										i18n.language
									),
									percent: percent( {
										done: run.received,
										total: run.size,
									} ),
								} )
							: t( 'cloud.import.fetching_export' ) }
					</Typography>
					<LinearProgress
						variant={
							run.fetch?.phase === 'download' && run.size > 0
								? 'determinate'
								: 'indeterminate'
						}
						value={
							run.fetch?.phase === 'download' && run.size > 0
								? percent( {
										done: run.received,
										total: run.size,
									} )
								: undefined
						}
						aria-label={ t( 'cloud.import.fetch' ) }
					/>
					<Typography
						variant="body2"
						color="text.secondary"
						sx={ { mt: 0.5 } }
					>
						{ t( 'cloud.import.working_help' ) }
					</Typography>
				</Box>
			) }
			{ fetchStopped && (
				<Alert
					severity="error"
					sx={ { mb: 2 } }
					data-testid="qlc-cloud-fetch-failed"
					action={
						<Box sx={ { display: 'flex', gap: 1 } }>
							<Button
								color="inherit"
								size="small"
								onClick={ () => act( retryImport ) }
								disabled={ busy }
								data-testid="qlc-cloud-fetch-retry"
							>
								{ t( 'cloud.import.retry' ) }
							</Button>
							<Button
								color="inherit"
								size="small"
								onClick={ discard }
								disabled={ busy }
							>
								{ t( 'cloud.import.discard' ) }
							</Button>
						</Box>
					}
				>
					{ run.fetch?.problem
						? problemText( run.fetch.problem )
						: t( 'cloud.import.fetch_stopped' ) }
					{ run.fetch?.error ? ` (${ run.fetch.error })` : '' }
				</Alert>
			) }
			{ interrupted && (
				<Box
					sx={ { mb: 2 } }
					data-testid="qlc-cloud-import-interrupted"
				>
					<Alert severity="warning" sx={ { mb: 1.5 } }>
						{ t( 'cloud.import.interrupted', {
							file: run.file,
							received: formatBytes(
								run.received,
								i18n.language
							),
							size: formatBytes( run.size, i18n.language ),
						} ) }
					</Alert>
					{ chooser( t( 'cloud.import.choose_same' ) ) }
					<Button
						sx={ { mt: 1 } }
						onClick={ discard }
						disabled={ busy }
					>
						{ t( 'cloud.import.discard' ) }
					</Button>
				</Box>
			) }
			{ WORKING.includes( status ) && (
				<Box
					sx={ { mb: 2, maxWidth: 520 } }
					data-testid="qlc-cloud-import-progress"
				>
					<Typography
						variant="body2"
						sx={ { mb: 0.5 } }
						role="status"
					>
						{ status === 'checking'
							? t( 'cloud.import.checking' )
							: t( 'cloud.import.importing', {
									percent: percent( run.progress ) ?? 0,
								} ) }
					</Typography>
					<LinearProgress
						variant={
							status === 'checking'
								? 'indeterminate'
								: 'determinate'
						}
						value={
							status === 'checking'
								? undefined
								: ( percent( run.progress ) ?? 0 )
						}
						aria-label={ t( 'cloud.import.progress' ) }
					/>
					<Typography
						variant="body2"
						color="text.secondary"
						sx={ { mt: 0.5 } }
					>
						{ t( 'cloud.import.working_help' ) }
					</Typography>
				</Box>
			) }
			{ status === 'refused' && (
				<Alert
					severity="error"
					sx={ { mb: 2 } }
					data-testid="qlc-cloud-import-refused"
					action={
						<Button
							color="inherit"
							size="small"
							onClick={ discard }
							disabled={ busy }
						>
							{ t( 'cloud.import.choose_other' ) }
						</Button>
					}
				>
					{ codeText(
						run.problem?.code
							? `package_${ run.problem.code }`
							: null,
						run.problem?.message
					) }
				</Alert>
			) }
			{ status === 'failed' && (
				<Alert
					severity="error"
					sx={ { mb: 2 } }
					data-testid="qlc-cloud-import-failed"
					action={
						<Box sx={ { display: 'flex', gap: 1 } }>
							<Button
								color="inherit"
								size="small"
								onClick={ () => act( retryImport ) }
								disabled={ busy }
								data-testid="qlc-cloud-import-retry"
							>
								{ t( 'cloud.import.retry' ) }
							</Button>
							<Button
								color="inherit"
								size="small"
								onClick={ discard }
								disabled={ busy }
							>
								{ t( 'cloud.import.discard' ) }
							</Button>
						</Box>
					}
				>
					{ t( 'cloud.import.failed' ) }
					{ run.error ? ` (${ run.error })` : '' }
				</Alert>
			) }
			{ status === 'ready' && (
				<Ready
					run={ run }
					mode={ mode }
					busy={ busy }
					onConfirm={ start }
					onDiscard={ discard }
				/>
			) }
			{ status === 'done' && run.report && (
				<Box sx={ { mt: 2 } }>
					<Typography
						variant="subtitle1"
						component="h3"
						sx={ { fontWeight: 600, mb: 1 } }
					>
						{ t( 'cloud.import.report_title', {
							time: formatTime( run.finishedAt, i18n.language ),
						} ) }
					</Typography>
					<Report report={ run.report } />
					<Button
						onClick={ discard }
						disabled={ busy }
						data-testid="qlc-cloud-import-forget"
					>
						{ t( 'cloud.import.forget' ) }
					</Button>
				</Box>
			) }
			<StorageNotice storage={ storage } />
			{ mode === MODES.cloud && (
				<Box
					sx={ ( theme ) => ( {
						mt: 3,
						pt: 2,
						borderTop: `1px solid ${ theme.wp.border }`,
					} ) }
					data-testid="qlc-cloud-without-import"
				>
					<Typography
						variant="subtitle1"
						component="h3"
						sx={ { fontWeight: 600, mb: 1 } }
					>
						{ t( 'cloud.import.without_title' ) }
					</Typography>
					<Typography variant="body2" sx={ { mb: 1.5 } }>
						{ t( 'cloud.import.without_help' ) }
					</Typography>
					<Button
						color="error"
						variant="outlined"
						onClick={ backWithoutImport }
						disabled={
							busy ||
							uploading ||
							WORKING.includes( status ) ||
							status === 'fetching' ||
							migration?.switchToLocal?.allowed === false
						}
						data-testid="qlc-cloud-back-without-import"
					>
						{ t( 'cloud.import.without' ) }
					</Button>
				</Box>
			) }
		</Box>
	);
}
