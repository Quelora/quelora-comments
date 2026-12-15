/**
 * The site verification card of the Connection section (decision D156, the portal's ADR 0058): the token the Quelora
 * portal shows when it adopts this site's client id, pasted here so the site publishes it in the proof file and in a
 * meta tag of the home page, for 30 days or until it is removed. A token Quelora Cloud relays for a connected site
 * (read on Test connection) is shown too, and wins while it lasts. Works in every mode and without a connection:
 * nothing is sent to Quelora Cloud, so the terms do not gate it.
 *
 * SPDX-License-Identifier: MIT
 */
import { useCallback, useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Alert,
	Box,
	Button,
	CircularProgress,
	Link,
	TextField,
	Typography,
} from '@mui/material';
import {
	getSiteVerification,
	removeSiteVerification,
	saveSiteVerification,
} from '../../api/cloud';
import { useNotify } from '../../platform/notify/useNotify';
import { isVerificationToken } from './cloud';
import { formatTime } from './format';
import useCloudText from './useCloudText';

/**
 * One address where the proof is served.
 *
 * @param {Object} props
 * @param {string} props.label  What is served there.
 * @param {string} props.href   The address.
 * @param {string} props.testId The link's test id.
 * @return {Element} The line.
 */
function ProofLink( { label, href, testId } ) {
	const { t } = useTranslation();
	return (
		<>
			<Typography
				component="dt"
				variant="body2"
				color="text.secondary"
				sx={ { fontWeight: 600 } }
			>
				{ label }
			</Typography>
			<Typography
				component="dd"
				variant="body2"
				dir="ltr"
				sx={ { m: 0, overflowWrap: 'anywhere', textAlign: 'start' } }
			>
				<Link
					href={ href }
					target="_blank"
					rel="noopener noreferrer"
					aria-label={ `${ href } ${ t( 'cloud.new_tab' ) }` }
					data-testid={ testId }
				>
					{ href }
				</Link>
			</Typography>
		</>
	);
}

/**
 * @param {Object} props
 * @param {number} [props.reloadKey] Changes when the card must read the state again (after Test connection, which
 *                                   may relay a token).
 * @return {Element} The card.
 */
