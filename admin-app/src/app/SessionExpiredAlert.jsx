/**
 * The expired-session notice's alert (./SessionNotice.jsx): the user reloads, and WordPress asks for the login if
 * needed.
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import Alert from '@mui/material/Alert';
import Button from '@mui/material/Button';

/**
 * @return {Element} The alert.
 */
export default function SessionExpiredAlert() {
	const { t } = useTranslation();
	return (
		<Alert
			severity="warning"
			sx={ { mb: 2 } }
			data-testid="qlc-session-expired"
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
			{ t( 'admin.session_expired' ) }
		</Alert>
	);
}
