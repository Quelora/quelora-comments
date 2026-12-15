/**
 * Gamification → Packs (specs/gamification.md §6.13, §7, task 7.5): imports a cosmetic pack (`.gpack`), whose items
 * are added to the shop or update the items of the same name, with their frame images.
 *
 * - A file goes up in slices no larger than the site accepts (shared hosts cap the size of a request), so a pack of
 *   hundreds of megabytes arrives on a host with a small upload limit; after a reload the upload continues when the
 *   same file is chosen again. A pack can also come from an `https` address, which the site downloads itself.
 * - The site checks the whole archive before it writes anything, then imports the items in the background (the
 *   `gamification-pack-import` job); the screen follows it every few seconds while it runs, also after a reload.
 * - A pack with items of the same name as shop items stops after the checks: the screen lists what it would change
 *   (price, sale, image) and imports it only when the administrator accepts.
 * - The report counts the items added, updated and failed and the images stored, reused and removed, and explains each
 *   failed item and each refusal in the administrator's language.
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
	Link,
	Paper,
	Table,
	TableBody,
	TableCell,
	TableContainer,
	TableHead,
	TableRow,
	Typography,
} from '@mui/material';
import { UploadFile as UploadIcon } from '@mui/icons-material';
import {
	completePackUpload,
	confirmPackImport,
	forgetPackImport,
	getPackImport,
	importPackFromUrl,
	startPackUpload,
	uploadPackChunk,
} from '../../api/gamification';
import useProgressPoll from '../../hooks/useProgressPoll';
import { useConfirm } from '../../platform/notify/useConfirm';
import AdminLink from '../../platform/router/AdminLink';
import CustomTextField from '../Common/CustomTextField';
import { failureOf, formatBytes, nextSlice, percent } from '../Cloud/cloud';
import {
	PACK_ACCEPT,
	PACK_WORKING,
	packCodeKey,
	packStepKey,
	routeOf,
} from './gamification';

/**
 * Whether a file is the one an interrupted upload was sending: same name and size.
 *
 * @param {?File}   file The chosen file.
 * @param {?Object} run  The import.
 * @return {boolean} Whether the upload continues with it.
 */
function resumes( file, run ) {
	return Boolean(
		file &&
		run &&
		run.status === 'uploading' &&
		run.source === 'upload' &&
		run.file === file.name &&
		run.size === file.size
	);
}

/**
 * The texts of codes: a known code in the administrator's language, else the server's English text.
 *
 * @return {{codeText: (code: ?string, fallback: ?string) => string, errorText: (error: unknown) => string}} Texts.
 */
function usePackText() {
	const { t } = useTranslation();
	const codeText = useCallback(
		( code, fallback ) => {
			const key = packCodeKey( code );
			if ( key ) {
				return t( key );
			}
			return fallback || t( 'gamification.packs.code.unknown' );
		},
		[ t ]
	);
	const errorText = useCallback(
		( error ) => {
			const { code, text } = failureOf( error );
			return codeText( code, text );
		},
		[ codeText ]
	);
	return { codeText, errorText };
}

/**
 * The report of a finished import: the counts, the items that failed and the warnings.
 *
 * @param {Object}                                       props
 * @param {Object}                                       props.run      The import.
 * @param {(code: ?string, fallback: ?string) => string} props.codeText Explains a code.
 * @param {() => void}                                   props.onForget Dismisses the report.
 * @param {boolean}                                      props.busy     Whether an action runs.
 * @return {Element} The report.
 */
