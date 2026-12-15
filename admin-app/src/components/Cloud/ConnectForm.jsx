/**
 * Connect: one paste of the connection string (specs/cloud-mode.md §4.3, §4.4), and the dashboard API URL only when
 * the string's URL turned out to be the public API's (an older string, `dashboard_url_needed`). Nothing is saved
 * unless the cloud answered both calls, so a typo leaves no half-made connection. The string carries the site key:
 * it is not kept in the page after connecting, and leaving the screen with one typed asks first.
 *
 * SPDX-License-Identifier: MIT
 */
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Alert, Box, Button, CircularProgress, TextField } from '@mui/material';
import { connect } from '../../api/cloud';
import useUnsavedGuard from '../../hooks/useUnsavedGuard';
import { failureOf } from './cloud';
import useCloudText from './useCloudText';

/**
 * @param {Object}                   props
 * @param {(answer: Object) => void} props.onConnected Receives the status after connecting.
 * @param {boolean}                  [props.replace]   Whether a connection is saved (the form replaces it).
 * @param {boolean}                  [props.disabled]  Whether connecting is not possible now.
 * @param {boolean}                  [props.locked]    Whether Quelora Cloud's terms wait for an acceptance (decision
 *                                                     D149): the string can be typed, not sent.
 * @return {Element} The form.
 */
export default function ConnectForm( {
	onConnected,
	replace = false,
	disabled = false,
	locked = false,
} ) {
	const { t } = useTranslation();
	const { errorText } = useCloudText();
	const [ value, setValue ] = useState( '' );
	const [ dashboardUrl, setDashboardUrl ] = useState( '' );
	const [ needsDashboard, setNeedsDashboard ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	useUnsavedGuard( value.trim() !== '' );

	const submit = async ( event ) => {
		event.preventDefault();
		if ( value.trim() === '' || busy || locked ) {
			return;
		}
		setBusy( true );
		setError( '' );
		try {
			const answer = await connect(
				value.trim(),
				needsDashboard ? dashboardUrl.trim() : null
			);
			setValue( '' );
			setDashboardUrl( '' );
			setNeedsDashboard( false );
			onConnected( answer );
		} catch ( failure ) {
			if ( failureOf( failure ).code === 'dashboard_url_needed' ) {
				setNeedsDashboard( true );
			}
			setError( errorText( failure ) );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Box
			component="form"
			onSubmit={ submit }
			noValidate
			data-testid="qlc-cloud-connect-form"
			sx={ {
				display: 'flex',
				flexDirection: 'column',
				gap: 1.5,
				maxWidth: 640,
			} }
		>
			<TextField
				label={ t( 'cloud.connect.string' ) }
				helperText={ t( 'cloud.connect.string_help' ) }
				value={ value }
				onChange={ ( event ) => setValue( event.target.value ) }
				disabled={ disabled || busy }
				fullWidth
				size="small"
				slotProps={ {
					htmlInput: {
						'data-testid': 'qlc-cloud-connection-string',
						autoComplete: 'off',
						spellCheck: false,
						dir: 'ltr',
					},
				} }
			/>
			{ needsDashboard && (
				<TextField
					label={ t( 'cloud.connect.dashboard_url' ) }
					helperText={ t( 'cloud.connect.dashboard_url_help' ) }
					value={ dashboardUrl }
					onChange={ ( event ) =>
						setDashboardUrl( event.target.value )
					}
					disabled={ disabled || busy }
					fullWidth
					size="small"
					type="url"
					slotProps={ {
						htmlInput: {
							'data-testid': 'qlc-cloud-dashboard-url',
							dir: 'ltr',
						},
					} }
				/>
			) }
			{ error && (
				<Alert severity="error" data-testid="qlc-cloud-connect-error">
					{ error }
				</Alert>
			) }
			<Box sx={ { display: 'flex', alignItems: 'center', gap: 1 } }>
				<Button
					type="submit"
					variant="contained"
					disabled={
						disabled || locked || busy || value.trim() === ''
					}
					data-testid="qlc-cloud-connect"
				>
					{ replace
						? t( 'cloud.connect.replace' )
						: t( 'cloud.connect.submit' ) }
				</Button>
				{ busy && (
					<CircularProgress
						size={ 20 }
						aria-label={ t( 'cloud.connect.busy' ) }
					/>
				) }
			</Box>
		</Box>
	);
}
