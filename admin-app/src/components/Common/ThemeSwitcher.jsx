/**
 * The dashboard's light/dark switch: a sun or a moon on the thumb. Ported from quelora-dashboard
 * (src/components/Common/ThemeSwitcher.jsx); the mode it switches is kept per WordPress user on the app's root element
 * (platform/theme/useThemeMode.js, decision D57).
 *
 * Port changes:
 * - An optional `inputProps` reaches the switch's input, for an accessible label and a test id.
 * - It takes the shape of WordPress's toggle (decision D79): a thin bordered track, the accent when on, a small flat
 *   thumb, still with the sun and the moon.
 *
 * SPDX-License-Identifier: MIT
 */
import Switch from '@mui/material/Switch';
import { styled } from '@mui/material/styles';

/**
 * An icon for the thumb, as a CSS background.
 *
 * @param {string} color The icon's color.
 * @param {string} path  The icon's SVG path (20 × 20).
 * @return {string} The `url()`.
 */
const thumbIcon = ( color, path ) =>
	`url('data:image/svg+xml;utf8,<svg xmlns="http://www.w3.org/2000/svg" height="20" width="20" viewBox="0 0 20 20"><path fill="${ encodeURIComponent(
		color
	) }" d="${ path }"/></svg>')`;

const MOON =
	'M4.2 2.5l-.7 1.8-1.8.7 1.8.7.7 1.8.6-1.8L6.7 5l-1.9-.7-.6-1.8zm15 8.3a6.7 6.7 0 11-6.6-6.6 5.8 5.8 0 006.6 6.6z';
const SUN =
	'M9.305 1.667V3.75h1.389V1.667h-1.39zm-4.707 1.95l-.982.982L5.09 6.072l.982-.982-1.473-1.473zm10.802 0L13.927 5.09l.982.982 1.473-1.473-.982-.982zM10 5.139a4.872 4.872 0 00-4.862 4.86A4.872 4.872 0 0010 14.862 4.872 4.872 0 0014.862 10 4.872 4.872 0 0010 5.139zm0 1.389A3.462 3.462 0 0113.471 10a3.462 3.462 0 01-3.473 3.472A3.462 3.462 0 016.527 10 3.462 3.462 0 0110 6.528zM1.665 9.305v1.39h2.083v-1.39H1.666zm14.583 0v1.39h2.084v-1.39h-2.084zM5.09 13.928L3.616 15.4l.982.982 1.473-1.473-.982-.982zm9.82 0l-.982.982 1.473 1.473.982-.982-1.473-1.473zM9.305 16.25v2.083h1.389V16.25h-1.39z';

const IconSwitch = styled( Switch )( ( { theme } ) => ( {
	width: 56,
	height: 36,
	padding: 8,
	'& .MuiSwitch-switchBase': {
		margin: 0,
		padding: 10,
		transform: 'translateX(0)',
		'&.Mui-checked': {
			transform: 'translateX(20px)',
			'& .MuiSwitch-thumb': {
				backgroundColor: '#fff',
				borderColor: '#fff',
			},
			'& .MuiSwitch-thumb:before': {
				backgroundImage: thumbIcon( theme.wp.accent, MOON ),
			},
			'& + .MuiSwitch-track': {
				opacity: 1,
				backgroundColor: theme.wp.accent,
				borderColor: theme.wp.accent,
			},
		},
	},
	'& .MuiSwitch-thumb': {
		boxSizing: 'border-box',
		backgroundColor: theme.wp.surface,
		border: `1px solid ${ theme.wp.inputBorder }`,
		width: 16,
		height: 16,
		boxShadow: 'none',
		position: 'relative',
		'&:before': {
			content: "''",
			position: 'absolute',
			inset: 0,
			backgroundRepeat: 'no-repeat',
			backgroundPosition: 'center',
			backgroundSize: '12px 12px',
			backgroundImage: thumbIcon( theme.wp.text, SUN ),
		},
	},
	'& .MuiSwitch-track': {
		boxSizing: 'border-box',
		opacity: 1,
		backgroundColor: theme.wp.inputBackground,
		border: `1px solid ${ theme.wp.inputBorder }`,
		borderRadius: 10,
	},
} ) );

const ThemeSwitcher = ( { theme, toggleTheme, inputProps } ) => {
	return (
		<IconSwitch
			checked={ theme === 'dark' }
			onChange={ toggleTheme }
			slotProps={ { input: inputProps } }
		/>
	);
};

export default ThemeSwitcher;
