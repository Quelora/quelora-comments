/**
 * The upload of the migration's package to Quelora Cloud (decision D158, specs/cloud-mode.md §6.5 step 4), in the
 * guided move's package step: the button that starts it, its progress while the site's job queue sends the package
 * and Quelora Cloud imports it, why it stopped (with the way out: upload again, or cancel another package's upload that
 * holds the cloud), and Quelora Cloud's report once its import is done: what it inserted, updated, left unchanged,
 * removed and skipped, what it did not import (such as gamification) and how many documents it skipped and why,
 * which the switch asks to acknowledge.
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import {
	Alert,
	Box,
	Button,
	LinearProgress,
	Table,
	TableBody,
	TableCell,
	TableHead,
	TableRow,
	Typography,
} from '@mui/material';
import { CloudUpload as CloudUploadIcon } from '@mui/icons-material';
import { formatBytes, percent, skippedSummary, uploadState } from './cloud';
import { formatTime } from './format';
import useCloudText from './useCloudText';

/** The counts of a collection in Quelora Cloud's report, in the order shown. */
const COUNTS = [ 'inserted', 'updated', 'unchanged', 'removed', 'skipped' ];

/**
 * Quelora Cloud's report of its import of the package.
 *
 * @param {Object} props
 * @param {Object} props.report `{collections, skipped, notImported, warnings}`.
 * @return {Element} The report.
 */
export function CloudImportReport( { report } ) {
	const { t, i18n } = useTranslation();
	const number = ( value ) =>
		Number( value || 0 ).toLocaleString( i18n.language );
	const collections = Object.entries( report.collections || {} );
	const notImported = report.notImported || [];
	const warnings = report.warnings || [];
	const skipped = report.skipped || [];
	const summary = skippedSummary( report );
	const list = ( pairs ) =>
		pairs
			.map( ( [ name, count ] ) => `${ name } ${ number( count ) }` )
			.join( ', ' );
	return (
		<Box data-testid="qlc-cloud-upload-report" sx={ { mt: 1.5 } }>
			<Typography
				variant="subtitle2"
				component="h4"
				sx={ { fontWeight: 600, mb: 0.5 } }
			>
				{ t( 'cloud.flow.report_title' ) }
			</Typography>
			{ collections.length > 0 && (
				<Table size="small" sx={ { mb: 1.5, maxWidth: 720 } }>
					<TableHead>
						<TableRow>
							<TableCell>
								{ t( 'cloud.import.collection' ) }
							</TableCell>
							{ COUNTS.map( ( count ) => (
								<TableCell key={ count } align="right">
									{ t( `cloud.flow.report_${ count }` ) }
								</TableCell>
							) ) }
						</TableRow>
					</TableHead>
					<TableBody>
						{ collections.map( ( [ name, counts ] ) => (
							<TableRow key={ name }>
								<TableCell
									dir="ltr"
									sx={ { textAlign: 'start' } }
								>
									{ name }
								</TableCell>
								{ COUNTS.map( ( count ) => (
									<TableCell key={ count } align="right">
										{ number( counts?.[ count ] ) }
									</TableCell>
								) ) }
							</TableRow>
						) ) }
					</TableBody>
				</Table>
			) }
			{ notImported.length > 0 && (
				<Alert
					severity="warning"
					sx={ { mb: 1.5 } }
					data-testid="qlc-cloud-upload-not-imported"
				>
					<Typography variant="body2" sx={ { mb: 0.5 } }>
						{ t( 'cloud.flow.report_not_imported' ) }
					</Typography>
					<Typography variant="body2" dir="ltr">
						{ notImported.join( ', ' ) }
					</Typography>
				</Alert>
			) }
			{ summary.total > 0 && (
				<Alert
					severity="warning"
					sx={ { mb: 1.5 } }
					data-testid="qlc-cloud-upload-skipped"
				>
					<Typography variant="body2" sx={ { mb: 0.5 } }>
						{ t( 'cloud.flow.report_skipped_total', {
							total: number( summary.total ),
						} ) }
					</Typography>
					<Typography variant="body2" dir="ltr">
						{ list( summary.collections ) }
					</Typography>
					{ summary.reasons.length > 0 && (
						<Typography variant="body2" sx={ { mt: 0.5 } }>
							{ t( 'cloud.flow.report_skipped_reasons' ) }{ ' ' }
							<Box component="span" dir="ltr">
								{ list( summary.reasons ) }
							</Box>
						</Typography>
					) }
				</Alert>
			) }
			{ warnings.length > 0 && (
				<Alert
					severity="info"
					sx={ { mb: 1.5 } }
					data-testid="qlc-cloud-upload-warnings"
				>
					<Typography variant="body2" sx={ { mb: 0.5 } }>
						{ t( 'cloud.flow.report_warnings' ) }
					</Typography>
					{ warnings.map( ( warning, index ) => (
						<Typography
							key={ index }
							variant="body2"
							dir="ltr"
							sx={ { textAlign: 'start' } }
						>
							{ warning }
						</Typography>
					) ) }
				</Alert>
			) }
			{ skipped.length > 0 && (
				<Box component="details" sx={ { mb: 1.5 } }>
					<Box component="summary" sx={ { cursor: 'pointer' } }>
						<Typography variant="body2" component="span">
							{ t( 'cloud.flow.report_skipped_sample', {
								count: skipped.length,
							} ) }
						</Typography>
					</Box>
					<Box component="ul" sx={ { m: 0, pl: 3 } } dir="ltr">
						{ skipped.map( ( entry, index ) => (
							<Typography
								key={ index }
								component="li"
								variant="body2"
							>
								{ `${ entry.collection } ${ entry.id }${
									entry.line ? ` (${ entry.line })` : ''
								}: ${ entry.reason }` }
							</Typography>
						) ) }
					</Box>
				</Box>
			) }
		</Box>
	);
}

