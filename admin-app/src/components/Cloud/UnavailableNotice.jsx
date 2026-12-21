/**
 * What the Cloud tab says while Quelora Cloud takes no new site (decision D165): in place of the connection and the
 * move, and above the promotion. Short, and clear that nothing is missing on the site.
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import { Alert, AlertTitle } from '@mui/material';

/**
 * @return {Element} The notice.
 */
export default function UnavailableNotice() {
	const { t } = useTranslation();
	return (
		<Alert
			severity="info"
			sx={ { mb: 2 } }
			data-testid="qlc-cloud-unavailable"
		>
			<AlertTitle>{ t( 'cloud.unavailable.title' ) }</AlertTitle>
			{ t( 'cloud.unavailable.text' ) }
		</Alert>
	);
}
