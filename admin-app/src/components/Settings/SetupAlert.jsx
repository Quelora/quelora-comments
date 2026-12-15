/**
 * One slim warning while an essential setup item is missing (task 3.16, decision D147), on the Settings and Dashboard
 * tabs: it names each missing item as a link to the settings section that configures it, and offers the setup wizard.
 * Nothing is shown once the setup is complete. It replaces the status card ported from the cloud dashboard
 * (SetupStatusCard, one card per client there): the plugin serves one site, and each optional feature's state is in
 * its own section.
 *
 * SPDX-License-Identifier: MIT
 */
import { Fragment } from 'react';
import { useTranslation } from 'react-i18next';
import { Alert, Button, Link } from '@mui/material';
import AdminLink from '../../platform/router/AdminLink';
import { isPlainClick, navigate } from '../../platform/router/navigate';
import { missingSetupItems } from './setupChecklist';

/**
 * @param {Object}                    props
 * @param {Object}                    props.client      The saved site (S1), or null while unknown.
 * @param {(section: string) => void} [props.onSection] Opens a section in place of following the link (the Settings
 *                                                      tab, which also moves the focus to the section).
 * @param {boolean}                   [props.wizard]    Whether to offer the setup wizard (the Settings tab has its own
 *                                                      link above).
 * @return {Element|null} The alert, or nothing.
 */
export default function SetupAlert( { client, onSection, wizard = true } ) {
	const { t } = useTranslation();
	const missing = client ? missingSetupItems( client ) : [];
	if ( ! missing.length ) {
		return null;
	}

	return (
		<Alert
			severity="warning"
			data-testid="qlc-setup-alert"
			sx={ { mb: 2, maxWidth: 900 } }
			action={
				wizard && (
					<Button
						color="inherit"
						size="small"
						onClick={ () => navigate( { tab: 'setup' } ) }
						data-testid="qlc-setup-alert-wizard"
					>
						{ t( 'admin.setup.run_wizard' ) }
					</Button>
				)
			}
		>
			{ t( 'admin.settings.setup_missing' ) }{ ' ' }
			{ missing.map( ( entry, index ) => (
				<Fragment key={ entry.key }>
					{ index > 0 && ', ' }
					<Link
						component={ AdminLink }
						to={ { tab: 'settings', section: entry.section } }
						onClick={ ( event ) => {
							if ( onSection && isPlainClick( event ) ) {
								event.preventDefault();
								onSection( entry.section );
							}
						} }
						color="inherit"
						underline="always"
						data-testid={ `qlc-setup-alert-${ entry.key }` }
					>
						{ t( entry.labelKey ) }
					</Link>
				</Fragment>
			) ) }
		</Alert>
	);
}
