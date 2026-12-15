/**
 * The parameters of a job with a `configSchema` (specs/admin-ui-porting.md T18; specs/admin-api.md J1, J3): number
 * fields grouped by section. Ported from quelora-dashboard (the edit dialog of src/pages/JobsPage.jsx).
 *
 * Port changes: no cron editor (decision D50, J3 refuses a schedule) and no switch, which the table holds; a job
 * without parameters never opens it.
 *
 * SPDX-License-Identifier: MIT
 */
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Box,
	Button,
	CircularProgress,
	Dialog,
	DialogActions,
	DialogContent,
	DialogTitle,
	Divider,
	Stack,
	TextField,
	Typography,
} from '@mui/material';
import { getParamValue, schemaSections, setParamValue } from './jobList';

/**
 * @param {Object}                   props
 * @param {Object}                   props.job     The job (J1), with its `configSchema` and `params`.
 * @param {boolean}                  props.saving  Whether the parameters are being saved.
 * @param {(params: Object) => void} props.onSave  Called with the edited parameters.
 * @param {() => void}               props.onClose Called to close without saving.
 * @return {Element} The dialog.
 */
export default function JobParamsDialog( { job, saving, onSave, onClose } ) {
	const { t } = useTranslation();
	const [ params, setParams ] = useState( job.params || {} );

	return (
		<Dialog open onClose={ onClose } maxWidth="sm" fullWidth>
			<DialogTitle>
				{ t( 'jobs.edit_dialog.title' ) } — { job.key }
			</DialogTitle>
			<DialogContent>
				{ schemaSections( job.configSchema ).map(
					( [ section, fields ] ) => (
						<Box key={ section } sx={ { mt: 2 } }>
							<Divider sx={ { mb: 1.5 } } />
							<Typography
								variant="subtitle2"
								color="text.secondary"
								gutterBottom
							>
								{ t(
									`jobs.edit_dialog.section_${ section }`,
									section
								) }
							</Typography>
							<Stack spacing={ 1.5 }>
								{ fields.map( ( field ) => (
									<TextField
										key={ field.key }
										label={ t( field.labelKey, field.key ) }
										helperText={ t( field.descKey, '' ) }
										type="number"
										size="small"
										value={
											getParamValue(
												params,
												field.key
											) ?? field.default
										}
										slotProps={ {
											htmlInput: field.validation,
										} }
										onChange={ ( event ) => {
											const value = parseFloat(
												event.target.value
											);
											if ( ! Number.isNaN( value ) ) {
												setParams( ( previous ) =>
													setParamValue(
														previous,
														field.key,
														value
													)
												);
											}
										} }
									/>
								) ) }
							</Stack>
						</Box>
					)
				) }
			</DialogContent>
			<DialogActions>
				<Button onClick={ onClose }>
					{ t( 'jobs.edit_dialog.cancel' ) }
				</Button>
				<Button
					variant="contained"
					onClick={ () => onSave( params ) }
					disabled={ saving }
					startIcon={
						saving ? <CircularProgress size={ 16 } /> : null
					}
				>
					{ t( 'jobs.edit_dialog.save' ) }
				</Button>
			</DialogActions>
		</Dialog>
	);
}
