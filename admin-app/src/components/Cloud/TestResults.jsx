/**
 * Test connection (specs/cloud-mode.md §4.4): its steps (whoami with the site key, the integration config, CORS for
 * the site's origin, the token signature), each passed, failed or skipped with the reason.
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import {
	Alert,
	List,
	ListItem,
	ListItemIcon,
	ListItemText,
} from '@mui/material';
import {
	CheckCircle as PassIcon,
	Error as FailIcon,
	RadioButtonUnchecked as SkipIcon,
} from '@mui/icons-material';
import { testOutcome } from './cloud';

const ICONS = {
	pass: [ PassIcon, 'success.main' ],
	fail: [ FailIcon, 'error.main' ],
	skip: [ SkipIcon, 'text.disabled' ],
};

/**
 * @param {Object} props
 * @param {Object} props.result `{success, complete, steps}` of `POST /cloud/test` (or the recorded last test).
 * @return {Element} The results.
 */
export default function TestResults( { result } ) {
	const { t, i18n } = useTranslation();
	const steps = Array.isArray( result?.steps ) ? result.steps : [];
	const outcome = testOutcome( result );
	const severity = {
		complete: 'success',
		success: 'success',
		cors_at_switch: 'info',
	};
	return (
		<>
			<Alert
				severity={ severity[ outcome ] || 'error' }
				data-testid="qlc-cloud-test-result"
				data-success={ result?.success ? 'true' : 'false' }
				sx={ { mt: 1 } }
			>
				{ t( `cloud.test.${ outcome }` ) }
			</Alert>
			<List dense disablePadding>
				{ steps.map( ( step ) => {
					const [ Icon, color ] = ICONS[ step.status ] || ICONS.skip;
					const reasonKey = `cloud.test.reason.${ step.code }`;
					return (
						<ListItem
							key={ step.id }
							disableGutters
							data-testid={ `qlc-cloud-test-${ step.id }` }
							data-status={ step.status }
						>
							<ListItemIcon sx={ { minWidth: 32 } }>
								<Icon
									fontSize="small"
									sx={ { color } }
									titleAccess={ t(
										`cloud.check_state.${ step.status }`
									) }
								/>
							</ListItemIcon>
							<ListItemText
								primary={ t( `cloud.test.step.${ step.id }` ) }
								secondary={
									i18n.exists( reasonKey )
										? t( reasonKey )
										: step.code
								}
							/>
						</ListItem>
					);
				} ) }
			</List>
		</>
	);
}
