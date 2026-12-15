/**
 * The Gamification tab (`tab=gamification`, task 7.7, specs/gamification.md §6.1): the switch of the plugin's
 * gamification extension and, while it is on, its screens in the Settings tab's inline layout (decision D117): a
 * navigation of sections, each reachable from the URL (`section`, and `level`, `quest`, `member` or `item` for one),
 * forms with a sticky Save bar where editing applies, and a question before unsaved changes are lost.
 *
 * - Off: a short explanation and the switch, nothing else. Turning it on creates its tables and the default rules and
 *   levels (§3.12) before the answer.
 * - In cloud mode the cloud runs gamification (§10.1): the tab says so and links to the cloud dashboard (decision
 *   D100) instead of showing screens whose routes the core refuses there.
 * - The cloud dashboard's tabs become sections: Overview (its Dashboard: the economy), Members (its Users: state,
 *   ledger, coin adjustments, level assignment), Currency (the rest of its Dashboard), Rules, Levels, Quests, Shop
 *   (task 7.4: items, their images and the GIF unlock setting) and Packs (task 7.5: the `.gpack` import).
 *
 * The app draws this tab itself instead of through the extension screen slot (§11.1 item 9): it must show while the
 * extension is off, and it uses the app's router guard, dialogs, notices, theme and translations, which a separately
 * built screen would have to bundle again. It is its own chunk, loaded only when the tab opens.
 *
 * SPDX-License-Identifier: MIT
 */
import { useCallback, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Alert,
	AlertTitle,
	Box,
	Button,
	CircularProgress,
	FormControlLabel,
	Paper,
	Switch,
	Typography,
} from '@mui/material';
import { OpenInNew as OpenInNewIcon } from '@mui/icons-material';
import { getConfig, updateConfig } from '../api/gamification';
import SectionNav from '../components/Common/SectionNav';
import CurrencySection from '../components/Gamification/CurrencySection';
import LevelsSection from '../components/Gamification/LevelsSection';
import MembersSection from '../components/Gamification/MembersSection';
import OverviewSection from '../components/Gamification/OverviewSection';
import QuestsSection from '../components/Gamification/QuestsSection';
import RulesSection from '../components/Gamification/RulesSection';
import PacksSection from '../components/Gamification/PacksSection';
import ShopSection from '../components/Gamification/ShopSection';
import {
	routeOf,
	SECTION_GROUPS,
	sectionOf,
} from '../components/Gamification/gamification';
import { failureText } from '../components/Moderation/moderationText';
import { getBootstrap } from '../platform/bootstrap';
import { useConfirm } from '../platform/notify/useConfirm';
import { useNotify } from '../platform/notify/useNotify';
import { useAdminRoute } from '../platform/router/useAdminRoute';

/**
 * The switch, labelled with the state.
 *
 * @param {Object}                props
 * @param {boolean}               props.enabled  Whether gamification is on.
 * @param {boolean}               props.busy     Whether a change runs.
 * @param {(on: boolean) => void} props.onChange Turns it on or off.
 * @return {Element} The switch.
 */
function EnableSwitch( { enabled, busy, onChange } ) {
	const { t } = useTranslation();
	return (
		<FormControlLabel
			sx={ { m: 0, gap: 1 } }
			control={
				<Switch
					checked={ enabled }
					disabled={ busy }
					onChange={ ( event ) => onChange( event.target.checked ) }
					slotProps={ {
						input: {
							'data-testid': 'qlc-gamification-switch',
							'aria-describedby': 'qlc-gamification-state',
						},
					} }
				/>
			}
			label={
				<Typography
					component="span"
					variant="body2"
					id="qlc-gamification-state"
					sx={ { fontWeight: 600 } }
				>
					{ enabled
						? t( 'gamification.switch_on' )
						: t( 'gamification.switch_off' ) }
				</Typography>
			}
		/>
	);
}

/**
 * In cloud mode: the cloud runs it.
 *
 * @param {Object}      props
 * @param {string|null} props.url The cloud dashboard's address.
 * @return {Element} The notice.
 */
