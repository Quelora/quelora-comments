/**
 * Setup step 4, Done: what was saved and where to go next, with the offer to import the site's WordPress comments
 * (NativeImportCard). Replaces quelora-dashboard's integration step
 * (src/components/Setup/steps/Step5Integration.jsx: connection string, snippet and config download), which a plugin
 * that injects the widget itself does not need (specs/admin-ui-porting.md §1.2).
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import { Box, Button, Paper, Stack, Typography } from '@mui/material';
import CheckCircleIcon from '@mui/icons-material/CheckCircle';
import CommentsClosedAlert from '../../Settings/CommentsClosedAlert';
import { MODES } from '../setupWizard';
import NativeImportCard from './NativeImportCard';

/**
 * @param {Object}     props
 * @param {Object}     props.formData    The wizard's form.
 * @param {() => void} props.onDashboard Opens the dashboard.
 * @param {() => void} props.onSettings  Opens the settings.
 * @return {Element} The step.
 */
export default function DoneStep( { formData, onDashboard, onSettings } ) {
	const { t } = useTranslation();
	const anchors = formData.selectorMode === MODES.anchors;

	return (
		<Box sx={ { textAlign: 'center' } }>
			<CheckCircleIcon color="success" sx={ { fontSize: 48, mb: 1 } } />
			<Typography variant="h5" fontWeight={ 700 } gutterBottom>
				{ t( 'setup.integration.title' ) }
			</Typography>
			<Typography variant="body2" color="text.secondary" mb={ 3 }>
				{ t( 'admin.setup.done_subtitle' ) }
			</Typography>

			<CommentsClosedAlert />

			<Paper variant="outlined" sx={ { p: 2, textAlign: 'start' } }>
				<Stack spacing={ 1.5 }>
					<Box>
						<Typography variant="subtitle2" fontWeight={ 600 }>
							{ t( 'setup.basics.site_name' ) }
						</Typography>
						<Typography
							variant="body2"
							color="text.secondary"
							data-testid="qlc-setup-summary-name"
						>
							{ formData.siteName }
						</Typography>
					</Box>
					<Box>
						<Typography variant="subtitle2" fontWeight={ 600 }>
							{ t( 'setup.wizard_steps.step3' ) }
						</Typography>
						<Typography
							variant="body2"
							color="text.secondary"
							data-testid="qlc-setup-summary-placement"
						>
							{ anchors
								? t( 'admin.setup.mode_anchors' )
								: `${ t( 'setup.selectors.mode_deterministic' ) }: ${
										formData.entitySelector
									}` }
						</Typography>
					</Box>
				</Stack>
			</Paper>

			<NativeImportCard />

			<Box
				sx={ {
					mt: 4,
					display: 'flex',
					gap: 2,
					justifyContent: 'center',
					flexWrap: 'wrap',
				} }
			>
				<Button
					variant="outlined"
					onClick={ onSettings }
					data-testid="qlc-setup-settings"
				>
					{ t( 'admin.setup.open_settings' ) }
				</Button>
				<Button
					variant="contained"
					onClick={ onDashboard }
					data-testid="qlc-setup-dashboard"
				>
					{ t( 'setup.integration.go_dashboard' ) }
				</Button>
			</Box>
		</Box>
	);
}
