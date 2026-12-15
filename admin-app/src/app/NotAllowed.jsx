/**
 * Shown on the URL of a section the user's capabilities do not allow (specs/admin-ui-porting.md §4.8). The section
 * has no tab or menu entry for that user; the admin API would refuse its requests anyway.
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import Alert from '@mui/material/Alert';

/**
 * @return {Element} The notice.
 */
export default function NotAllowed() {
	const { t } = useTranslation();

	return (
		<Alert severity="warning" data-testid="qlc-not-allowed">
			{ t( 'admin.not_allowed' ) }
		</Alert>
	);
}
