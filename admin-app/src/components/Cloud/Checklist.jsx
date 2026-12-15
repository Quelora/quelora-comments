/**
 * The pre-flight checklist of the switch to Quelora Cloud (specs/cloud-mode.md §6.5): each check with its state, the
 * reason of a check that blocks, and a box to acknowledge each warning (decision D98's `privacy_unavailable` on a
 * development site, `export_outdated`). The server checks everything again when the switch is asked for.
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import {
	Box,
	Checkbox,
	FormControlLabel,
	List,
	ListItem,
	ListItemIcon,
	ListItemText,
} from '@mui/material';
import {
	CheckCircle as PassIcon,
	Error as FailIcon,
	RadioButtonUnchecked as SkipIcon,
	Warning as WarnIcon,
} from '@mui/icons-material';
import useCloudText from './useCloudText';

/** Icon and colour of each state. */
const STATES = {
	pass: [ PassIcon, 'success.main' ],
	fail: [ FailIcon, 'error.main' ],
	warn: [ WarnIcon, 'warning.main' ],
	skip: [ SkipIcon, 'text.disabled' ],
};

/**
 * @param {Object}                              props
 * @param {Array<Object>}                       props.checks          `{id, status, code}` of each check.
 * @param {Array<string>}                       [props.acknowledged]  The warnings acknowledged.
 * @param {(code: string, on: boolean) => void} [props.onAcknowledge] Acknowledges a warning or takes it back.
 * @param {boolean}                             [props.disabled]      Whether the boxes are locked.
 * @param {string}                              props.testId          The list's test id.
 * @return {Element} The checklist.
 */
export default function Checklist( {
	checks,
	acknowledged = [],
	onAcknowledge,
	disabled = false,
	testId,
} ) {
	const { t } = useTranslation();
	const { codeText } = useCloudText();

	return (
		<List dense disablePadding data-testid={ testId }>
			{ checks.map( ( check ) => {
				const [ Icon, color ] = STATES[ check.status ] || STATES.skip;
				let detail = null;
				if ( check.status === 'fail' || check.status === 'warn' ) {
					detail = codeText( check.code );
				} else if ( check.status === 'skip' ) {
					detail = t( 'cloud.check_skipped' );
				} else if ( check.code ) {
					detail = codeText( check.code );
				}
				return (
					<ListItem
						key={ check.id }
						disableGutters
						alignItems="flex-start"
						data-testid={ `qlc-cloud-check-${ check.id }` }
						data-status={ check.status }
					>
						<ListItemIcon sx={ { minWidth: 32, mt: 0.5 } }>
							<Icon
								fontSize="small"
								sx={ { color } }
								titleAccess={ t(
									`cloud.check_state.${ check.status }`
								) }
							/>
						</ListItemIcon>
						<ListItemText
							primary={ t( `cloud.check.${ check.id }` ) }
							secondary={
								detail || check.status === 'warn' ? (
									<Box
										component="span"
										sx={ { display: 'block' } }
									>
										{ detail }
										{ check.status === 'warn' &&
											onAcknowledge && (
												<FormControlLabel
													sx={ {
														display: 'flex',
														mt: 0.5,
														ml: 0,
														gap: 0.5,
													} }
													control={
														<Checkbox
															size="small"
															checked={ acknowledged.includes(
																check.code
															) }
															disabled={
																disabled
															}
															onChange={ (
																event
															) =>
																onAcknowledge(
																	check.code,
																	event.target
																		.checked
																)
															}
															slotProps={ {
																input: {
																	'data-testid': `qlc-cloud-ack-${ check.code }`,
																},
															} }
														/>
													}
													label={ t(
														'cloud.acknowledge'
													) }
												/>
											) }
									</Box>
								) : null
							}
							slotProps={ { secondary: { component: 'div' } } }
						/>
					</ListItem>
				);
			} ) }
		</List>
	);
}
