/**
 * Setup step 2, Authentication. In the original (src/components/Setup/steps/Step3Auth.jsx) the site chose between
 * Quelora's login and its own and entered a JWT secret and login URLs. Here commenters sign in with their WordPress
 * account (specs/admin-ui-porting.md Q4, decisions D1, D68): the step says so, shows WordPress's login and
 * registration screens and whether visitors may register, and links to where WordPress changes that. It saves
 * nothing.
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import { Alert, Box, Link, Paper, Stack, Typography } from '@mui/material';

/**
 * One line of the step: a label and a value.
 *
 * @param {Object}          props
 * @param {string}          props.label    The label.
 * @param {React.ReactNode} props.children The value.
 * @return {Element} The line.
 */
function Line( { label, children } ) {
	return (
		<Box>
			<Typography variant="subtitle2" fontWeight={ 600 }>
				{ label }
			</Typography>
			<Typography
				variant="body2"
				color="text.secondary"
				sx={ { overflowWrap: 'anywhere' } }
			>
				{ children }
			</Typography>
		</Box>
	);
}

/**
 * @param {Object} props
 * @param {Object} props.bootstrap The bootstrap object (`auth`).
 * @return {Element} The step.
 */
export default function AuthStep( { bootstrap } ) {
	const { t } = useTranslation();
	const auth = bootstrap.auth || {};

	return (
		<Box>
			<Typography variant="h5" fontWeight={ 700 } gutterBottom>
				{ t( 'setup.auth.title' ) }
			</Typography>
			<Typography variant="body2" color="text.secondary" mb={ 3 }>
				{ t( 'admin.setup.auth_subtitle' ) }
			</Typography>

			<Paper variant="outlined" sx={ { p: 2 } }>
				<Stack spacing={ 2 }>
					<Line label={ t( 'setup.auth.login_url' ) }>
						{ auth.loginUrl }
					</Line>
					<Line label={ t( 'admin.setup.registration' ) }>
						<span data-testid="qlc-setup-registration">
							{ auth.canRegister
								? t( 'admin.setup.registration_open' )
								: t( 'admin.setup.registration_closed' ) }
						</span>
						{ auth.canRegister && (
							<>
								<br />
								{ auth.registrationUrl }
							</>
						) }
					</Line>
				</Stack>
			</Paper>

			<Alert severity="info" sx={ { mt: 3 } }>
				{ t( 'admin.setup.auth_hint' ) }{ ' ' }
				<Link href={ auth.settingsUrl }>
					{ t( 'admin.setup.general_settings' ) }
				</Link>
			</Alert>
		</Box>
	);
}