function CloudNotice( { url } ) {
	const { t } = useTranslation();
	return (
		<Alert
			severity="info"
			data-testid="qlc-gamification-cloud"
			action={
				url ? (
					<Button
						color="inherit"
						size="small"
						href={ url }
						target="_blank"
						rel="noopener noreferrer"
						endIcon={ <OpenInNewIcon fontSize="small" /> }
						data-testid="qlc-gamification-cloud-link"
					>
						{ t( 'gamification.cloud.open' ) }
						<Box component="span" sx={ visuallyHidden }>
							{ t( 'gamification.new_tab' ) }
						</Box>
					</Button>
				) : undefined
			}
		>
			<AlertTitle>{ t( 'gamification.cloud.title' ) }</AlertTitle>
			{ t( 'gamification.cloud.text' ) }
			{ ! url && ` ${ t( 'gamification.cloud.no_link' ) }` }
		</Alert>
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
 * While off: what it is and the switch.
 *
 * @param {Object}                props
 * @param {boolean}               props.busy     Whether turning it on runs.
 * @param {(on: boolean) => void} props.onChange Turns it on.
 * @return {Element} The explanation.
 */
function Intro( { busy, onChange } ) {
	const { t } = useTranslation();
	return (
		<Paper
			elevation={ 0 }
			component="section"
			aria-labelledby="qlc-gamification-intro-title"
			data-testid="qlc-gamification-intro"
			sx={ { p: { xs: 2, md: 3 }, maxWidth: 760 } }
		>
			<Typography
				variant="h6"
				component="h2"
				id="qlc-gamification-intro-title"
				sx={ { fontWeight: 600, mb: 1 } }
			>
				{ t( 'gamification.intro.title' ) }
			</Typography>
			<Typography variant="body2" sx={ { mb: 1.5 } }>
				{ t( 'gamification.intro.what' ) }
			</Typography>
			<Typography variant="body2" color="text.secondary" sx={ { mb: 2 } }>
				{ t( 'gamification.intro.how' ) }
			</Typography>
			<Box sx={ { display: 'flex', alignItems: 'center', gap: 2 } }>
				<EnableSwitch
					enabled={ false }
					busy={ busy }
					onChange={ onChange }
				/>
				{ busy && <CircularProgress size={ 20 } /> }
			</Box>
		</Paper>
	);
}

/**
 * The open section's content.
 *
 * @param {Object}           props
 * @param {string}           props.section  The section's key.
 * @param {Object}           props.route    The route's parameters.
 * @param {Object}           props.config   The config document.
 * @param {(config) => void} props.onConfig Receives a saved config document.
 * @return {Element|null} The content.
 */
function SectionContent( { section, route, config, onConfig } ) {
	switch ( section ) {
		case 'overview':
			return <OverviewSection />;
		case 'members':
			return <MembersSection member={ route.member } />;
		case 'currency':
			return <CurrencySection config={ config } onSaved={ onConfig } />;
		case 'rules':
			return <RulesSection />;
		case 'levels':
			return <LevelsSection item={ route.level } />;
		case 'quests':
			return <QuestsSection item={ route.quest } />;
		case 'shop':
			return (
				<ShopSection
					item={ route.item }
					config={ config }
					onConfig={ onConfig }
				/>
			);
		case 'packs':
			return <PacksSection />;
		default:
			return null;
	}
}

/**
 * @return {Element} The tab.
 */
export default function GamificationPage() {
	const { t } = useTranslation();
	const route = useAdminRoute();
	const confirm = useConfirm();
	const notify = useNotify();
	const bootstrap = getBootstrap();
	const cloud = bootstrap.mode === 'cloud';
	const [ config, setConfig ] = useState( null );
	const [ loadError, setLoadError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ reload, setReload ] = useState( 0 );
	const headingRef = useRef( null );
	const section = sectionOf( route.section ).key;

	useEffect( () => {
		if ( cloud ) {
			return undefined;
		}
		let current = true;
		setLoadError( '' );
		getConfig()
			.then( ( data ) => current && setConfig( data ) )
			.catch(
				( error ) =>
					current &&
					setLoadError(
						failureText( error, t( 'gamification.load_error' ) )
					)
			);
		return () => {
			current = false;
		};
	}, [ cloud, reload, t ] );

	const toggle = useCallback(
		async ( on ) => {
			if (
				! on &&
				! ( await confirm( {
					title: t( 'gamification.off_title' ),
					text: t( 'gamification.off_text' ),
					confirmText: t( 'gamification.off_confirm' ),
					cancelText: t( 'client.cancel' ),
					tone: 'danger',
				} ) )
			) {
				return;
			}
			setBusy( true );
			try {
				setConfig( await updateConfig( { enabled: on } ) );
				notify(
					on
						? t( 'gamification.turned_on' )
						: t( 'gamification.turned_off' ),
					'success'
				);
			} catch ( error ) {
				notify(
					failureText( error, t( 'gamification.switch_error' ) ),
					'error'
				);
			} finally {
				setBusy( false );
			}
		},
		[ confirm, notify, t ]
	);

	if ( cloud ) {
		return <CloudNotice url={ bootstrap.cloudDashboardUrl || null } />;
	}
	if ( loadError ) {
		return (
			<Alert
				severity="error"
				action={
					<Button
						color="inherit"
						size="small"
						onClick={ () => setReload( ( count ) => count + 1 ) }
					>
						{ t( 'admin.reload' ) }
					</Button>
				}
			>
				{ loadError }
			</Alert>
		);
	}
	if ( ! config ) {
		return (
			<Box sx={ { display: 'flex', justifyContent: 'center', py: 6 } }>
				<CircularProgress />
			</Box>
		);
	}
	if ( ! config.enabled ) {
		return <Intro busy={ busy } onChange={ toggle } />;
	}

	const open = sectionOf( section );
	return (
		<Box data-testid="qlc-gamification">
			<Box
				sx={ {
					display: 'flex',
					alignItems: 'center',
					flexWrap: 'wrap',
					gap: 2,
					mb: 2,
				} }
			>
				<EnableSwitch enabled busy={ busy } onChange={ toggle } />
				<Typography
					variant="body2"
					color="text.secondary"
					sx={ { flex: '1 1 320px' } }
				>
					{ t( 'gamification.on_help' ) }
				</Typography>
			</Box>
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
					groups={ SECTION_GROUPS }
					current={ open.key }
					routeOf={ ( key ) => routeOf( key ) }
					label={ t( 'gamification.sections' ) }
					idPrefix="qlc-gamification"
				/>
				<Paper
					elevation={ 0 }
					component="section"
					aria-labelledby="qlc-gamification-heading"
					data-testid="qlc-gamification-panel"
					data-section={ open.key }
					sx={ { p: { xs: 2, md: 3 }, minWidth: 0 } }
				>
					<Typography
						variant="h6"
						component="h2"
						id="qlc-gamification-heading"
						ref={ headingRef }
						tabIndex={ -1 }
						data-testid="qlc-gamification-heading"
						sx={ {
							fontWeight: 600,
							mb: 1,
							'&:focus': { outline: 'none' },
						} }
					>
						{ t( open.labelKey ) }
					</Typography>
					<SectionContent
						key={ open.key }
						section={ open.key }
						route={ route }
						config={ config }
						onConfig={ setConfig }
					/>
				</Paper>
			</Box>
		</Box>
	);
}