/**
 * The upload of the package and Quelora Cloud's import of it.
 *
 * @param {Object}                                props
 * @param {Object}                                props.migration The migration (`upload`, `migration.handover`).
 * @param {boolean}                               props.disabled  Whether nothing can be started now.
 * @param {(cancel: ?string) => Promise<unknown>} props.onUpload  Starts the upload (again), cancelling another
 *                                                                package's upload first when named.
 * @return {Element} The panel.
 */
export default function CloudUpload( { migration, disabled, onUpload } ) {
	const { t, i18n } = useTranslation();
	const { problemText } = useCloudText();
	const upload = migration.upload || null;
	const handover = migration.migration?.handover || null;
	const { state, percent: sent } = uploadState( upload );
	const bytes = ( value ) => formatBytes( value, i18n.language );

	if ( state === 'todo' && handover ) {
		// Confirmed by hand on a development site (WP-CLI).
		return (
			<Alert severity="success" data-testid="qlc-cloud-handed-over">
				{ t( 'cloud.flow.handed_over', {
					file: handover.file,
					time: formatTime( handover.confirmedAt, i18n.language ),
				} ) }
			</Alert>
		);
	}

	return (
		<Box
			data-testid="qlc-cloud-upload"
			data-state={ state }
			sx={ { maxWidth: 720 } }
		>
			{ state === 'todo' && (
				<Button
					variant="contained"
					startIcon={ <CloudUploadIcon /> }
					onClick={ () => onUpload( null ) }
					disabled={ disabled }
					data-testid="qlc-cloud-upload-start"
				>
					{ t( 'cloud.flow.upload' ) }
				</Button>
			) }
			{ ( state === 'sending' || state === 'importing' ) && (
				<Box data-testid="qlc-cloud-upload-progress">
					<Typography
						variant="body2"
						sx={ { mb: 0.5 } }
						role="status"
					>
						{ state === 'sending'
							? t( 'cloud.flow.uploading', {
									sent: bytes( upload.received ),
									size: bytes( upload.size ),
									percent: sent,
								} )
							: importingText( t, upload.cloud ) }
					</Typography>
					<LinearProgress
						variant={
							state === 'sending' ||
							percent( upload.cloud?.progress ) !== null
								? 'determinate'
								: 'indeterminate'
						}
						value={
							state === 'sending'
								? sent
								: ( percent( upload.cloud?.progress ) ??
									undefined )
						}
						aria-label={ t( 'cloud.flow.upload' ) }
					/>
					<Typography
						variant="body2"
						color="text.secondary"
						sx={ { mt: 0.5 } }
					>
						{ t( 'cloud.flow.upload_help' ) }
					</Typography>
				</Box>
			) }
			{ state === 'blocked' && (
				<Alert
					severity="warning"
					data-testid="qlc-cloud-upload-blocked"
					action={
						<Button
							color="inherit"
							size="small"
							onClick={ () => onUpload( upload.blocking.id ) }
							disabled={ disabled }
							data-testid="qlc-cloud-upload-cancel-other"
						>
							{ t( 'cloud.flow.blocking_cancel' ) }
						</Button>
					}
				>
					{ t( 'cloud.flow.blocking_text', {
						received: bytes( upload.blocking.received ),
						size: bytes( upload.blocking.size ),
						time: upload.blocking.updatedAt
							? formatTime(
									upload.blocking.updatedAt,
									i18n.language
								)
							: '—',
					} ) }
				</Alert>
			) }
			{ state === 'failed' && (
				<Alert
					severity="error"
					data-testid="qlc-cloud-upload-failed"
					action={
						<Button
							color="inherit"
							size="small"
							onClick={ () => onUpload( null ) }
							disabled={ disabled }
							data-testid="qlc-cloud-upload-again"
						>
							{ t( 'cloud.flow.upload_again' ) }
						</Button>
					}
				>
					{ upload.problem
						? problemText( upload.problem )
						: t( 'cloud.flow.upload_stopped' ) }
					{ upload.error ? ` (${ upload.error })` : '' }
				</Alert>
			) }
			{ state === 'done' && (
				<>
					<Alert
						severity="success"
						data-testid="qlc-cloud-handed-over"
					>
						{ upload.cloud?.duplicate
							? t( 'cloud.flow.uploaded_duplicate' )
							: t( 'cloud.flow.handed_over', {
									file: upload.file,
									time: formatTime(
										upload.finishedAt,
										i18n.language
									),
								} ) }
					</Alert>
					{ upload.report && (
						<CloudImportReport report={ upload.report } />
					) }
				</>
			) }
		</Box>
	);
}

/**
 * What Quelora Cloud does with the package once it has it all.
 *
 * @param {(key: string, options?: Object) => string} t     The translation function.
 * @param {?Object}                                   cloud The cloud's import (`status`, `progress`).
 * @return {string} The text.
 */
function importingText( t, cloud ) {
	const progress = cloud?.progress;
	if ( cloud?.status === 'importing' && progress?.collection ) {
		return t( 'cloud.flow.cloud_importing_collection', {
			collection: progress.collection,
			done: progress.done,
			total: progress.total,
		} );
	}
	return cloud?.status === 'importing'
		? t( 'cloud.flow.cloud_importing' )
		: t( 'cloud.flow.cloud_checking' );
}