function Report( { run, codeText, onForget, busy } ) {
	const { t, i18n } = useTranslation();
	const number = new Intl.NumberFormat( i18n.language );
	const counts = [
		[ 'inserted', run.summary.inserted ],
		[ 'updated', run.summary.updated ],
		[ 'failed', run.summary.failed ],
		[ 'stored', run.images.stored ],
		[ 'reused', run.images.reused ],
		[ 'removed', run.images.removed ],
	];
	return (
		<Box data-testid="qlc-gamification-packs-report">
			<Alert
				severity={ run.summary.failed > 0 ? 'warning' : 'success' }
				sx={ { mb: 2 } }
				role="status"
			>
				{ t( 'gamification.packs.done', {
					file: run.file,
					count: run.summary.total,
				} ) }
			</Alert>
			<Box
				component="dl"
				sx={ {
					display: 'grid',
					gridTemplateColumns: {
						xs: 'repeat(2, minmax(0, 1fr))',
						sm: 'repeat(3, minmax(0, 1fr))',
					},
					gap: 1.5,
					m: 0,
					mb: 2,
					maxWidth: 640,
				} }
			>
				{ counts.map( ( [ key, value ] ) => (
					<Paper
						key={ key }
						variant="outlined"
						sx={ { p: 1.5 } }
						data-testid={ `qlc-gamification-packs-count-${ key }` }
					>
						<Typography
							component="dt"
							variant="body2"
							color="text.secondary"
						>
							{ t( `gamification.packs.count.${ key }` ) }
						</Typography>
						<Typography
							component="dd"
							variant="h6"
							sx={ { m: 0, fontWeight: 600 } }
						>
							{ number.format( value ) }
						</Typography>
					</Paper>
				) ) }
			</Box>
			{ run.errors.length > 0 && (
				<Box sx={ { mb: 2 } }>
					<Typography
						variant="subtitle2"
						component="h3"
						id="qlc-gamification-packs-errors-title"
						sx={ { mb: 1 } }
					>
						{ t( 'gamification.packs.errors_title' ) }
					</Typography>
					<TableContainer
						component={ Paper }
						variant="outlined"
						sx={ { maxWidth: 760, maxHeight: 360 } }
					>
						<Table
							size="small"
							stickyHeader
							aria-labelledby="qlc-gamification-packs-errors-title"
							data-testid="qlc-gamification-packs-errors"
						>
							<TableHead>
								<TableRow>
									<TableCell>
										{ t( 'gamification.packs.item' ) }
									</TableCell>
									<TableCell>
										{ t( 'gamification.packs.reason' ) }
									</TableCell>
								</TableRow>
							</TableHead>
							<TableBody>
								{ run.errors.map( ( error, index ) => (
									<TableRow key={ index }>
										<TableCell>
											{ error.name ||
												t(
													'gamification.packs.no_name'
												) }
										</TableCell>
										<TableCell data-code={ error.code }>
											{ codeText(
												error.code,
												error.error
											) }
										</TableCell>
									</TableRow>
								) ) }
							</TableBody>
						</Table>
					</TableContainer>
					{ run.summary.failed > run.errors.length && (
						<Typography
							variant="body2"
							color="text.secondary"
							sx={ { mt: 1 } }
						>
							{ t( 'gamification.packs.more_errors', {
								count: run.summary.failed - run.errors.length,
							} ) }
						</Typography>
					) }
				</Box>
			) }
			{ run.warnings.length > 0 && (
				<Box sx={ { mb: 2 } }>
					<Typography
						variant="subtitle2"
						component="h3"
						sx={ { mb: 1 } }
					>
						{ t( 'gamification.packs.warnings_title' ) }
					</Typography>
					<Box
						component="ul"
						sx={ { m: 0, pl: 3 } }
						data-testid="qlc-gamification-packs-warnings"
					>
						{ run.warnings.map( ( warning, index ) => (
							<Typography
								component="li"
								variant="body2"
								key={ index }
							>
								{ warning.name
									? `${ warning.name }: ${ codeText(
											warning.code,
											warning.warning
										) }`
									: codeText(
											warning.code,
											warning.warning
										) }
							</Typography>
						) ) }
					</Box>
				</Box>
			) }
			<Box sx={ { display: 'flex', flexWrap: 'wrap', gap: 1 } }>
				<Button
					component={ AdminLink }
					to={ routeOf( 'shop' ) }
					variant="outlined"
				>
					{ t( 'gamification.packs.open_shop' ) }
				</Button>
				<Button
					onClick={ onForget }
					disabled={ busy }
					data-testid="qlc-gamification-packs-forget"
				>
					{ t( 'gamification.packs.forget' ) }
				</Button>
			</Box>
		</Box>
	);
}

/**
 * A pack waiting for the administrator: the shop items it overwrites, as they are and as it makes them.
 *
 * @param {Object}     props
 * @param {Object}     props.run      The import, in `review`.
 * @param {() => void} props.onApply  Accepts the overwrites.
 * @param {() => void} props.onCancel Forgets the import.
 * @param {boolean}    props.busy     Whether an action runs.
 * @return {Element} The review.
 */
