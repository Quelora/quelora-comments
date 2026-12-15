/**
 * The Connection section (specs/cloud-mode.md §4.4): the saved connection (its addresses, the site key's id and the
 * secrets as their mask, decision D46), Test connection, Connect (or replace the connection) and Disconnect, which
 * only local mode allows (the widget and the admin would otherwise point at a cloud the site can no longer reach), and
 * the site verification card (decision D156), which needs no connection.
 *
 * SPDX-License-Identifier: MIT
 */
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Alert,
	Box,
	Button,
	CircularProgress,
	Divider,
	Typography,
} from '@mui/material';
import { disconnect, testConnection } from '../../api/cloud';
import { useConfirm } from '../../platform/notify/useConfirm';
import { useNotify } from '../../platform/notify/useNotify';
import { MODES } from './cloud';
import ConnectForm from './ConnectForm';
import { formatTime } from './format';
import SiteVerificationCard from './SiteVerificationCard';
import TestResults from './TestResults';
import useCloudText from './useCloudText';

/**
 * One line of the saved connection.
 *
 * @param {Object}          props
 * @param {string}          props.label    The label.
 * @param {React.ReactNode} props.children The value.
 * @param {string}          props.testId   The value's test id.
 * @return {Element} The line.
 */
function Line( { label, children, testId } ) {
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
				data-testid={ testId }
				sx={ { m: 0, overflowWrap: 'anywhere', textAlign: 'start' } }
			>
				{ children }
			</Typography>
		</>
	);
}

/**
 * @param {Object}                    props
 * @param {Object}                    props.status    `GET /cloud/status`.
 * @param {(status?: Object) => void} props.onChanged Reloads the tab (with the new status, when the answer has it).
 * @return {Element} The section.
 */
