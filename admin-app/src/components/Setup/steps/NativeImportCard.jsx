/**
 * The setup wizard's offer to import the site's WordPress comments (task 4.8), in the Done step: shown after the save,
 * so the post types that take comments are stored, and only in local mode while some comments are left to import.
 * The import is the status screen's (`/native-import`): queued in the background, read again every few seconds while
 * it runs, and followed on the status screen.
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
	Typography,
} from '@mui/material';
import { getNativeImport, startNativeImport } from '../../../api/nativeImport';
import useProgressPoll from '../../../hooks/useProgressPoll';

/** The import's states in which a batch is queued or running. */
const WORKING = [ 'waiting', 'running' ];

/**
 * @return {Element|null} The card, or nothing when there is nothing to import.
 */
export default function NativeImportCard() {
	const { t, i18n } = useTranslation();
	const [ status, setStatus ] = useState( null );
	const [ started, setStarted ] = useState( false );
	const [ starting, setStarting ] = useState( false );
	const [ error, setError ] = useState( '' );
	const mounted = useRef( true );

	useEffect( () => {
		mounted.current = true;
		return () => {
			mounted.current = false;
		};
	}, [] );

	const load = useCallback( async () => {
		try {
			const next = await getNativeImport();
			if ( mounted.current ) {
				setStatus( next );
			}
		} catch {
			// The offer is optional: without the status the step shows no card.
		}
	}, [] );

	useEffect( () => {
		load();
	}, [ load ] );

	const working = WORKING.includes( status?.state );
	useProgressPoll( load, working );

	if ( ! status?.available ) {
		return null;
	}
	// An import left running (a reload) is followed; otherwise the card shows only while comments are left.
	const following = started || working;
	if ( ! following && status.remaining < 1 ) {
		return null;
	}

	const start = async () => {
		setStarting( true );
		setError( '' );
		try {
			const next = await startNativeImport();
			if ( mounted.current ) {
				setStatus( next );
				setStarted( true );
			}
		} catch ( code ) {
			if ( mounted.current ) {
				setError(
					code === 'unavailable'
						? t( 'admin.setup.import_unavailable' )
						: t( 'admin.setup.import_start_failed' )
				);
			}
		} finally {
			if ( mounted.current ) {
				setStarting( false );
			}
		}
	};

	const number = ( value ) =>
		new Intl.NumberFormat( i18n.language ).format( value );
	const handled = status.imported + status.skipped;
	const percent =
		status.importable > 0
			? Math.min( 100, ( handled / status.importable ) * 100 )
			: 100;

	return (
		<Paper
			variant="outlined"
			sx={ { p: 2, mt: 2, textAlign: 'start' } }
			data-testid="qlc-setup-import"
		>
			<Typography variant="subtitle2" fontWeight={ 600 } gutterBottom>
				{ t( 'admin.setup.import_title' ) }
			</Typography>
			{ ! following && (
				<>
					<Typography
						variant="body2"
						data-testid="qlc-setup-import-count"
					>
						{ t( 'admin.setup.import_count', {
							total: number( status.remaining ),
						} ) }
					</Typography>
					<Typography
						variant="body2"
						color="text.secondary"
						sx={ { mt: 1 } }
					>
						{ t( 'admin.setup.import_explain' ) }
					</Typography>
					<Button
						variant="contained"
						sx={ { mt: 2 } }
						onClick={ start }
						disabled={ starting }
						startIcon={
							starting ? (
								<CircularProgress size={ 16 } color="inherit" />
							) : null
						}
						data-testid="qlc-setup-import-start"
					>
						{ t( 'admin.setup.import_start' ) }
					</Button>
				</>
			) }
			{ following && (
				<Box data-testid={ `qlc-setup-import-${ status.state }` }>
					<Typography variant="body2" sx={ { mb: 1 } }>
						{ working && t( 'admin.setup.import_running' ) }
						{ status.state === 'idle' &&
							t( 'admin.setup.import_done' ) }
						{ status.state === 'failed' &&
							t( 'admin.setup.import_failed' ) }
					</Typography>
					<LinearProgress
						variant="determinate"
						value={ percent }
						color={
							status.state === 'failed' ? 'error' : 'primary'
						}
						aria-label={ t( 'admin.setup.import_title' ) }
					/>
					<Typography
						variant="body2"
						color="text.secondary"
						sx={ { mt: 1 } }
						data-testid="qlc-setup-import-progress"
					>
						{ t( 'admin.setup.import_progress', {
							done: number( status.imported ),
							total: number( status.importable ),
							skipped: number( status.skipped ),
						} ) }
					</Typography>
				</Box>
			) }
			{ error && (
				<Alert
					severity="error"
					sx={ { mt: 2 } }
					data-testid="qlc-setup-import-error"
				>
					{ error }
				</Alert>
			) }
			{ ( following || error ) && (
				<Typography variant="body2" sx={ { mt: 1 } }>
					<Link
						href={ status.statusUrl }
						data-testid="qlc-setup-import-status"
					>
						{ t( 'admin.setup.import_status_link' ) }
					</Link>
				</Typography>
			) }
		</Paper>
	);
}