export default function SiteVerificationCard( { reloadKey = 0 } ) {
	const { t, i18n } = useTranslation();
	const notify = useNotify();
	const { errorText } = useCloudText();
	const [ state, setState ] = useState( null );
	const [ loadError, setLoadError ] = useState( '' );
	const [ value, setValue ] = useState( '' );
	const [ touched, setTouched ] = useState( false );
	const [ busy, setBusy ] = useState( false );

	const load = useCallback( async () => {
		try {
			setState( await getSiteVerification() );
			setLoadError( '' );
		} catch ( failure ) {
			setLoadError( errorText( failure ) );
		}
	}, [ errorText ] );

	useEffect( () => {
		load();
	}, [ load, reloadKey ] );

	const token = value.trim();
	const invalid = touched && token !== '' && ! isVerificationToken( token );

	const save = async ( event ) => {
		event.preventDefault();
		setTouched( true );
		if ( busy || ! isVerificationToken( token ) ) {
			return;
		}
		setBusy( true );
		try {
			setState( await saveSiteVerification( token ) );
			setValue( '' );
			setTouched( false );
			notify( t( 'cloud.verification.saved' ), 'success' );
		} catch ( failure ) {
			notify( errorText( failure ), 'error' );
		} finally {
			setBusy( false );
		}
	};

	const remove = async () => {
		setBusy( true );
		try {
			setState( await removeSiteVerification() );
			notify( t( 'cloud.verification.removed' ), 'success' );
		} catch ( failure ) {
			notify( errorText( failure ), 'error' );
		} finally {
			setBusy( false );
		}
	};

	const time = ( seconds ) => formatTime( seconds, i18n.language );
	let summary = t( 'cloud.verification.status_none' );
	if ( state?.status === 'pasted' ) {
		summary = t( 'cloud.verification.status_pasted', {
			time: time( state.expiresAt ),
		} );
	} else if ( state?.status === 'relayed' ) {
		summary = t( 'cloud.verification.status_relayed', {
			time: time( state.expiresAt ),
		} );
	}

	return (
		<Box
			component="section"
			aria-labelledby="qlc-cloud-verification-heading"
			data-testid="qlc-cloud-site-verification"
			data-status={ state?.status || '' }
		>
			<Typography
				variant="subtitle1"
				component="h3"
				id="qlc-cloud-verification-heading"
				sx={ { fontWeight: 600, mb: 1 } }
			>
				{ t( 'cloud.verification.title' ) }
			</Typography>
			<Typography variant="body2" sx={ { mb: 1.5 } }>
				{ t( 'cloud.verification.lead' ) }
			</Typography>
			{ loadError && ! state && (
				<Alert
					severity="error"
					sx={ { mb: 1.5 } }
					action={
						<Button color="inherit" size="small" onClick={ load }>
							{ t( 'admin.reload' ) }
						</Button>
					}
				>
					{ loadError }
				</Alert>
			) }
			{ ! state && ! loadError && (
				<CircularProgress
					size={ 20 }
					aria-label={ t( 'cloud.verification.loading' ) }
				/>
			) }
			{ state && (
				<>
					<Alert
						severity={
							state.status === 'none' ? 'info' : 'success'
						}
						sx={ { mb: 1.5 } }
						data-testid="qlc-cloud-verification-status"
					>
						{ summary }
						{ state.status === 'relayed' && state.pasted && (
							<>
								{ ' ' }
								{ t( 'cloud.verification.pasted_waits', {
									time: time( state.pasted.expiresAt ),
								} ) }
							</>
						) }
					</Alert>
					<Box
						component="dl"
						sx={ {
							display: 'grid',
							gridTemplateColumns: {
								xs: 'minmax(0, 1fr)',
								sm: 'minmax(140px, 220px) minmax(0, 1fr)',
							},
							columnGap: 2,
							rowGap: 1,
							m: 0,
							mb: 1.5,
						} }
					>
						{ state.token && (
							<>
								<Typography
									component="dt"
									variant="body2"
									color="text.secondary"
									sx={ { fontWeight: 600 } }
								>
									{ t( 'cloud.verification.published' ) }
								</Typography>
								<Typography
									component="dd"
									variant="body2"
									dir="ltr"
									data-testid="qlc-cloud-verification-published"
									sx={ {
										m: 0,
										overflowWrap: 'anywhere',
										textAlign: 'start',
										fontFamily: 'monospace',
									} }
								>
									{ state.token }
								</Typography>
							</>
						) }
						<ProofLink
							label={ t( 'cloud.verification.file' ) }
							href={ state.fileUrl }
							testId="qlc-cloud-verification-file"
						/>
						<ProofLink
							label={ t( 'cloud.verification.page' ) }
							href={ state.pageUrl }
							testId="qlc-cloud-verification-page"
						/>
					</Box>
					<Typography
						variant="body2"
						color="text.secondary"
						sx={ { mb: 1.5 } }
					>
						{ t( 'cloud.verification.cache_help' ) }
					</Typography>
				</>
			) }
			<Box
				component="form"
				onSubmit={ save }
				noValidate
				sx={ {
					display: 'flex',
					flexDirection: 'column',
					gap: 1.5,
					maxWidth: 640,
				} }
			>
				<TextField
					label={ t( 'cloud.verification.token' ) }
					helperText={
						invalid
							? t( 'cloud.verification.token_invalid' )
							: t( 'cloud.verification.token_help' )
					}
					error={ invalid }
					value={ value }
					onChange={ ( event ) => setValue( event.target.value ) }
					onBlur={ () => setTouched( true ) }
					disabled={ busy }
					fullWidth
					size="small"
					slotProps={ {
						htmlInput: {
							'data-testid': 'qlc-cloud-verification-token',
							autoComplete: 'off',
							spellCheck: false,
							dir: 'ltr',
						},
					} }
				/>
				<Box
					sx={ {
						display: 'flex',
						flexWrap: 'wrap',
						alignItems: 'center',
						gap: 1,
					} }
				>
					<Button
						type="submit"
						variant="contained"
						disabled={ busy || token === '' }
						data-testid="qlc-cloud-verification-save"
					>
						{ t( 'cloud.verification.save' ) }
					</Button>
					{ state?.pasted && (
						<Button
							color="error"
							variant="outlined"
							onClick={ remove }
							disabled={ busy }
							data-testid="qlc-cloud-verification-remove"
						>
							{ t( 'cloud.verification.remove' ) }
						</Button>
					) }
					{ busy && (
						<CircularProgress
							size={ 20 }
							aria-label={ t( 'cloud.verification.busy' ) }
						/>
					) }
				</Box>
			</Box>
		</Box>
	);
}
