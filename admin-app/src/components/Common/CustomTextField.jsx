/**
 * The dashboard's text field: a full-width outlined MUI TextField. Ported from quelora-dashboard
 * (src/components/Common/CustomTextField.jsx).
 *
 * Port changes:
 * - The misspelled `boxBoxShadow` declaration of the focused state, which never applied, is dropped.
 * - The field looks like wp-admin's (decision D79): the dashboard's translucent background, 8px radius, hover shadow
 *   and its own focus border give way to the theme's input (platform/theme/createAdminTheme.js); the filled
 *   variant takes the theme's field colors too.
 *
 * SPDX-License-Identifier: MIT
 */
import { styled } from '@mui/material/styles';
import TextField from '@mui/material/TextField';

const StyledTextField = styled( TextField )( () => ( {
	margin: '8px 0',
	width: '100%',

	'& .MuiFormHelperText-root': {
		marginLeft: 'unset',
		marginRight: 'unset',
	},
} ) );

const CustomTextField = ( {
	className,
	inputProps,
	SelectProps,
	InputProps,
	...props
} ) => {
	const inputClassName =
		props.variant === 'filled'
			? `login-input ${ className || '' }`
			: className;

	return (
		<StyledTextField
			variant="outlined"
			size="small"
			InputProps={ InputProps }
			inputProps={ inputProps }
			SelectProps={ SelectProps }
			{ ...props }
			className={ inputClassName }
		/>
	);
};

export default CustomTextField;