function Review( { run, onApply, onCancel, busy } ) {
	const { t, i18n } = useTranslation();
	const number = new Intl.NumberFormat( i18n.language );
	const yesNo = ( value ) =>
		value ? t( 'gamification.packs.yes' ) : t( 'gamification.packs.no' );
	const listed = run.overwrites || [];
	return (
		<Box sx={ { mb: 2 } } data-testid="qlc-gamification-packs-review">
			<Alert
				severity="warning"
				sx={ { mb: 2, maxWidth: 760 } }
				role="status"
			>
				<Typography
					variant="subtitle2"
					component="h3"
					id="qlc-gamification-packs-review-title"
				>
					{ t( 'gamification.packs.review_title' ) }
				</Typography>
				{ t( 'gamification.packs.review_text', {
					file: run.file,
					count: run.overwriteCount,
				} ) }
			</Alert>
			<TableContainer
				component={ Paper }
				variant="outlined"
				sx={ { maxWidth: 900, maxHeight: 420, mb: 1 } }
			>
				<Table
					size="small"
					stickyHeader
					aria-labelledby="qlc-gamification-packs-review-title"
					data-testid="qlc-gamification-packs-overwrites"
				>
					<TableHead>
						<TableRow>
							<TableCell>
								{ t( 'gamification.packs.item' ) }
							</TableCell>
							<TableCell>
								{ t( 'gamification.packs.price_now' ) }
							</TableCell>
							<TableCell>
								{ t( 'gamification.packs.price_after' ) }
							</TableCell>
							<TableCell>
								{ t( 'gamification.packs.sale_now' ) }
							</TableCell>
							<TableCell>
								{ t( 'gamification.packs.sale_after' ) }
							</TableCell>
							<TableCell>
								{ t( 'gamification.packs.image' ) }
							</TableCell>
						</TableRow>
					</TableHead>
					<TableBody>
						{ listed.map( ( entry, index ) => (
							<TableRow key={ index } data-name={ entry.name }>
								<TableCell>
									<bdi>{ entry.name }</bdi>
								</TableCell>
								<TableCell>
									{ number.format(
										entry.current.priceCoins
									) }
								</TableCell>
								<TableCell>
									{ entry.incoming.priceCoins === null
										? t(
												'gamification.packs.price_invalid'
											)
										: number.format(
												entry.incoming.priceCoins
											) }
								</TableCell>
								<TableCell>
									{ yesNo( entry.current.active ) }
								</TableCell>
								<TableCell>
									{ yesNo( entry.incoming.active ) }
								</TableCell>
								<TableCell>
									{ entry.incoming.image
										? t( 'gamification.packs.image_pack' )
										: t( 'gamification.packs.image_kept' ) }
								</TableCell>
							</TableRow>
						) ) }
					</TableBody>
				</Table>
			</TableContainer>
			{ run.overwriteCount > listed.length && (
				<Typography
					variant="body2"
					color="text.secondary"
					sx={ { mb: 1 } }
				>
					{ t( 'gamification.packs.review_more', {
						count: run.overwriteCount - listed.length,
					} ) }
				</Typography>
			) }
			<Box sx={ { display: 'flex', flexWrap: 'wrap', gap: 1, mt: 1 } }>
				<Button
					variant="contained"
					color="warning"
					onClick={ onApply }
					disabled={ busy }
					data-testid="qlc-gamification-packs-apply"
				>
					{ t( 'gamification.packs.apply' ) }
				</Button>
				<Button
					onClick={ onCancel }
					disabled={ busy }
					data-testid="qlc-gamification-packs-cancel"
				>
					{ t( 'gamification.packs.cancel_review' ) }
				</Button>
			</Box>
		</Box>
	);
}

/**
 * The packs imported with a `pack` block (§7.1).
 *
 * @param {Object}        props
 * @param {Array<Object>} props.packs The packs.
 * @return {Element|null} The list.
 */
