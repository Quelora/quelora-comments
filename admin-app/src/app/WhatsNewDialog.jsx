/**
 * "What's new" (decision D102): the newest releases of the changelog the plugin ships (`readme.txt`), read from the
 * site when the dialog opens. Plain text only; nothing is fetched from anywhere else.
 *
 * SPDX-License-Identifier: MIT
 */
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Alert,
	Box,
	Button,
	CircularProgress,
	Dialog,
	DialogActions,
	DialogContent,
	DialogTitle,
	Typography,
} from '@mui/material';
import { getWhatsNew } from '../api/notices';

/**
 * @param {Object}     props
 * @param {string}     props.version The running version.
 * @param {() => void} props.onClose Closes the dialog.
 * @return {Element} The dialog.
 */
export default function WhatsNewDialog( { version, onClose } ) {
	const { t } = useTranslation();
	const [ releases, setReleases ] = useState( null );
	const [ error, setError ] = useState( false );

	useEffect( () => {
		let current = true;
		getWhatsNew()
			.then( ( data ) => current && setReleases( data.releases || [] ) )
			.catch( () => current && setError( true ) );
		return () => {
			current = false;
		};
	}, [] );

	return (
		<Dialog
			open
			onClose={ onClose }
			aria-labelledby="qlc-whats-new-title"
			maxWidth="sm"
			fullWidth
			data-testid="qlc-whats-new"
		>
			<DialogTitle id="qlc-whats-new-title">
				{ t( 'admin.whats_new.title', { version } ) }
			</DialogTitle>
			<DialogContent dividers>
				{ error && (
					<Alert severity="error">
						{ t( 'admin.whats_new.error' ) }
					</Alert>
				) }
				{ ! error && releases === null && (
					<Box
						sx={ {
							display: 'flex',
							justifyContent: 'center',
							py: 3,
						} }
					>
						<CircularProgress
							aria-label={ t( 'admin.whats_new.loading' ) }
						/>
					</Box>
				) }
				{ releases && releases.length === 0 && (
					<Typography variant="body2">
						{ t( 'admin.whats_new.empty' ) }
					</Typography>
				) }
				{ ( releases || [] ).map( ( release ) => (
					<Box
						key={ release.version }
						component="section"
						sx={ { mb: 2 } }
						data-testid="qlc-whats-new-release"
					>
						<Typography
							variant="subtitle1"
							component="h3"
							sx={ { fontWeight: 600 } }
						>
							{ t( 'admin.whats_new.release', {
								version: release.version,
							} ) }
						</Typography>
						<Box component="ul" sx={ { m: 0, pl: 2.5 } }>
							{ release.items.map( ( item, index ) => (
								<Typography
									component="li"
									variant="body2"
									key={ index }
								>
									{ item }
								</Typography>
							) ) }
						</Box>
					</Box>
				) ) }
			</DialogContent>
			<DialogActions>
				<Button onClick={ onClose } data-testid="qlc-whats-new-close">
					{ t( 'admin.whats_new.close' ) }
				</Button>
			</DialogActions>
		</Dialog>
	);
}
