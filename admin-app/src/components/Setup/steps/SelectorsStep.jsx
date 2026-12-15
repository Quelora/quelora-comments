/**
 * Setup step 3, Selectors: where the comment bar goes. Ported from quelora-dashboard
 * (src/components/Setup/steps/Step4Selectors.jsx): the two mode cards and the selector fields are kept.
 *
 * Port changes (setupWizard.js): the modes are the anchors the plugin prints (deterministic placement, decision D17,
 * recommended and the default) and the theme's CSS selectors, pre-filled with the original's WordPress preset; the
 * other CMS presets and the advanced accordion of the automatic mode are gone, as the plugin has no discovery.
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import {
	Box,
	Button,
	FormControl,
	FormControlLabel,
	InputLabel,
	MenuItem,
	Paper,
	Radio,
	RadioGroup,
	Select,
	Typography,
} from '@mui/material';
import CustomTextField from '../../Common/CustomTextField';
import { MODES, WORDPRESS_PRESET } from '../setupWizard';

/**
 * The selector fields (the original's `SelectorFields`).
 *
 * @param {Object}                    props
 * @param {Object}                    props.formData The wizard's form.
 * @param {Object<string, string>}    props.errors   Problems by field.
 * @param {(updates: Object) => void} props.onChange Changes fields.
 * @return {Element} The fields.
 */
function SelectorFields( { formData, errors, onChange } ) {
	const { t } = useTranslation();
	return (
		<Box sx={ { display: 'flex', flexDirection: 'column', gap: 2 } }>
			<CustomTextField
				label={ t( 'setup.selectors.selector_label' ) }
				fullWidth
				value={ formData.entitySelector }
				onChange={ ( e ) =>
					onChange( { entitySelector: e.target.value } )
				}
				error={ !! errors.entitySelector }
				helperText={
					errors.entitySelector ||
					t( 'setup.selectors.selector_help' )
				}
				inputProps={ {
					maxLength: 100,
					'data-testid': 'qlc-setup-selector',
				} }
			/>
			<CustomTextField
				label={ t( 'setup.selectors.id_attribute_label' ) }
				fullWidth
				value={ formData.entityIdAttribute }
				onChange={ ( e ) =>
					onChange( { entityIdAttribute: e.target.value } )
				}
				error={ !! errors.entityIdAttribute }
				helperText={
					errors.entityIdAttribute ||
					t( 'setup.selectors.id_attribute_help' )
				}
				inputProps={ {
					maxLength: 100,
					'data-testid': 'qlc-setup-id-attribute',
				} }
			/>
			<FormControl fullWidth size="small">
				<InputLabel id="qlc-setup-position-label">
					{ t( 'setup.selectors.position_label' ) }
				</InputLabel>
				<Select
					value={ formData.interactionPosition }
					labelId="qlc-setup-position-label"
					label={ t( 'setup.selectors.position_label' ) }
					onChange={ ( e ) =>
						onChange( { interactionPosition: e.target.value } )
					}
				>
					<MenuItem value="before">
						{ t( 'setup.selectors.position_before' ) }
					</MenuItem>
					<MenuItem value="after">
						{ t( 'setup.selectors.position_after' ) }
					</MenuItem>
					<MenuItem value="inside">
						{ t( 'setup.selectors.position_inside' ) }
					</MenuItem>
				</Select>
			</FormControl>
			<CustomTextField
				label={ t( 'setup.selectors.relative_to_label' ) }
				fullWidth
				value={ formData.interactionRelativeTo }
				onChange={ ( e ) =>
					onChange( { interactionRelativeTo: e.target.value } )
				}
				error={ !! errors.interactionRelativeTo }
				helperText={
					errors.interactionRelativeTo ||
					t( 'setup.selectors.relative_to_help' )
				}
				inputProps={ {
					maxLength: 100,
					'data-testid': 'qlc-setup-relative-to',
				} }
			/>
			<Box>
				<Button
					size="small"
					onClick={ () => onChange( { ...WORDPRESS_PRESET } ) }
					data-testid="qlc-setup-preset"
				>
					{ t( 'admin.setup.wordpress_preset' ) }
				</Button>
			</Box>
		</Box>
	);
}

/**
 * @param {Object}                    props
 * @param {Object}                    props.formData The wizard's form.
 * @param {Object<string, string>}    props.errors   Problems by field.
 * @param {(updates: Object) => void} props.onChange Changes fields.
 * @return {Element} The step.
 */
export default function SelectorsStep( { formData, errors, onChange } ) {
	const { t } = useTranslation();

	const modeCardSx = ( active ) => ( {
		p: 2,
		mb: 1.5,
		cursor: 'pointer',
		borderColor: active ? 'primary.main' : 'divider',
		borderWidth: active ? 2 : 1,
		transition: 'border-color 0.15s',
	} );

	const card = ( mode, title, description, children ) => (
		<Paper
			variant="outlined"
			sx={ modeCardSx( formData.selectorMode === mode ) }
			onClick={ () => onChange( { selectorMode: mode } ) }
			data-testid={ `qlc-setup-mode-${ mode }` }
		>
			<FormControlLabel
				value={ mode }
				control={ <Radio size="small" /> }
				label={
					<Box>
						<Typography variant="body2" fontWeight={ 600 }>
							{ title }
						</Typography>
						<Typography variant="caption" color="text.secondary">
							{ description }
						</Typography>
					</Box>
				}
				sx={ {
					m: 0,
					width: '100%',
					alignItems: 'flex-start',
					pt: 0.5,
				} }
			/>
			{ formData.selectorMode === mode && children }
		</Paper>
	);

	return (
		<Box>
			<Typography variant="h5" fontWeight={ 700 } gutterBottom>
				{ t( 'setup.selectors.title' ) }
			</Typography>
			<Typography variant="body2" color="text.secondary" mb={ 3 }>
				{ t( 'setup.selectors.subtitle' ) }
			</Typography>

			<RadioGroup
				value={ formData.selectorMode }
				onChange={ ( e ) =>
					onChange( { selectorMode: e.target.value } )
				}
			>
				{ card(
					MODES.anchors,
					t( 'admin.setup.mode_anchors' ),
					t( 'admin.setup.mode_anchors_desc' )
				) }
				{ card(
					MODES.selectors,
					t( 'setup.selectors.mode_deterministic' ),
					t( 'setup.selectors.mode_deterministic_desc' ),
					<Box
						sx={ { mt: 2, pl: 4 } }
						onClick={ ( e ) => e.stopPropagation() }
					>
						<SelectorFields
							formData={ formData }
							errors={ errors }
							onChange={ onChange }
						/>
					</Box>
				) }
			</RadioGroup>
		</Box>
	);
}
