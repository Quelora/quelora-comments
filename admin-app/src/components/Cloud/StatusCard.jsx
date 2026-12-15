/**
 * The Cloud tab's status card (task 5.9; specs/admin-ui-porting.md §1 `ClientCard` → status card): the mode, where
 * the community data lives and who sends the notification e-mails (decision D106), the connection with its last call
 * and test, the account's status (`tenant`, decision D150: a suspended account says what to do; decision D154: so does
 * a read-only one, with a link to buy a plan and the way back), the cloud sync jobs in cloud mode, and why the switch to Quelora Cloud is blocked (`switchToCloud` of `GET /cloud/status`, decision D98). A
 * wp-admin panel.
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import {
	Alert,
	Box,
	Button,
	Card,
	CardContent,
	Chip,
	Typography,
} from '@mui/material';
import { OpenInNew as OpenInNewIcon } from '@mui/icons-material';
import AdminLink from '../../platform/router/AdminLink';
import {
	MODES,
	routeOf,
	tenantReadOnly,
	tenantSuspended,
	testOutcome,
} from './cloud';
import { formatTime, hostOf } from './format';
import { visuallyHidden } from './PromotionCard';
import useCloudText from './useCloudText';

/**
 * One row of the card.
 *
 * @param {Object}          props
 * @param {string}          props.label    The label.
 * @param {string}          props.testId   The value's test id.
 * @param {React.ReactNode} props.children The value.
 * @param {boolean}         [props.ltr]    Whether the value is left-to-right data (ids, addresses).
 * @return {Element} The row.
 */
function Row( { label, testId, children, ltr = false } ) {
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
				data-testid={ testId }
				dir={ ltr ? 'ltr' : undefined }
				sx={ {
					m: 0,
					overflowWrap: 'anywhere',
					textAlign: ltr ? 'start' : undefined,
				} }
			>
				{ children }
			</Typography>
		</>
	);
}

/**
 * @param {Object} props
 * @param {Object} props.status `GET /cloud/status`.
 * @return {Element} The card.
 */
