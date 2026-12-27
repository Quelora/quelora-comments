/**
 * The Cloud tab (`tab=cloud`, task 5.9; survey §7.3): everything about Quelora Cloud in one place, in the Settings
 * tab's inline layout (decision D117): a navigation of sections, each reachable from the URL (`section`), every
 * section shown whole.
 *
 * - Overview: the status card (mode, where the data lives, who sends the notification e-mails, the connection, the
 *   sync jobs, why a switch is blocked) and, in local mode, what Quelora Cloud offers (decision D101), or in cloud
 *   mode the account card with the way back and the plan (decision D100).
 * - Connection: connect, test, disconnect (specs/cloud-mode.md §4.4).
 * - Move to Quelora Cloud: the guided move (§6.5), until the site is in cloud mode.
 * - Import from Quelora Cloud, or "Return to local mode" in cloud mode: the import (stage 5.8).
 *
 * Above the Connection and Move sections, and on the Overview while a newer version waits, the acceptance of Quelora
 * Cloud's terms (decision D149): nothing is sent to the cloud before it, so their buttons wait for it.
 *
 * While Quelora Cloud takes no new site (decision D165, `availability` of the status), a site without a connection
 * sees a short notice instead of the connection, the move and the terms, and the promotion without its move button.
 * Until an administrator asks, the answer is unknown: the same places show what the check contacts and its button,
 * and opening the tab reads nothing from Quelora's server.
 *
 * The tab has no settings form, so no Save bar: each action applies at once, the destructive ones after a question,
 * and a typed connection string that was not connected asks before it is left behind. The connection's routes answer
 * in every mode; nothing here calls the cloud from the browser.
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
	Paper,
	Typography,
} from '@mui/material';
import { getMigration, getStatus } from '../api/cloud';
import SectionNav from '../components/Common/SectionNav';
import AccountCard from '../components/Cloud/AccountCard';
import AvailabilityCheck from '../components/Cloud/AvailabilityCheck';
import {
	MODES,
	cloudUnavailable,
	cloudUnchecked,
	routeOf,
	sectionGroups,
	sectionOf,
} from '../components/Cloud/cloud';
import ConnectionSection from '../components/Cloud/ConnectionSection';
import ImportSection from '../components/Cloud/ImportSection';
import MoveFlow from '../components/Cloud/MoveFlow';
import PromotionCard from '../components/Cloud/PromotionCard';
import StatusCard from '../components/Cloud/StatusCard';
import TermsConsent from '../components/Cloud/TermsConsent';
import UnavailableNotice from '../components/Cloud/UnavailableNotice';
import useCloudText from '../components/Cloud/useCloudText';
import { getBootstrap } from '../platform/bootstrap';
import { useAdminRoute } from '../platform/router/useAdminRoute';

/**
 * @return {Element} The tab.
 */