function ImportedPacks( { packs } ) {
	const { t, i18n } = useTranslation();
	if ( ! packs.length ) {
		return null;
	}
	const date = new Intl.DateTimeFormat( i18n.language, {
		dateStyle: 'medium',
	} );
	return (
		<Box sx={ { mt: 4 } }>
			<Typography
				variant="subtitle1"
				component="h3"
				id="qlc-gamification-packs-list-title"
				sx={ { fontWeight: 600, mb: 1 } }
			>
				{ t( 'gamification.packs.imported_title' ) }
			</Typography>
			<TableContainer
				component={ Paper }
				variant="outlined"
				sx={ { maxWidth: 900 } }
			>
				<Table
					size="small"
					aria-labelledby="qlc-gamification-packs-list-title"
					data-testid="qlc-gamification-packs-list"
				>
					<TableHead>
						<TableRow>
							<TableCell>
								{ t( 'gamification.packs.pack_name' ) }
							</TableCell>
							<TableCell>
								{ t( 'gamification.packs.pack_version' ) }
							</TableCell>
							<TableCell>
								{ t( 'gamification.packs.pack_author' ) }
							</TableCell>
							<TableCell>
								{ t( 'gamification.packs.pack_license' ) }
							</TableCell>
							<TableCell>
								{ t( 'gamification.packs.pack_imported' ) }
							</TableCell>
						</TableRow>
					</TableHead>
					<TableBody>
						{ packs.map( ( pack ) => (
							<TableRow key={ pack.id || pack.name }>
								<TableCell>
									{ pack.url ? (
										<Link
											href={ pack.url }
											target="_blank"
											rel="noopener noreferrer"
										>
											{ pack.name || pack.id }
											<Box
												component="span"
												sx={ visuallyHidden }
											>
												{ ` ${ t(
													'gamification.new_tab'
												) }` }
											</Box>
										</Link>
									) : (
										pack.name || pack.id
									) }
								</TableCell>
								<TableCell dir="ltr">
									{ pack.version || '—' }
								</TableCell>
								<TableCell>{ pack.author || '—' }</TableCell>
								<TableCell>{ pack.license || '—' }</TableCell>
								<TableCell>
									{ pack.importedAt
										? date.format(
												new Date( pack.importedAt )
											)
										: '—' }
								</TableCell>
							</TableRow>
						) ) }
					</TableBody>
				</Table>
			</TableContainer>
		</Box>
	);
}

/** Hides text from the eye but not from screen readers. */
const visuallyHidden = {
	position: 'absolute',
	width: 1,
	height: 1,
	overflow: 'hidden',
	clip: 'rect(0 0 0 0)',
	whiteSpace: 'nowrap',
};

/**
 * @return {Element} The section.
 */
