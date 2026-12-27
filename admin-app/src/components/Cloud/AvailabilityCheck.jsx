/**
 * What the Cloud tab shows while the site has not asked whether Quelora Cloud takes new sites (decision D165): what
 * the check contacts, and the button that starts it. Nothing is read from Quelora's server before the click
 * (WordPress.org guideline 7).
 *
 * SPDX-License-Identifier: MIT
 */
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Alert, AlertTitle, Box, Button } from '@mui/material';
import { checkAvailability } from '../../api/cloud';
import useCloudText from './useCloudText';

/**
 * @param {Object}                    props
 * @param {(status?: Object) => void} props.onChanged Receives the status the check answered.
 * @return {Element} The notice with its button.
 */
export default function AvailabilityCheck( { onChanged } ) {
	const { t } = useTranslation();
	const { errorText } = useCloudText();
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );

	const check = async () => {
		setBusy( true );
		setError( '' );
		try {
			await onChanged( await checkAvailability() );
		} catch ( failure ) {
			setError( errorText( failure ) );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Alert
			severity="info"
			sx={ { mb: 2 } }
			data-testid="qlc-cloud-availability"
		>
			<AlertTitle>{ t( 'cloud.availability.title' ) }</AlertTitle>
			{ t( 'cloud.availability.text' ) }
			<Box sx={ { mt: 1.5 } }>
				<Button
					variant="contained"
					size="small"
					onClick={ check }
					disabled={ busy }
					data-testid="qlc-cloud-availability-check"
				>
					{ t( 'cloud.availability.check' ) }
				</Button>
			</Box>
			{ error && (
				<Box role="alert" sx={ { mt: 1, color: 'error.main' } }>
					{ error }
				</Box>
			) }
		</Alert>
	);
}