export default function ConnectionSection( { status, onChanged } ) {
	const { t, i18n } = useTranslation();
	const confirm = useConfirm();
	const notify = useNotify();
	const { errorText, codeText } = useCloudText();
	const [ testing, setTesting ] = useState( false );
	const [ test, setTest ] = useState( null );
	const [ connected, setConnected ] = useState( null );
	// Test connection may relay a site verification token: the card reads it again.
	const [ tested, setTested ] = useState( 0 );
	const connection = status.connection;
	// Nothing is sent to Quelora Cloud before its terms are accepted (decision D149).
	const accepted = Boolean( status.terms?.current );
	const shownTest = test || status.status?.lastTest || null;

	const runTest = async () => {
		setTesting( true );
		try {
			setTest( await testConnection() );
			setTested( ( count ) => count + 1 );
			onChanged();
		} catch ( failure ) {
			notify( errorText( failure ), 'error' );
		} finally {
			setTesting( false );
		}
	};

	const remove = async () => {
		if (
			! ( await confirm( {
				title: t( 'cloud.connection.disconnect_title' ),
				text: t( 'cloud.connection.disconnect_text' ),
				confirmText: t( 'cloud.connection.disconnect' ),
				cancelText: t( 'client.cancel' ),
				tone: 'danger',
			} ) )
		) {
			return;
		}
		try {
			onChanged( await disconnect() );
			setTest( null );
			setConnected( null );
			notify( t( 'cloud.connection.disconnected' ), 'success' );
		} catch ( failure ) {
			notify( errorText( failure ), 'error' );
		}
	};

	return (
		<Box data-testid="qlc-cloud-connection">
			<Typography variant="body2" sx={ { mb: 2 } }>
				{ t( 'cloud.connection.lead' ) }
			</Typography>
			{ connection ? (
				<>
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
							mb: 2,
						} }
					>
						<Line
							label={ t( 'cloud.connection.dashboard_api' ) }
							testId="qlc-cloud-dashboard-api"
						>
							{ connection.dashboardApiUrl }
						</Line>
						<Line
							label={ t( 'cloud.connection.public_api' ) }
							testId="qlc-cloud-public-api"
						>
							{ connection.publicApiUrl ||
								t( 'cloud.connection.unknown' ) }
						</Line>
						<Line
							label={ t( 'cloud.connection.site_key' ) }
							testId="qlc-cloud-site-key"
						>
							{ connection.siteKey?.hasValue
								? `${ connection.siteKey.keyId } · ${ connection.siteKey.value }`
								: t( 'cloud.connection.no_site_key' ) }
						</Line>
						<Line
							label={ t( 'cloud.connection.widget_secret' ) }
							testId="qlc-cloud-widget-secret"
						>
							{ connection.widgetSecret?.hasValue
								? connection.widgetSecret.value
								: t( 'cloud.connection.missing' ) }
						</Line>
					</Box>
					{ ( connection.unreadable || [] ).length > 0 && (
						<Alert severity="error" sx={ { mb: 2 } }>
							{ t( 'cloud.connection.unreadable' ) }
						</Alert>
					) }
					{ status.development?.honoured &&
						( status.development.dashboardApiUrl ||
							status.development.publicApiUrl ) && (
							<Alert
								severity="info"
								sx={ { mb: 2 } }
								data-testid="qlc-cloud-dev"
							>
								{ t( 'cloud.connection.development' ) }
							</Alert>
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
							variant="outlined"
							onClick={ runTest }
							disabled={ testing || ! accepted }
							data-testid="qlc-cloud-test"
						>
							{ t( 'cloud.connection.test' ) }
						</Button>
						{ testing && (
							<CircularProgress
								size={ 20 }
								aria-label={ t( 'cloud.connection.testing' ) }
							/>
						) }
						{ shownTest?.at && ! test && (
							<Typography variant="body2" color="text.secondary">
								{ t( 'cloud.connection.last_test_at', {
									time: formatTime(
										shownTest.at,
										i18n.language
									),
								} ) }
							</Typography>
						) }
					</Box>
					{ shownTest && <TestResults result={ shownTest } /> }
				</>
			) : (
				<Alert
					severity="info"
					sx={ { mb: 2 } }
					data-testid="qlc-cloud-not-connected"
				>
					{ t( 'cloud.connection.none' ) }
				</Alert>
			) }
			{ connected?.cloudSettings && (
				<Alert
					severity={
						connected.cloudSettings.applied ? 'success' : 'warning'
					}
					sx={ { mt: 2 } }
					data-testid="qlc-cloud-cloud-settings"
				>
					{ connected.cloudSettings.applied
						? t( 'cloud.connect.settings_applied' )
						: t( 'cloud.connect.settings_not_applied', {
								reason: codeText(
									connected.cloudSettings.code
								),
							} ) }
				</Alert>
			) }
			<Divider sx={ { my: 3 } } />
			<SiteVerificationCard reloadKey={ tested } />
			<Divider sx={ { my: 3 } } />
			<Typography
				variant="subtitle1"
				component="h3"
				sx={ { fontWeight: 600, mb: 1 } }
			>
				{ connection
					? t( 'cloud.connection.replace_title' )
					: t( 'cloud.connection.connect_title' ) }
			</Typography>
			<ConnectForm
				replace={ Boolean( connection ) }
				locked={ ! accepted }
				onConnected={ ( answer ) => {
					setConnected( answer );
					setTest( null );
					notify( t( 'cloud.connect.done' ), 'success' );
					onChanged( answer );
				} }
			/>
			{ connection && (
				<>
					<Divider sx={ { my: 3 } } />
					<Typography
						variant="subtitle1"
						component="h3"
						sx={ { fontWeight: 600, mb: 1 } }
					>
						{ t( 'cloud.connection.disconnect_title' ) }
					</Typography>
					<Typography variant="body2" sx={ { mb: 1.5 } }>
						{ status.mode === MODES.local
							? t( 'cloud.connection.disconnect_help' )
							: t( 'cloud.connection.disconnect_blocked' ) }
					</Typography>
					<Button
						color="error"
						variant="outlined"
						onClick={ remove }
						disabled={ status.mode !== MODES.local }
						data-testid="qlc-cloud-disconnect"
					>
						{ t( 'cloud.connection.disconnect' ) }
					</Button>
				</>
			) }
		</Box>
	);
}