export default function PacksSection() {
	const { t, i18n } = useTranslation();
	const confirm = useConfirm();
	const { codeText, errorText } = usePackText();
	const [ state, setState ] = useState( null );
	const [ loadError, setLoadError ] = useState( '' );
	const [ file, setFile ] = useState( null );
	const [ url, setUrl ] = useState( '' );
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
			const next = await getPackImport();
			if ( mounted.current ) {
				setState( next );
				setLoadError( '' );
			}
		} catch ( failure ) {
			if ( mounted.current ) {
				setLoadError( errorText( failure ) );
			}
		}
	}, [ errorText ] );

	useEffect( () => {
		load();
	}, [ load ] );

	const run = state?.import || null;
	const status = run?.status || 'idle';
	const working = PACK_WORKING.includes( status );
	useProgressPoll( load, working && ! uploading );

	const upload = async ( chosen ) => {
		setError( '' );
		setUploading( true );
		try {
			let current = run;
			if ( ! resumes( chosen, current ) ) {
				current = await startPackUpload( chosen.size, chosen.name );
			}
			const maxChunk = current.maxChunk;
			let slice = nextSlice( chosen.size, current.received, maxChunk );
			while ( slice && mounted.current ) {
				setSent( slice.start );
				const answer = await uploadPackChunk(
					slice.start,
					chosen.slice( slice.start, slice.end )
				);
				slice = nextSlice( chosen.size, answer.received, maxChunk );
			}
			if ( ! mounted.current ) {
				return;
			}
			setSent( chosen.size );
			const queued = await completePackUpload();
			setState( ( previous ) => ( { ...previous, import: queued } ) );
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

	const fromUrl = async ( event ) => {
		event.preventDefault();
		setError( '' );
		setBusy( true );
		try {
			const queued = await importPackFromUrl( url.trim() );
			setState( ( previous ) => ( { ...previous, import: queued } ) );
			setUrl( '' );
		} catch ( failure ) {
			setError( errorText( failure ) );
			await load();
		} finally {
			setBusy( false );
		}
	};

	const apply = async () => {
		setBusy( true );
		setError( '' );
		try {
			const queued = await confirmPackImport();
			setState( ( previous ) => ( { ...previous, import: queued } ) );
		} catch ( failure ) {
			setError( errorText( failure ) );
			await load();
		} finally {
			setBusy( false );
		}
	};

	const forget = async ( ask ) => {
		if (
			ask &&
			! ( await confirm( {
				title: t( 'gamification.packs.discard_title' ),
				text: t( 'gamification.packs.discard_text' ),
				confirmText: t( 'gamification.packs.discard' ),
				cancelText: t( 'client.cancel' ),
				tone: 'danger',
			} ) )
		) {
			return;
		}
		setBusy( true );
		setError( '' );
		try {
			await forgetPackImport();
			setFile( null );
			await load();
		} catch ( failure ) {
			setError( errorText( failure ) );
		} finally {
			setBusy( false );
		}
	};

	if ( loadError && ! state ) {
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
	if ( ! state ) {
		return (
			<Box sx={ { display: 'flex', justifyContent: 'center', py: 4 } }>
				<CircularProgress
					aria-label={ t( 'gamification.packs.loading' ) }
				/>
			</Box>
		);
	}

	const interrupted = status === 'uploading' && ! uploading;
	const canStart = ! uploading && ! working && ! busy;
	const uploadPercent = file?.size
		? Math.round( ( 100 * sent ) / file.size )
		: 0;
	const itemsPercent = percent( run?.progress ) ?? 0;

	return (
		<Box data-testid="qlc-gamification-packs" data-status={ status }>
			<Typography variant="body2" color="text.secondary" sx={ { mb: 2 } }>
				{ t( 'gamification.packs.help' ) }
			</Typography>
			{ error && (
				<Alert
					severity="error"
					sx={ { mb: 2 } }
					data-testid="qlc-gamification-packs-error"
				>
					{ error }
				</Alert>
			) }
			{ interrupted && (
				<Alert
					severity="warning"
					sx={ { mb: 2 } }
					data-testid="qlc-gamification-packs-interrupted"
					action={
						<Button
							color="inherit"
							size="small"
							onClick={ () => forget( true ) }
							disabled={ busy }
						>
							{ t( 'gamification.packs.discard' ) }
						</Button>
					}
				>
					{ t( 'gamification.packs.interrupted', {
						file: run.file,
						received: formatBytes( run.received, i18n.language ),
						size: formatBytes( run.size, i18n.language ),
					} ) }
				</Alert>
			) }
			<Paper
				variant="outlined"
				component="section"
				aria-labelledby="qlc-gamification-packs-file-title"
				sx={ { p: { xs: 2, md: 2.5 }, mb: 2, maxWidth: 760 } }
			>
				<Typography
					variant="subtitle1"
					component="h3"
					id="qlc-gamification-packs-file-title"
					sx={ { fontWeight: 600, mb: 0.5 } }
				>
					{ t( 'gamification.packs.file_title' ) }
				</Typography>
				<Typography
					variant="body2"
					color="text.secondary"
					sx={ { mb: 1.5 } }
				>
					{ t( 'gamification.packs.file_help', {
						chunk: formatBytes(
							run?.maxChunk || 8388608,
							i18n.language
						),
					} ) }
				</Typography>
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
						id="qlc-gamification-packs-file"
						type="file"
						accept={ PACK_ACCEPT }
						hidden
						data-testid="qlc-gamification-packs-file"
						onChange={ ( event ) => {
							setFile( event.target.files?.[ 0 ] || null );
							event.target.value = '';
						} }
					/>
					<Button
						variant="outlined"
						startIcon={ <UploadIcon /> }
						onClick={ () => input.current?.click() }
						disabled={ ! canStart }
						data-testid="qlc-gamification-packs-choose"
					>
						{ interrupted
							? t( 'gamification.packs.choose_same' )
							: t( 'gamification.packs.choose' ) }
					</Button>
					{ file && (
						<Typography
							variant="body2"
							data-testid="qlc-gamification-packs-chosen"
						>
							<bdi>{ file.name }</bdi> (
							{ formatBytes( file.size, i18n.language ) })
						</Typography>
					) }
					<Button
						variant="contained"
						onClick={ () => upload( file ) }
						disabled={ ! file || ! canStart }
						data-testid="qlc-gamification-packs-upload"
					>
						{ interrupted && resumes( file, run )
							? t( 'gamification.packs.continue_upload' )
							: t( 'gamification.packs.upload' ) }
					</Button>
				</Box>
				{ uploading && (
					<Box
						sx={ { mt: 2, maxWidth: 520 } }
						data-testid="qlc-gamification-packs-uploading"
					>
						<Typography
							variant="body2"
							sx={ { mb: 0.5 } }
							role="status"
						>
							{ t( 'gamification.packs.uploading', {
								sent: formatBytes( sent, i18n.language ),
								size: formatBytes( file?.size, i18n.language ),
								percent: uploadPercent,
							} ) }
						</Typography>
						<LinearProgress
							variant="determinate"
							value={ uploadPercent }
							aria-label={ t( 'gamification.packs.upload' ) }
						/>
					</Box>
				) }
			</Paper>
			<Paper
				variant="outlined"
				component="form"
				onSubmit={ fromUrl }
				aria-labelledby="qlc-gamification-packs-url-title"
				sx={ { p: { xs: 2, md: 2.5 }, mb: 3, maxWidth: 760 } }
			>
				<Typography
					variant="subtitle1"
					component="h3"
					id="qlc-gamification-packs-url-title"
					sx={ { fontWeight: 600, mb: 0.5 } }
				>
					{ t( 'gamification.packs.url_title' ) }
				</Typography>
				<Box
					sx={ {
						display: 'flex',
						flexWrap: 'wrap',
						alignItems: 'flex-start',
						gap: 1,
					} }
				>
					<CustomTextField
						label={ t( 'gamification.packs.url' ) }
						value={ url }
						onChange={ ( event ) => setUrl( event.target.value ) }
						helperText={ t( 'gamification.packs.url_help' ) }
						type="url"
						sx={ { flex: '1 1 320px' } }
						inputProps={ {
							dir: 'ltr',
							maxLength: 2048,
							'data-testid': 'qlc-gamification-packs-url',
						} }
					/>
					<Button
						type="submit"
						variant="contained"
						disabled={ ! url.trim() || ! canStart }
						sx={ { mt: 1 } }
						data-testid="qlc-gamification-packs-url-import"
					>
						{ t( 'gamification.packs.url_import' ) }
					</Button>
				</Box>
			</Paper>
			{ working && (
				<Box
					sx={ { mb: 2, maxWidth: 520 } }
					data-testid="qlc-gamification-packs-progress"
				>
					<Typography
						variant="body2"
						sx={ { mb: 0.5 } }
						role="status"
					>
						{ t( packStepKey( run ), {
							file: run.file,
							host: run.host || '',
							done: run.progress.done,
							total: run.progress.total,
						} ) }
					</Typography>
					<LinearProgress
						variant={
							run.step === 'items'
								? 'determinate'
								: 'indeterminate'
						}
						value={ itemsPercent }
						aria-label={ t( 'gamification.packs.progress' ) }
					/>
				</Box>
			) }
			{ status === 'failed' && (
				<Alert
					severity="error"
					sx={ { mb: 2, maxWidth: 760 } }
					data-testid="qlc-gamification-packs-failed"
					data-code={ run.code || '' }
					action={
						<Button
							color="inherit"
							size="small"
							onClick={ () => forget( false ) }
							disabled={ busy }
						>
							{ t( 'gamification.packs.forget' ) }
						</Button>
					}
				>
					{ t( 'gamification.packs.failed', { file: run.file } ) }{ ' ' }
					{ codeText( run.code, run.message ) }
				</Alert>
			) }
			{ status === 'review' && (
				<Review
					run={ run }
					onApply={ apply }
					onCancel={ () => forget( false ) }
					busy={ busy }
				/>
			) }
			{ status === 'done' && (
				<Report
					run={ run }
					codeText={ codeText }
					onForget={ () => forget( false ) }
					busy={ busy }
				/>
			) }
			<ImportedPacks packs={ state.packs } />
		</Box>
	);
}
