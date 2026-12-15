/**
 * Where export and import packages are kept (decision D121 item 5): a random folder under uploads, protected by deny
 * rules that Apache and IIS read and by its unguessable name; nginx and other servers read no rules, so there only
 * the name protects a package, which holds the site's data and decrypted provider keys. Until
 * `QUELORA_COMMENTS_EXPORT_DIR` moves the folder outside the web root, the Cloud tab recommends it: firmly when
 * WordPress detected a server that ignores the rules, and as advice otherwise (a proxy can hide the server, and
 * Apache may ignore `.htaccess`).
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import { Alert, Box } from '@mui/material';

/**
 * @param {Object}  props
 * @param {?Object} props.storage `{outsideWebRoot, webServer}` of `GET /cloud/status`.
 * @return {Element|null} The notice.
 */
export default function StorageNotice( { storage } ) {
	const { t } = useTranslation();
	if ( ! storage || storage.outsideWebRoot ) {
		return null;
	}
	const readsRules = [ 'apache', 'iis' ].includes( storage.webServer );
	return (
		<Alert
			severity={ readsRules ? 'info' : 'warning' }
			data-testid="qlc-cloud-storage"
			data-server={ storage.webServer }
			sx={ { mt: 2 } }
		>
			{ readsRules
				? t( 'cloud.storage.rules' )
				: t( 'cloud.storage.no_rules' ) }{ ' ' }
			{ t( 'cloud.storage.advice' ) }
			<Box
				component="code"
				dir="ltr"
				sx={ {
					display: 'block',
					mt: 1,
					p: 1,
					bgcolor: 'action.hover',
					overflowWrap: 'anywhere',
				} }
			>
				{
					"define( 'QUELORA_COMMENTS_EXPORT_DIR', '/path/outside/the/web/root/quelora' );"
				}
			</Box>
		</Alert>
	);
}