export default function StatusCard( { status } ) {
	const { t, i18n } = useTranslation();
	const { codeText } = useCloudText();
	const mode = status.mode;
	const lastCall = status.status?.lastCall;
	const lastTest = status.status?.lastTest;
	const sync = status.sync;
	const blockers = status.switchToCloud?.blockers || [];
	const warnings = status.switchToCloud?.warnings || [];
	const showSwitch =
		mode === MODES.migrating ||
		( mode === MODES.local && status.connected );

	const tenant = status.status?.tenant?.status || null;
	const suspended = status.connected && tenantSuspended( status.status );
	const readOnly = status.connected && tenantReadOnly( status.status );
	const dashboardUrl = status.status?.dashboardUrl || null;

	let syncText = '';
	if ( suspended && mode === MODES.cloud ) {
		syncText = t( 'cloud.status.sync_suspended', {
			pending: sync?.pending || 0,
		} );
	} else if ( sync?.paused ) {
		syncText = t( 'cloud.status.sync_paused', {
			code: sync.paused.cloudCode || sync.paused.code,
		} );
	} else if ( sync ) {
		syncText = t( 'cloud.status.sync_counts', {
			pending: sync.pending,
			retrying: sync.retrying,
			failed: sync.failed,
		} );
	}

	return (
		<Card
			component="section"
			aria-labelledby="qlc-cloud-status-title"
			data-testid="qlc-cloud-status"
			data-mode={ mode }
		>
			<CardContent>
				<Box
					sx={ {
						display: 'flex',
						alignItems: 'center',
						flexWrap: 'wrap',
						gap: 1,
						mb: 2,
					} }
				>
					<Typography
						variant="h6"
						component="h3"
						id="qlc-cloud-status-title"
						sx={ { fontWeight: 600, flexGrow: 1 } }
					>
						{ t( 'cloud.status.title' ) }
					</Typography>
					<Chip
						size="small"
						color={ mode === MODES.cloud ? 'primary' : 'default' }
						label={ t( `cloud.mode.${ mode }` ) }
						data-testid="qlc-cloud-mode"
					/>
				</Box>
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
					} }
				>
					<Row
						label={ t( 'cloud.status.data' ) }
						testId="qlc-cloud-data"
					>
						{ mode === MODES.cloud
							? t( 'cloud.status.data_cloud' )
							: t( 'cloud.status.data_local' ) }
					</Row>
					<Row
						label={ t( 'cloud.status.emails' ) }
						testId="qlc-cloud-emails"
					>
						{ mode === MODES.cloud
							? t( 'cloud.status.emails_cloud' )
							: t( 'cloud.status.emails_local' ) }
					</Row>
					<Row
						label={ t( 'cloud.status.cid' ) }
						testId="qlc-cloud-cid"
						ltr
					>
						{ status.cid }
					</Row>
					<Row
						label={ t( 'cloud.status.connection' ) }
						testId="qlc-cloud-connection-state"
					>
						{ status.connected
							? t( 'cloud.status.connected', {
									host: hostOf(
										status.connection?.dashboardApiUrl
									),
								} )
							: t( 'cloud.status.not_connected' ) }
					</Row>
					{ status.connected && (
						<Row
							label={ t( 'cloud.status.last_call' ) }
							testId="qlc-cloud-last-call"
						>
							{ lastCall
								? t( 'cloud.status.call', {
										time: formatTime(
											lastCall.at,
											i18n.language
										),
										status: lastCall.status,
										latency: lastCall.latencyMs,
									} ) +
									( lastCall.error
										? ` ${ t( 'cloud.status.call_error', {
												code: lastCall.error,
											} ) }`
										: '' )
								: t( 'cloud.status.none_yet' ) }
						</Row>
					) }
					{ status.connected && (
						<Row
							label={ t( 'cloud.status.last_test' ) }
							testId="qlc-cloud-last-test"
						>
							{ lastTest
								? t(
										testOutcome( lastTest ) === 'failed'
											? 'cloud.status.test_failed'
											: 'cloud.status.test_passed',
										{
											time: formatTime(
												lastTest.at,
												i18n.language
											),
										}
									)
								: t( 'cloud.status.none_yet' ) }
						</Row>
					) }
					{ status.connected && tenant && (
						<Row
							label={ t( 'cloud.status.account' ) }
							testId="qlc-cloud-tenant"
						>
							{ t( `cloud.status.account_${ tenant }` ) }
						</Row>
					) }
					{ mode === MODES.cloud && (
						<Row
							label={ t( 'cloud.status.sync' ) }
							testId="qlc-cloud-sync"
						>
							{ syncText }
						</Row>
					) }
				</Box>
				{ suspended && (
					<Alert
						severity="error"
						sx={ { mt: 2 } }
						data-testid="qlc-cloud-suspended"
					>
						<Typography variant="body2" sx={ { fontWeight: 600 } }>
							{ t( 'cloud.status.suspended' ) }
						</Typography>
						<Typography variant="body2">
							{ t(
								mode === MODES.cloud
									? 'cloud.status.suspended_cloud'
									: 'cloud.status.suspended_local'
							) }
						</Typography>
					</Alert>
				) }
				{ readOnly && (
					<Alert
						severity="warning"
						sx={ { mt: 2 } }
						data-testid="qlc-cloud-read-only"
					>
						<Typography variant="body2" sx={ { fontWeight: 600 } }>
							{ t( 'cloud.status.read_only' ) }
						</Typography>
						<Typography variant="body2">
							{ t(
								mode === MODES.cloud
									? 'cloud.status.read_only_cloud'
									: 'cloud.status.read_only_local'
							) }
						</Typography>
						<Box
							sx={ {
								display: 'flex',
								flexWrap: 'wrap',
								gap: 1,
								mt: 1,
							} }
						>
							{ dashboardUrl ? (
								<Button
									size="small"
									variant="outlined"
									color="inherit"
									href={ dashboardUrl }
									target="_blank"
									rel="noopener noreferrer"
									endIcon={
										<OpenInNewIcon fontSize="small" />
									}
									data-testid="qlc-cloud-read-only-buy"
								>
									{ t( 'cloud.status.read_only_buy' ) }
									<Box component="span" sx={ visuallyHidden }>
										{ t( 'cloud.new_tab' ) }
									</Box>
								</Button>
							) : (
								<Typography
									variant="body2"
									sx={ { alignSelf: 'center' } }
								>
									{ t( 'cloud.account.no_dashboard' ) }
								</Typography>
							) }
							{ mode === MODES.cloud && (
								<Button
									size="small"
									variant="outlined"
									color="inherit"
									component={ AdminLink }
									to={ routeOf( 'import' ) }
									data-testid="qlc-cloud-read-only-way-back"
								>
									{ t( 'cloud.status.read_only_way_back' ) }
								</Button>
							) }
						</Box>
					</Alert>
				) }
				{ mode === MODES.cloud && sync?.paused && (
					<Alert
						severity="error"
						sx={ { mt: 2 } }
						data-testid="qlc-cloud-paused"
					>
						{ t( 'cloud.status.paused_help' ) }
					</Alert>
				) }
				{ showSwitch && blockers.length > 0 && (
					<Alert
						severity="warning"
						sx={ { mt: 2 } }
						data-testid="qlc-cloud-blockers"
					>
						<Typography variant="body2" sx={ { fontWeight: 600 } }>
							{ t( 'cloud.status.blocked' ) }
						</Typography>
						<Box component="ul" sx={ { m: 0, mt: 0.5, pl: 2.5 } }>
							{ blockers.map( ( code ) => (
								<li key={ code } data-code={ code }>
									{ codeText( code ) }
								</li>
							) ) }
						</Box>
					</Alert>
				) }
				{ showSwitch &&
					blockers.length === 0 &&
					warnings.length > 0 && (
						<Alert
							severity="info"
							sx={ { mt: 2 } }
							data-testid="qlc-cloud-warnings"
						>
							{ t( 'cloud.status.warnings' ) }
						</Alert>
					) }
			</CardContent>
		</Card>
	);
}
