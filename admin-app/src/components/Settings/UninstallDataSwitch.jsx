/**
 * Settings → General: "Delete all data on uninstall" (task 6.6, decision D132), the opt-in `uninstall.php` reads.
 * Plugin addition, not ported.
 *
 * The switch is not part of the settings form: it applies at once through its own route (`/settings/uninstall`), so
 * Save and Cancel never change it. Turning it on asks first, with what deleting the plugin will then remove; turning
 * it off needs no confirmation. The warning stays visible while it is on.
 *
 * SPDX-License-Identifier: MIT
 */
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Alert,
	Box,
	FormControlLabel,
	Switch,
	Typography,
} from '@mui/material';
import {
	fetchDeleteDataOnUninstall,
	saveDeleteDataOnUninstall,
} from '../../api/settings';
import { useConfirm } from '../../platform/notify/useConfirm';
import { useNotify } from '../../platform/notify/useNotify';

/**
 * The failure's text: the API's message when it has one.
 *
 * @param {Object} failure The rejected request.
 * @return {string} The text.
 */
function detailOf( failure ) {
	return failure?.response?.data?.error || failure?.message || '';
}

/**
 * @return {Element} The switch, its help and, while it is on, the warning.
 */
export default function UninstallDataSwitch() {
	const { t } = useTranslation();
	const confirm = useConfirm();
	const notify = useNotify();
	const [ enabled, setEnabled ] = useState( null );
	const [ busy, setBusy ] = useState( false );

	useEffect( () => {
		let active = true;
		fetchDeleteDataOnUninstall()
			.then( ( value ) => active && setEnabled( value ) )
			.catch( () => active && setEnabled( false ) );
		return () => {
			active = false;
		};
	}, [] );

	const change = async ( next ) => {
		if (
			next &&
			! ( await confirm( {
				title: t( 'admin.settings.uninstall_confirm_title' ),
				text: t( 'admin.settings.uninstall_confirm_text' ),
				confirmText: t( 'admin.settings.uninstall_confirm' ),
				cancelText: t( 'client.cancel' ),
				tone: 'danger',
			} ) )
		) {
			return;
		}
		setBusy( true );
		try {
			const stored = await saveDeleteDataOnUninstall( next );
			setEnabled( stored );
			notify(
				t(
					stored
						? 'admin.settings.uninstall_on'
						: 'admin.settings.uninstall_off'
				),
				'success'
			);
		} catch ( failure ) {
			notify(
				t( 'admin.settings.uninstall_error', {
					detail: detailOf( failure ),
				} ),
				'error'
			);
		} finally {
			setBusy( false );
		}
	};

	return (
		<Box
			sx={ { mt: 4, pt: 2, borderTop: 1, borderColor: 'divider' } }
			data-testid="qlc-settings-uninstall"
		>
			<Typography variant="subtitle1" component="h3">
				{ t( 'admin.settings.uninstall_title' ) }
			</Typography>
			<FormControlLabel
				control={
					<Switch
						checked={ enabled === true }
						disabled={ enabled === null || busy }
						onChange={ ( e ) => change( e.target.checked ) }
						slotProps={ {
							input: {
								'data-testid': 'qlc-settings-delete-data',
							},
						} }
					/>
				}
				label={ t( 'admin.settings.uninstall_switch' ) }
			/>
			<Typography variant="caption" color="textSecondary" display="block">
				{ t( 'admin.settings.uninstall_help' ) }
			</Typography>
			{ enabled === true && (
				<Alert
					severity="warning"
					sx={ { mt: 1 } }
					data-testid="qlc-settings-delete-data-warning"
				>
					{ t( 'admin.settings.uninstall_warning' ) }
				</Alert>
			) }
		</Box>
	);
}
