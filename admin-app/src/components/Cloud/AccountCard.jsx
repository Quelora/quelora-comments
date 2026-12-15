/**
 * The account card of cloud mode (task 5.9; survey §7.4), in place of the promotion: the site's client in Quelora
 * Cloud and what the cloud reports it offers (cloud item C12), the plan's modules and limits (read-only, bridge
 * contract v1 §6: nothing in the plugin depends on them, decision D148), the way back to local mode (the import,
 * stage 5.8) and the links out decision D100 allows: the plan (billing only) and the enterprise modules the cloud
 * manages. Every community feature stays in wp-admin.
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import {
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
	CAPABILITIES,
	PLAN_LIMITS,
	PLAN_MODULES,
	enterpriseModules,
	planOf,
	routeOf,
} from './cloud';
import { hostOf } from './format';
import { visuallyHidden } from './PromotionCard';

/**
 * A link out to the cloud dashboard.
 *
 * @param {Object} props
 * @param {string} props.href   The address.
 * @param {string} props.label  The text.
 * @param {string} props.testId The test id.
 * @return {Element} The link.
 */
function OutLink( { href, label, testId } ) {
	const { t } = useTranslation();
	return (
		<Button
			href={ href }
			target="_blank"
			rel="noopener noreferrer"
			endIcon={ <OpenInNewIcon fontSize="small" /> }
			data-testid={ testId }
		>
			{ label }
			<Box component="span" sx={ visuallyHidden }>
				{ t( 'cloud.new_tab' ) }
			</Box>
		</Button>
	);
}

/**
 * @param {Object}  props
 * @param {Object}  props.status       `GET /cloud/status`.
 * @param {?string} props.dashboardUrl The cloud dashboard's address the cloud reported, or null.
 * @return {Element} The card.
 */
export default function AccountCard( { status, dashboardUrl } ) {
	const { t, i18n } = useTranslation();
	const capabilities = status.status?.capabilities || {};
	const modules = enterpriseModules( capabilities );
	const plan = planOf( status.status );
	const moduleName = ( key ) =>
		PLAN_MODULES.includes( key ) ? t( `cloud.plan.module.${ key }` ) : key;
	const limitName = ( key ) =>
		PLAN_LIMITS.includes( key ) ? t( `cloud.plan.limit.${ key }` ) : key;
	const number = new Intl.NumberFormat( i18n.language );
	return (
		<Card
			component="section"
			aria-labelledby="qlc-cloud-account-title"
			data-testid="qlc-cloud-account"
		>
			<CardContent>
				<Typography
					variant="h6"
					component="h3"
					id="qlc-cloud-account-title"
					sx={ { fontWeight: 600, mb: 0.5 } }
				>
					{ t( 'cloud.account.title' ) }
				</Typography>
				<Typography variant="body2" sx={ { mb: 1.5 } }>
					{ t( 'cloud.account.lead', {
						host: hostOf( status.connection?.dashboardApiUrl ),
					} ) }
				</Typography>
				<Typography
					variant="body2"
					component="h4"
					sx={ { fontWeight: 600, mb: 0.5 } }
				>
					{ t( 'cloud.account.offers' ) }
				</Typography>
				<Box
					sx={ { display: 'flex', flexWrap: 'wrap', gap: 1, mb: 2 } }
					data-testid="qlc-cloud-capabilities"
				>
					{ CAPABILITIES.map( ( name ) => (
						<Chip
							key={ name }
							size="small"
							variant={
								capabilities[ name ] ? 'filled' : 'outlined'
							}
							color={
								capabilities[ name ] ? 'success' : 'default'
							}
							label={ t(
								capabilities[ name ]
									? 'cloud.account.capability_on'
									: 'cloud.account.capability_off',
								{ name: t( `cloud.capability.${ name }` ) }
							) }
							data-capability={ name }
						/>
					) ) }
				</Box>
				{ plan && (
					<Box sx={ { mb: 2 } } data-testid="qlc-cloud-plan-details">
						<Typography
							variant="body2"
							component="h4"
							sx={ { fontWeight: 600, mb: 0.5 } }
						>
							{ t( 'cloud.plan.title' ) }
						</Typography>
						<Typography variant="body2" sx={ { mb: 0.5 } }>
							{ plan.modules.length > 0
								? t( 'cloud.plan.modules', {
										modules: plan.modules
											.map( moduleName )
											.join( ', ' ),
									} )
								: t( 'cloud.plan.no_modules' ) }
						</Typography>
						{ plan.limits.length > 0 && (
							<Box
								component="ul"
								sx={ { m: 0, pl: 2.5 } }
								data-testid="qlc-cloud-plan-limits"
							>
								{ plan.limits.map( ( [ key, value ] ) => (
									<Typography
										component="li"
										variant="body2"
										key={ key }
										data-limit={ key }
									>
										{ t( 'cloud.plan.limit_value', {
											name: limitName( key ),
											value: number.format( value ),
										} ) }
									</Typography>
								) ) }
							</Box>
						) }
						<Typography variant="body2" color="text.secondary">
							{ t( 'cloud.plan.read_only' ) }
						</Typography>
					</Box>
				) }
				{ modules.length > 0 && (
					<Box sx={ { mb: 2 } } data-testid="qlc-cloud-modules">
						<Typography variant="body2" sx={ { mb: 0.5 } }>
							{ t( 'cloud.account.modules', {
								modules: modules.join( ', ' ),
							} ) }
						</Typography>
						{ dashboardUrl && (
							<OutLink
								href={ dashboardUrl }
								label={ t( 'cloud.account.manage_modules' ) }
								testId="qlc-cloud-modules-link"
							/>
						) }
					</Box>
				) }
				<Box sx={ { display: 'flex', flexWrap: 'wrap', gap: 1 } }>
					<Button
						variant="outlined"
						component={ AdminLink }
						to={ routeOf( 'import' ) }
						data-testid="qlc-cloud-way-back"
					>
						{ t( 'cloud.account.way_back' ) }
					</Button>
					{ dashboardUrl ? (
						<OutLink
							href={ dashboardUrl }
							label={ t( 'cloud.account.plan' ) }
							testId="qlc-cloud-plan"
						/>
					) : (
						<Typography
							variant="body2"
							color="text.secondary"
							sx={ { alignSelf: 'center' } }
						>
							{ t( 'cloud.account.no_dashboard' ) }
						</Typography>
					) }
				</Box>
			</CardContent>
		</Card>
	);
}