export default function CloudPage() {
	const { t } = useTranslation();
	const route = useAdminRoute();
	const bootstrap = getBootstrap();
	const { errorText } = useCloudText();
	const [ status, setStatus ] = useState( null );
	const [ migration, setMigration ] = useState( null );
	const [ loadError, setLoadError ] = useState( '' );

	const load = useCallback( async () => {
		try {
			const [ nextStatus, nextMigration ] = await Promise.all( [
				getStatus(),
				getMigration(),
			] );
			setStatus( nextStatus );
			setMigration( nextMigration );
			setLoadError( '' );
		} catch ( failure ) {
			setLoadError( errorText( failure ) );
		}
	}, [ errorText ] );

	useEffect( () => {
		load();
	}, [ load ] );

	// An answer that carries the status (connect, disconnect) replaces it; the migration is read again either way.
	const changed = useCallback(
		async ( answer ) => {
			if (
				answer &&
				typeof answer === 'object' &&
				'connected' in answer
			) {
				setStatus( answer );
			}
			await load();
		},
		[ load ]
	);

	const migrationChanged = useCallback( ( next ) => {
		setMigration( next );
		setStatus( ( current ) =>
			current
				? {
						...current,
						mode: next.mode,
						switchToCloud: next.switchToCloud,
					}
				: current
		);
	}, [] );

	if ( loadError && ! status ) {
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
	if ( ! status || ! migration ) {
		return (
			<Box sx={ { display: 'flex', justifyContent: 'center', py: 6 } }>
				<CircularProgress />
			</Box>
		);
	}

	const mode = migration.mode || status.mode;
	const open = sectionOf( route.section, mode );
	// The app read the mode when the page loaded; switching to or from cloud mode elsewhere (WP-CLI, another
	// administrator) changes what every tab calls.
	const stale =
		( bootstrap.mode || MODES.local ) !== mode &&
		( mode === MODES.cloud || bootstrap.mode === MODES.cloud );

	const unavailable = cloudUnavailable( status );
	const unchecked = cloudUnchecked( status );
	// The terms where an action needs them, and wherever a newer version waits for an administrator.
	const showTerms =
		! unavailable &&
		! unchecked &&
		Boolean( status.terms ) &&
		( [ 'connection', 'move' ].includes( open.key ) ||
			( ! status.terms.current &&
				( Boolean( status.terms.accepted ) ||
					mode !== MODES.local ) ) );

	let content = null;
	if ( open.key === 'overview' ) {
		content = (
			<Box sx={ { display: 'flex', flexDirection: 'column', gap: 2 } }>
				<StatusCard status={ { ...status, mode } } />
				{ mode === MODES.cloud ? (
					<AccountCard
						status={ status }
						dashboardUrl={
							status.status?.dashboardUrl ||
							bootstrap.cloudDashboardUrl ||
							null
						}
					/>
				) : (
					<>
						{ unavailable && <UnavailableNotice /> }
						{ unchecked && (
							<AvailabilityCheck onChanged={ changed } />
						) }
						<PromotionCard
							moving={ mode === MODES.migrating }
							canMove={ ! unavailable && ! unchecked }
						/>
					</>
				) }
			</Box>
		);
	} else if ( unavailable && [ 'connection', 'move' ].includes( open.key ) ) {
		content = <UnavailableNotice />;
	} else if ( unchecked && [ 'connection', 'move' ].includes( open.key ) ) {
		content = <AvailabilityCheck onChanged={ changed } />;
	} else if ( open.key === 'connection' ) {
		content = (
			<ConnectionSection
				status={ { ...status, mode } }
				onChanged={ changed }
			/>
		);
	} else if ( open.key === 'move' ) {
		content = (
			<MoveFlow
				status={ status }
				migration={ migration }
				onMigration={ migrationChanged }
				onChanged={ changed }
			/>
		);
	} else if ( open.key === 'import' ) {
		content = (
			<ImportSection
				mode={ mode }
				migration={ migration }
				storage={ status.storage }
				onChanged={ changed }
			/>
		);
	}

	return (
		<Box data-testid="qlc-cloud" data-mode={ mode }>
			{ stale && (
				<Alert
					severity="warning"
					sx={ { mb: 2 } }
					data-testid="qlc-cloud-stale"
					action={
						<Button
							color="inherit"
							size="small"
							onClick={ () => window.location.reload() }
						>
							{ t( 'admin.reload' ) }
						</Button>
					}
				>
					{ t( 'cloud.mode_changed' ) }
				</Alert>
			) }
			<Box
				sx={ {
					display: 'grid',
					gridTemplateColumns: {
						xs: 'minmax(0, 1fr)',
						md: '220px minmax(0, 1fr)',
					},
					gap: 3,
					alignItems: 'start',
				} }
			>
				<SectionNav
					groups={ sectionGroups( mode ).filter(
						( group ) => group.sections.length > 0
					) }
					current={ open.key }
					routeOf={ routeOf }
					label={ t( 'cloud.sections' ) }
					idPrefix="qlc-cloud"
				/>
				<Paper
					elevation={ 0 }
					component="section"
					aria-labelledby="qlc-cloud-heading"
					data-testid="qlc-cloud-panel"
					data-section={ open.key }
					sx={ { p: { xs: 2, md: 3 }, minWidth: 0 } }
				>
					<Typography
						variant="h6"
						component="h2"
						id="qlc-cloud-heading"
						data-testid="qlc-cloud-heading"
						sx={ { fontWeight: 600, mb: 2 } }
					>
						{ t( open.labelKey ) }
					</Typography>
					{ showTerms && (
						<TermsConsent
							terms={ status.terms }
							onChanged={ changed }
						/>
					) }
					{ content }
				</Paper>
			</Box>
		</Box>
	);
}
