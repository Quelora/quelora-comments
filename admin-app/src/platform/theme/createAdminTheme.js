/**
 * The MUI theme of the app: the WordPress admin's look (decision D79) on the screens ported from the Quelora
 * dashboard, whose layouts and components are unchanged. The accent is the user's admin color scheme
 * (./adminColor.js); typography, grays, borders, radii, control heights, tables, tabs, notices, dialogs, tooltips and
 * menus follow wp-admin and WordPress's design tokens (./wpTokens.js). Dark mode (decision D57) is the same styling
 * on dark grays, with the same accent.
 *
 * Also (specs/admin-ui-porting.md §2.6, §4.5):
 * - Popups (dialogs, menus, popovers, tooltips, pickers) render inside the app's root element, so the scoped styles
 *   reach them, and above wp-admin's admin bar (z-index 99999) but below the media modal (160000).
 * - `direction` follows the interface language.
 *
 * SPDX-License-Identifier: MIT
 */
import { createElement } from 'react';
import { alpha, createTheme } from '@mui/material/styles';
import { ROOT_ID } from '../emotion/createScopedCache';
import { accentShades, contrast, withContrast } from './adminColor';
import { chartColors } from './chartColors';
import { FONT_FAMILY, MONO_FONT_FAMILY, SIZES, TOKENS } from './wpTokens';

/**
 * Where popups are mounted: the root element.
 *
 * @return {?HTMLElement} The element.
 */
const popupContainer = () => document.getElementById( ROOT_ID );

/**
 * A white check mark for checked checkboxes, drawn for the plugin at the size of wp-admin's (WordPress's own path is
 * GPL-licensed, so it is not copied).
 */
const CHECK_MARK = `url("data:image/svg+xml;utf8,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 20 20'%3E%3Cpath d='M8.4 14.3 4.6 10.5l1.4-1.4 2.4 2.4 5.9-5.9 1.4 1.4z' fill='%23ffffff'/%3E%3C/svg%3E")`;

/**
 * The box a checkbox or a radio button draws (WordPress's 16px control), in place of MUI's icons.
 *
 * @param {string} state `unchecked`, `checked` or `indeterminate`.
 * @param {string} shape `checkbox` or `radio`.
 * @return {Element} The icon.
 */
const controlIcon = ( state, shape ) =>
	createElement( 'span', {
		className: `qlc-control qlc-control--${ shape } qlc-control--${ state }`,
		'aria-hidden': true,
	} );

/**
 * Builds the theme.
 *
 * @param {'light'|'dark'} mode      Palette mode.
 * @param {'ltr'|'rtl'}    direction Text direction.
 * @param {Object}         [scheme]  The admin color scheme's accent: `{ main, darker10, darker20 }`
 *                                   (./adminColor.js, readAdminColor()); WordPress's default without it.
 * @return {Object} The MUI theme.
 */
export function createAdminTheme( mode, direction = 'ltr', scheme ) {
	const dark = mode === 'dark';
	const wp = TOKENS[ dark ? 'dark' : 'light' ];
	const accent = scheme || accentShades( '#3858e9' );
	// The accent as text, links and outlines: as it is on white, lightened on the dark panels until it reads (AA).
	const accentText = dark
		? withContrast( accent.main, wp.surface, 4.5 )
		: accent.main;
	const accentTextHover = dark ? accentText : accent.darker20;
	const onAccent =
		contrast( accent.main, '#ffffff' ) >= 3 ? '#fff' : '#1e1e1e';
	const focusRing = `0 0 0 ${ SIZES.focusWidth }px ${ accentText }`;
	const popoverShadow = dark
		? `0 0 0 1px ${ wp.border }, 0 4px 5px rgba(0, 0, 0, 0.3), 0 12px 12px rgba(0, 0, 0, 0.3)`
		: '0 0 0 1px #cccccc, 0 2px 3px rgba(0, 0, 0, 0.05), 0 4px 5px rgba(0, 0, 0, 0.04), 0 12px 12px rgba(0, 0, 0, 0.03), 0 16px 16px rgba(0, 0, 0, 0.02)';
	const modalShadow =
		'0 5px 15px rgba(0, 0, 0, 0.08), 0 15px 27px rgba(0, 0, 0, 0.07), 0 30px 36px rgba(0, 0, 0, 0.04), 0 50px 43px rgba(0, 0, 0, 0.02)';
	const px = ( value ) => `${ value }px`;

	/**
	 * A button color's shades: the accent for primary, the semantic colors otherwise.
	 *
	 * @param {string} color The button's `color` prop.
	 * @return {?Object} `{ main, hover, active, text, textHover, contrastText }`, or null for `inherit`.
	 */
	const buttonColor = ( color ) => {
		if ( color === 'inherit' ) {
			return null;
		}
		if ( ! color || color === 'primary' ) {
			return {
				main: accent.main,
				hover: accent.darker10,
				active: accent.darker20,
				text: accentText,
				textHover: accentTextHover,
				contrastText: onAccent,
			};
		}
		const main = wp[ color ] || wp.textSecondary;
		return {
			main,
			hover: main,
			active: main,
			text: main,
			textHover: main,
			contrastText: contrast( main, '#ffffff' ) >= 3 ? '#fff' : '#1e1e1e',
		};
	};

	return createTheme( {
		direction,
		palette: {
			mode,
			primary: {
				main: accentText,
				dark: dark ? accentText : accent.darker10,
				light: alpha( accentText, 0.7 ),
				contrastText:
					contrast( accentText, '#ffffff' ) >= 3 ? '#fff' : '#1e1e1e',
			},
			secondary: {
				main: wp.textSecondary,
				contrastText: dark ? '#1e1e1e' : '#fff',
			},
			error: { main: wp.error },
			warning: { main: wp.warning },
			success: { main: wp.success },
			info: { main: wp.info },
			text: {
				primary: wp.text,
				secondary: wp.textSecondary,
				disabled: wp.textDisabled,
			},
			background: { default: wp.page, paper: wp.surface },
			divider: wp.divider,
			action: {
				active: wp.text,
				hover: dark
					? 'rgba(255, 255, 255, 0.06)'
					: 'rgba(0, 0, 0, 0.04)',
				selected: alpha( accentText, 0.08 ),
				focus: alpha( accentText, 0.12 ),
				disabled: wp.textDisabled,
				disabledBackground: wp.disabledBackground,
			},
		},
		shape: { borderRadius: SIZES.radiusControl },
		shadows: Array( 25 ).fill( 'none' ),
		typography: {
			fontFamily: FONT_FAMILY,
			// MUI's rem scale stays (icons are sized in rem); every variant below is in pixels, as wp-admin's.
			fontSize: 14,
			htmlFontSize: 16,
			fontWeightMedium: 500,
			h1: { fontSize: px( 23 ), fontWeight: 400, lineHeight: 1.3 },
			h2: { fontSize: px( 20 ), fontWeight: 600, lineHeight: 1.3 },
			h3: { fontSize: px( 17 ), fontWeight: 600, lineHeight: 1.3 },
			// The screens' titles: wp-admin's page heading (`.wrap h1`).
			h4: { fontSize: px( 23 ), fontWeight: 400, lineHeight: 1.3 },
			// Dialog and step headings: WordPress's modal heading.
			h5: { fontSize: px( 20 ), fontWeight: 600, lineHeight: 1.3 },
			// Section headings: `$font-size-l`.
			h6: { fontSize: px( 15 ), fontWeight: 600, lineHeight: 1.4 },
			// Panel headings, as a postbox's.
			subtitle1: { fontSize: px( 14 ), fontWeight: 600, lineHeight: 1.4 },
			subtitle2: { fontSize: px( 13 ), fontWeight: 600, lineHeight: 1.4 },
			body1: { fontSize: px( 13 ), lineHeight: 1.5 },
			body2: { fontSize: px( 13 ), lineHeight: 1.5 },
			caption: { fontSize: px( 12 ), lineHeight: 1.4 },
			overline: {
				fontSize: px( 11 ),
				fontWeight: 500,
				lineHeight: 1.4,
				letterSpacing: 0,
			},
			button: {
				fontSize: px( 13 ),
				fontWeight: 500,
				lineHeight: 1.2,
				textTransform: 'none',
				letterSpacing: 0,
			},
		},
		zIndex: {
			appBar: 100000,
			drawer: 100000,
			modal: 100100,
			snackbar: 100200,
			tooltip: 100300,
		},
		// The admin color and the values the charts and the scoped CSS read (styles/variables.css).
		wp: {
			...wp,
			accent: accent.main,
			accentDarker10: accent.darker10,
			accentDarker20: accent.darker20,
			accentText,
			chart: chartColors( accentText, wp.surface ),
			popoverShadow,
		},
		components: {
			MuiModal: { defaultProps: { container: popupContainer } },
			MuiPopover: {
				defaultProps: { container: popupContainer },
				styleOverrides: {
					paper: {
						borderRadius: SIZES.radiusPopover,
						border: 0,
						boxShadow: popoverShadow,
					},
				},
			},
			MuiPopper: { defaultProps: { container: popupContainer } },
			MuiScopedCssBaseline: {
				styleOverrides: {
					// wp-admin's base text: 13px, its line height and color. The page background shows through
					// (the root element carries the dark one, styles/overrides.css).
					root: {
						fontSize: px( SIZES.fontSize ),
						lineHeight: 1.4,
						color: wp.text,
						backgroundColor: 'transparent',
						'& code, & kbd, & pre': {
							fontFamily: MONO_FONT_FAMILY,
						},
					},
				},
			},
			// WordPress's controls have no ripple; keyboard focus shows a ring in the accent instead.
			MuiButtonBase: { defaultProps: { disableRipple: true } },
			MuiButton: {
				defaultProps: { disableElevation: true },
				styleOverrides: {
					root: ( { ownerState } ) => {
						const c = buttonColor( ownerState.color );
						const size = {
							small: {
								minHeight: SIZES.controlHeightCompact,
								padding: '0 12px',
							},
							medium: {
								minHeight: SIZES.controlHeight,
								padding: '0 16px',
							},
							large: {
								minHeight: 48,
								padding: '0 36px',
								fontSize: px( 14 ),
							},
						}[ ownerState.size || 'medium' ];
						const base = {
							...size,
							borderRadius: SIZES.radiusControl,
							boxShadow: 'none',
							whiteSpace: 'nowrap',
							transition: 'none',
							'&:hover, &:active': { boxShadow: 'none' },
							'&.Mui-disabled': {
								color: wp.textDisabled,
								boxShadow: 'none',
							},
						};
						if ( ! c ) {
							return base;
						}
						if ( ownerState.variant === 'contained' ) {
							return {
								...base,
								backgroundColor: c.main,
								color: c.contrastText,
								border: `1px solid ${ c.main }`,
								'&:hover': {
									backgroundColor: c.hover,
									borderColor: c.hover,
									boxShadow: 'none',
								},
								'&:active': {
									backgroundColor: c.active,
									borderColor: c.active,
								},
								'&.Mui-focusVisible': {
									boxShadow: `0 0 0 ${ SIZES.focusWidth }px ${ c.main }, inset 0 0 0 1px ${ wp.surface }`,
								},
								'&.Mui-disabled': {
									color: wp.textDisabled,
									backgroundColor: wp.disabledBackground,
									borderColor: wp.disabledBackground,
								},
							};
						}
						const outlined = ownerState.variant === 'outlined';
						return {
							...base,
							color: c.text,
							backgroundColor: 'transparent',
							border: outlined
								? `1px solid ${ c.text }`
								: '1px solid transparent',
							'&:hover': {
								backgroundColor: alpha( c.text, 0.04 ),
								color: c.textHover,
								borderColor: outlined
									? c.textHover
									: 'transparent',
							},
							'&:active': {
								backgroundColor: alpha( c.text, 0.08 ),
							},
							'&.Mui-focusVisible': {
								boxShadow: `0 0 0 ${ SIZES.focusWidth }px ${ c.text }`,
							},
							'&.Mui-disabled': {
								color: wp.textDisabled,
								borderColor: outlined
									? wp.disabledBorder
									: 'transparent',
							},
						};
					},
					startIcon: { marginInlineEnd: 6 },
					endIcon: { marginInlineStart: 6 },
				},
			},
			MuiButtonGroup: {
				defaultProps: { disableElevation: true },
				styleOverrides: {
					root: { borderRadius: SIZES.radiusControl },
					grouped: {
						minWidth: 0,
						'&.Mui-focusVisible': { zIndex: 1 },
					},
				},
			},
			MuiIconButton: {
				styleOverrides: {
					root: ( { ownerState } ) => ( {
						borderRadius: SIZES.radiusControl,
						padding: ownerState.size === 'small' ? 6 : 8,
						...( ownerState.color === 'default' ||
						! ownerState.color
							? { color: wp.text }
							: {} ),
						'&:hover': {
							backgroundColor: 'transparent',
							color: accentText,
						},
						'&.Mui-focusVisible': { boxShadow: focusRing },
						'&.Mui-disabled': { color: wp.textDisabled },
					} ),
				},
			},
			MuiLink: {
				defaultProps: { underline: 'always' },
				styleOverrides: {
					root: {
						color: accentText,
						textDecorationColor: 'currentColor',
						'&:hover': { color: accentTextHover },
						'&.Mui-focusVisible, &:focus-visible': {
							boxShadow: focusRing,
							borderRadius: SIZES.radiusControl,
							outline: '2px solid transparent',
						},
					},
				},
			},
			MuiPaper: {
				defaultProps: { elevation: 0 },
				styleOverrides: {
					// A panel: wp-admin's postbox and card (white, a 1px gray border, no shadow).
					root: {
						backgroundImage: 'none',
						boxShadow: 'none',
						border: `1px solid ${ wp.border }`,
					},
					rounded: { borderRadius: SIZES.radiusCard },
				},
			},
			MuiCard: {
				styleOverrides: {
					root: {
						borderRadius: SIZES.radiusCard,
						border: `1px solid ${ wp.border }`,
					},
				},
			},
			MuiCardContent: {
				styleOverrides: {
					root: {
						padding: 16,
						'&:last-child': { paddingBottom: 16 },
					},
				},
			},
			MuiDivider: {
				styleOverrides: { root: { borderColor: wp.divider } },
			},
			// Inputs, selects and text areas: forms.css (1px gray border, 2px radius, 40px, compact 32px, a focus
			// ring in the accent). MUI's outlined label and its notch stay; the floating label is MUI's structure.
			MuiInputBase: {
				styleOverrides: {
					root: {
						fontSize: px( SIZES.fontSizeInput ),
						lineHeight: '20px',
						color: wp.text,
					},
					input: {
						'&::placeholder': {
							color: wp.textSecondary,
							opacity: 1,
						},
					},
				},
			},
			MuiOutlinedInput: {
				styleOverrides: {
					root: ( { ownerState } ) => {
						const small = ownerState.size === 'small';
						return {
							backgroundColor: wp.inputBackground,
							borderRadius: SIZES.radiusControl,
							...( ownerState.multiline
								? { padding: small ? '6px 14px' : '10px 14px' }
								: {} ),
							'& .MuiOutlinedInput-notchedOutline': {
								borderColor: wp.inputBorder,
								borderWidth: 1,
							},
							// A select's value box takes the field's height too.
							'& .MuiSelect-select.MuiInputBase-input': {
								minHeight: 20,
								paddingTop: small ? 6 : 10,
								paddingBottom: small ? 6 : 10,
							},
							'&:hover .MuiOutlinedInput-notchedOutline': {
								borderColor: wp.inputBorder,
							},
							'&.Mui-focused .MuiOutlinedInput-notchedOutline': {
								borderColor: accentText,
								borderWidth: 2,
							},
							'&.Mui-error .MuiOutlinedInput-notchedOutline': {
								borderColor: wp.error,
							},
							'&.Mui-disabled': {
								backgroundColor: wp.inputDisabledBackground,
								'& .MuiOutlinedInput-notchedOutline': {
									borderColor: wp.inputDisabledBorder,
								},
							},
						};
					},
					input: ( { ownerState } ) =>
						ownerState.multiline
							? { lineHeight: '20px' }
							: {
									height: 20,
									paddingTop:
										ownerState.size === 'small' ? 6 : 10,
									paddingBottom:
										ownerState.size === 'small' ? 6 : 10,
								},
				},
			},
			MuiInputLabel: {
				styleOverrides: {
					root: ( { ownerState } ) => ( {
						fontSize: px( SIZES.fontSizeInput ),
						lineHeight: '20px',
						color: wp.textSecondary,
						'&.Mui-focused': { color: accentText },
						'&.Mui-error': { color: wp.error },
						...( ownerState.variant === 'outlined' &&
						! ownerState.shrink
							? {
									transform: `translate(14px, ${
										ownerState.size === 'small' ? 6 : 10
									}px) scale(1)`,
								}
							: {} ),
					} ),
				},
			},
			MuiFormLabel: {
				styleOverrides: {
					root: {
						fontSize: px( SIZES.fontSize ),
						color: wp.text,
						'&.Mui-focused': { color: wp.text },
					},
				},
			},
			MuiFormHelperText: {
				styleOverrides: {
					root: {
						fontSize: px( SIZES.fontSizeSmall ),
						lineHeight: 1.4,
						marginTop: 4,
						color: wp.textSecondary,
					},
				},
			},
			MuiFormControlLabel: {
				styleOverrides: {
					label: { fontSize: px( SIZES.fontSize ) },
				},
			},
			MuiInputAdornment: {
				styleOverrides: { root: { color: wp.textSecondary } },
			},
			MuiSelect: {
				styleOverrides: { icon: { color: wp.text } },
			},
			MuiAutocomplete: {
				styleOverrides: {
					paper: {
						borderRadius: SIZES.radiusPopover,
						border: 0,
						boxShadow: popoverShadow,
					},
					// 40px like the other fields (MUI pads the root 9px plus 7.5px on the input).
					inputRoot: {
						'&.MuiOutlinedInput-root': { padding: '0 6px 0 0' },
						'&.MuiOutlinedInput-root .MuiAutocomplete-input': {
							padding: '10px 4px 10px 10px',
						},
					},
					listbox: { padding: 8 },
					option: {
						fontSize: px( SIZES.fontSize ),
						minHeight: 36,
						borderRadius: SIZES.radiusControl,
					},
				},
			},
			// Checkboxes and radio buttons: WordPress's 16px controls (forms.css), checked in the accent.
			MuiCheckbox: {
				defaultProps: {
					icon: controlIcon( 'unchecked', 'checkbox' ),
					checkedIcon: controlIcon( 'checked', 'checkbox' ),
					indeterminateIcon: controlIcon(
						'indeterminate',
						'checkbox'
					),
				},
				styleOverrides: {
					root: {
						padding: 9,
						'&:hover': { backgroundColor: 'transparent' },
						'& .qlc-control': {
							boxSizing: 'border-box',
							display: 'block',
							width: 16,
							height: 16,
							border: `1px solid ${ dark ? wp.inputBorder : wp.text }`,
							borderRadius: SIZES.radiusControl,
							backgroundColor: wp.inputBackground,
							backgroundRepeat: 'no-repeat',
							backgroundPosition: 'center',
						},
						'& .qlc-control--checked': {
							backgroundColor: accent.main,
							borderColor: accent.main,
							backgroundImage: CHECK_MARK,
							backgroundSize: '21px 21px',
						},
						'& .qlc-control--indeterminate': {
							backgroundColor: accent.main,
							borderColor: accent.main,
							backgroundImage: `linear-gradient(${ onAccent }, ${ onAccent })`,
							backgroundSize: '8px 2px',
						},
						'&.Mui-focusVisible .qlc-control': {
							boxShadow: `0 0 0 2px ${ wp.surface }, 0 0 0 4px ${ accentText }`,
						},
						'&.Mui-disabled .qlc-control': {
							backgroundColor: wp.inputDisabledBackground,
							borderColor: wp.inputDisabledBorder,
						},
						'&.Mui-disabled .qlc-control--checked': {
							backgroundColor: wp.inputDisabledBorder,
						},
					},
				},
			},
			MuiRadio: {
				defaultProps: {
					icon: controlIcon( 'unchecked', 'radio' ),
					checkedIcon: controlIcon( 'checked', 'radio' ),
				},
				styleOverrides: {
					root: {
						padding: 9,
						'&:hover': { backgroundColor: 'transparent' },
						'& .qlc-control': {
							boxSizing: 'border-box',
							display: 'flex',
							alignItems: 'center',
							justifyContent: 'center',
							width: 16,
							height: 16,
							border: `1px solid ${ dark ? wp.inputBorder : wp.text }`,
							borderRadius: '50%',
							backgroundColor: wp.inputBackground,
						},
						'& .qlc-control--checked': {
							backgroundColor: accent.main,
							borderColor: accent.main,
							'&::before': {
								content: '""',
								width: 8,
								height: 8,
								borderRadius: '50%',
								backgroundColor: onAccent,
							},
						},
						'&.Mui-focusVisible .qlc-control': {
							boxShadow: `0 0 0 2px ${ wp.surface }, 0 0 0 4px ${ accentText }`,
						},
						'&.Mui-disabled .qlc-control': {
							backgroundColor: wp.inputDisabledBackground,
							borderColor: wp.inputDisabledBorder,
						},
					},
				},
			},
			// Switches: WordPress's toggle (32 × 16 track, 12px thumb; the accent when on).
			MuiSwitch: {
				styleOverrides: {
					root: {
						width: 48,
						height: 32,
						padding: 8,
						'& .MuiSwitch-switchBase': {
							padding: 10,
							'&:hover': { backgroundColor: 'transparent' },
							'&.Mui-checked': {
								transform: 'translateX(16px)',
								'& .MuiSwitch-thumb': {
									backgroundColor: '#fff',
								},
								'& + .MuiSwitch-track': {
									opacity: 1,
									backgroundColor: accent.main,
									borderColor: accent.main,
								},
							},
							'&.Mui-focusVisible + .MuiSwitch-track': {
								boxShadow: `0 0 0 ${ SIZES.focusWidth }px ${ wp.surface }, 0 0 0 ${
									SIZES.focusWidth * 2
								}px ${ accentText }`,
							},
							'&.Mui-disabled + .MuiSwitch-track': {
								opacity: 0.5,
							},
							'&.Mui-disabled .MuiSwitch-thumb': {
								opacity: 0.5,
							},
						},
						'& .MuiSwitch-thumb': {
							width: 12,
							height: 12,
							boxShadow: 'none',
							backgroundColor: wp.text,
						},
						'& .MuiSwitch-track': {
							boxSizing: 'border-box',
							borderRadius: 8,
							border: `1px solid ${ wp.inputBorder }`,
							backgroundColor: wp.inputBackground,
							opacity: 1,
						},
						'&.MuiSwitch-sizeSmall': {
							width: 48,
							height: 32,
							padding: 8,
							'& .MuiSwitch-switchBase': { padding: 10 },
							'& .MuiSwitch-switchBase.Mui-checked': {
								transform: 'translateX(16px)',
							},
							'& .MuiSwitch-thumb': { width: 12, height: 12 },
						},
					},
				},
			},
			MuiSlider: {
				styleOverrides: {
					root: { height: 4 },
					rail: { opacity: 1, backgroundColor: wp.divider },
					track: { border: 0 },
					thumb: {
						width: 16,
						height: 16,
						boxShadow: 'none',
						'&:hover, &.Mui-active': { boxShadow: 'none' },
						'&.Mui-focusVisible': {
							boxShadow: `0 0 0 2px ${ wp.surface }, 0 0 0 4px ${ accentText }`,
						},
						'&::before': { boxShadow: 'none' },
					},
					valueLabel: {
						fontSize: px( SIZES.fontSizeSmall ),
						borderRadius: SIZES.radiusPopover,
						backgroundColor: wp.tooltipBackground,
						color: wp.tooltipText,
					},
				},
			},
			// Toggle groups: WordPress's segmented control (the selected item dark).
			MuiToggleButtonGroup: {
				styleOverrides: {
					root: { borderRadius: SIZES.radiusControl },
				},
			},
			MuiToggleButton: {
				styleOverrides: {
					root: {
						fontSize: px( SIZES.fontSize ),
						fontWeight: 400,
						textTransform: 'none',
						color: wp.text,
						borderColor: wp.inputBorder,
						borderRadius: SIZES.radiusControl,
						padding: '0 12px',
						minHeight: SIZES.controlHeightCompact,
						'&:hover': {
							backgroundColor: 'transparent',
							color: accentText,
						},
						'&.Mui-selected, &.Mui-selected:hover': {
							backgroundColor: wp.text,
							color: wp.surface,
						},
						'&.Mui-focusVisible': {
							boxShadow: `inset 0 0 0 ${ SIZES.focusWidth }px ${ accentText }`,
						},
					},
				},
			},
			// Tabs: WordPress's tab panel (13px, no capitals, the selected tab underlined in the accent).
			MuiTabs: {
				styleOverrides: {
					root: { minHeight: 48 },
					indicator: {
						height: 2,
						backgroundColor: accentText,
						transition: 'none',
					},
					scrollButtons: {
						width: 32,
						'&.Mui-disabled': { opacity: 0.3 },
					},
				},
			},
			MuiTab: {
				styleOverrides: {
					root: {
						minHeight: 48,
						minWidth: 0,
						padding: '3px 16px',
						fontSize: px( SIZES.fontSize ),
						fontWeight: 400,
						lineHeight: 1.4,
						textTransform: 'none',
						color: wp.text,
						opacity: 1,
						'&:hover': { color: accentText },
						'&.Mui-selected': { color: wp.text },
						'&.Mui-focusVisible': {
							boxShadow: `inset 0 0 0 ${ SIZES.focusWidth }px ${ accentText }`,
							borderRadius: SIZES.radiusControl,
						},
						'& .MuiTab-iconWrapper': { fontSize: 20 },
					},
				},
			},
			// Tables: wp-admin's list table (`.wp-list-table.widefat.striped`).
			MuiTableContainer: {
				styleOverrides: {
					root: {
						'&.MuiPaper-root': {
							border: `1px solid ${ wp.border }`,
							borderRadius: 0,
							backgroundColor: wp.surface,
						},
					},
				},
			},
			MuiTableBody: {
				styleOverrides: {
					root: {
						'& > .MuiTableRow-root:nth-of-type(odd)': {
							backgroundColor: wp.stripe,
						},
					},
				},
			},
			MuiTableRow: {
				styleOverrides: {
					root: {
						'&.MuiTableRow-hover:hover': {
							backgroundColor: wp.hover,
						},
					},
				},
			},
			MuiTableCell: {
				styleOverrides: {
					root: {
						fontSize: px( SIZES.fontSize ),
						lineHeight: 1.5,
						padding: '8px 10px',
						color: wp.text,
						borderBottom: 0,
					},
					head: {
						fontSize: px( 14 ),
						fontWeight: 400,
						lineHeight: 1.3,
						color: wp.text,
						backgroundColor: wp.surface,
						borderBottom: `1px solid ${ wp.border }`,
					},
					stickyHeader: { backgroundColor: wp.surface },
					sizeSmall: { padding: '6px 10px' },
					footer: { borderTop: `1px solid ${ wp.border }` },
				},
			},
			MuiTableSortLabel: {
				styleOverrides: {
					root: {
						color: accentText,
						'&:hover': { color: accentTextHover },
						'&.Mui-active': { color: accentText },
						'&.Mui-focusVisible': {
							boxShadow: focusRing,
							borderRadius: SIZES.radiusControl,
						},
					},
					icon: { color: 'inherit !important' },
				},
			},
			// Pagination: wp-admin's `.tablenav-pages` (compact outlined buttons, a bordered page field).
			MuiTablePagination: {
				styleOverrides: {
					root: { color: wp.text, fontSize: px( SIZES.fontSize ) },
					toolbar: { minHeight: 48, paddingInline: 0 },
					selectLabel: { fontSize: px( SIZES.fontSize ) },
					displayedRows: { fontSize: px( SIZES.fontSize ) },
					input: {
						fontSize: px( SIZES.fontSize ),
						border: `1px solid ${ wp.inputBorder }`,
						borderRadius: SIZES.radiusControl,
						backgroundColor: wp.inputBackground,
						minHeight: SIZES.controlHeightCompact,
						'&.Mui-focused': {
							borderColor: accentText,
							boxShadow: focusRing,
						},
					},
					actions: {
						'& .MuiIconButton-root': {
							width: SIZES.controlHeightCompact,
							height: SIZES.controlHeightCompact,
							marginInlineStart: 4,
							border: `1px solid ${ accentText }`,
							color: accentText,
							'&:hover': {
								backgroundColor: alpha( accentText, 0.04 ),
								color: accentTextHover,
								borderColor: accentTextHover,
							},
							'&.Mui-disabled': {
								borderColor: wp.disabledBorder,
								color: wp.textDisabled,
							},
						},
					},
				},
			},
			// Chips: WordPress's small flat badges.
			MuiChip: {
				styleOverrides: {
					root: ( { ownerState } ) => ( {
						height: ownerState.size === 'small' ? 20 : 24,
						borderRadius: SIZES.radiusControl,
						fontSize: px(
							ownerState.size === 'small'
								? SIZES.fontSizeXSmall
								: SIZES.fontSizeSmall
						),
						fontWeight: 400,
						...( ( ! ownerState.color ||
							ownerState.color === 'default' ) &&
						ownerState.variant !== 'outlined'
							? {
									backgroundColor: wp.hover,
									color: wp.text,
								}
							: {} ),
						...( ownerState.variant === 'outlined' &&
						( ! ownerState.color || ownerState.color === 'default' )
							? { borderColor: wp.inputBorder }
							: {} ),
					} ),
					label: { paddingInline: 8 },
					labelSmall: { paddingInline: 6 },
					icon: { fontSize: 16, marginInlineStart: 6 },
					deleteIcon: { fontSize: 16 },
				},
			},
			// Notices: wp-admin's `.notice` (a 4px colored edge on a tinted panel); toasts: WordPress's snackbar.
			MuiAlert: {
				styleOverrides: {
					root: ( { ownerState } ) => {
						const severity = ownerState.severity || 'success';
						if ( ownerState.variant === 'filled' ) {
							return {
								backgroundColor: wp.snackbarBackground,
								color: wp.snackbarText,
								border: 0,
								borderRadius: SIZES.radiusPopover,
								boxShadow: popoverShadow,
								fontSize: px( SIZES.fontSize ),
								fontWeight: 400,
								padding: '6px 16px',
								'& .MuiAlert-icon': {
									color: wp.notice[ severity ],
								},
							};
						}
						return {
							backgroundColor: wp.noticeBackground[ severity ],
							color: wp.text,
							border: 0,
							borderInlineStart: `4px solid ${
								severity === 'info'
									? accentText
									: wp.notice[ severity ]
							}`,
							borderRadius: 0,
							boxShadow: 'none',
							fontSize: px( SIZES.fontSize ),
							padding: '2px 12px',
							'& .MuiAlert-icon': { color: wp[ severity ] },
						};
					},
					icon: { fontSize: 20, marginInlineEnd: 8 },
					message: { padding: '8px 0', lineHeight: 1.54 },
					action: { paddingTop: 2 },
				},
			},
			MuiAlertTitle: {
				styleOverrides: {
					root: {
						fontSize: px( SIZES.fontSize ),
						fontWeight: 600,
						marginBottom: 2,
					},
				},
			},
			// Dialogs: WordPress's modal (a white frame, a 20px heading, 32px sides, a light overlay).
			MuiDialog: {
				styleOverrides: {
					paper: {
						border: 0,
						borderRadius: SIZES.radiusCard,
						boxShadow: modalShadow,
						backgroundColor: wp.surface,
					},
					backdrop: { backgroundColor: 'rgba(0, 0, 0, 0.35)' },
				},
			},
			MuiDialogTitle: {
				styleOverrides: {
					root: {
						fontSize: px( 20 ),
						fontWeight: 600,
						lineHeight: 1.3,
						padding: '24px 32px 16px',
						color: wp.text,
					},
				},
			},
			MuiDialogContent: {
				styleOverrides: {
					root: { padding: '8px 32px 24px' },
					dividers: {
						padding: '16px 32px',
						borderColor: wp.divider,
					},
				},
			},
			MuiDialogContentText: {
				styleOverrides: {
					root: { color: wp.text, fontSize: px( SIZES.fontSize ) },
				},
			},
			MuiDialogActions: {
				styleOverrides: {
					root: {
						padding: '0 32px 24px',
						gap: 8,
						'& > :not(style) ~ :not(style)': { marginLeft: 0 },
					},
				},
			},
			MuiTooltip: {
				styleOverrides: {
					tooltip: {
						backgroundColor: wp.tooltipBackground,
						color: wp.tooltipText,
						fontSize: px( SIZES.fontSizeSmall ),
						fontWeight: 400,
						lineHeight: 1.4,
						borderRadius: SIZES.radiusPopover,
						padding: '4px 8px',
					},
					arrow: { color: wp.tooltipBackground },
				},
			},
			MuiMenu: {
				styleOverrides: {
					list: { padding: 8 },
				},
			},
			MuiMenuItem: {
				styleOverrides: {
					root: {
						fontSize: px( SIZES.fontSize ),
						minHeight: 36,
						padding: '6px 12px',
						borderRadius: SIZES.radiusControl,
						'&:hover': {
							backgroundColor: 'transparent',
							color: accentText,
						},
						'&.Mui-selected, &.Mui-selected:hover': {
							backgroundColor: alpha( accentText, 0.08 ),
						},
						'&.Mui-focusVisible': {
							backgroundColor: 'transparent',
							boxShadow: `inset 0 0 0 ${ SIZES.focusWidth }px ${ accentText }`,
						},
					},
				},
			},
			MuiListItemText: {
				styleOverrides: {
					primary: { fontSize: px( SIZES.fontSize ) },
					secondary: { fontSize: px( SIZES.fontSizeSmall ) },
				},
			},
			MuiLinearProgress: {
				styleOverrides: {
					root: { height: 4, borderRadius: 2 },
					colorPrimary: { backgroundColor: wp.divider },
					barColorPrimary: { backgroundColor: accent.main },
				},
			},
			MuiAvatar: {
				styleOverrides: {
					colorDefault: {
						backgroundColor: wp.inputDisabledBorder,
						color: wp.text,
					},
				},
			},
			MuiStepIcon: {
				styleOverrides: {
					root: {
						color: wp.inputBorder,
						'&.Mui-active, &.Mui-completed': { color: accent.main },
					},
					text: { fill: '#fff', fontSize: px( 12 ) },
				},
			},
			MuiStepLabel: {
				styleOverrides: {
					label: {
						fontSize: px( SIZES.fontSize ),
						'&.Mui-active': { fontWeight: 600 },
						'&.Mui-completed': { fontWeight: 400 },
					},
				},
			},
			// Date pickers: the same field as the other inputs; the calendar as WordPress's date picker.
			MuiPickersOutlinedInput: {
				styleOverrides: {
					root: {
						backgroundColor: wp.inputBackground,
						borderRadius: SIZES.radiusControl,
						fontSize: px( SIZES.fontSizeInput ),
						'& .MuiPickersOutlinedInput-notchedOutline': {
							borderColor: wp.inputBorder,
							borderWidth: 1,
						},
						'&:hover .MuiPickersOutlinedInput-notchedOutline': {
							borderColor: wp.inputBorder,
						},
						'&.Mui-focused .MuiPickersOutlinedInput-notchedOutline':
							{
								borderColor: accentText,
								borderWidth: 2,
							},
						'&.Mui-disabled': {
							backgroundColor: wp.inputDisabledBackground,
						},
					},
					sectionsContainer: ( { ownerState } ) => ( {
						padding:
							ownerState.inputSize === 'small'
								? '6px 0'
								: '10px 0',
						lineHeight: '20px',
					} ),
				},
			},
			MuiPickersPopper: {
				styleOverrides: {
					paper: {
						border: 0,
						borderRadius: SIZES.radiusPopover,
						boxShadow: popoverShadow,
					},
				},
			},
			MuiPickersCalendarHeader: {
				styleOverrides: {
					label: { fontSize: px( SIZES.fontSize ), fontWeight: 600 },
				},
			},
			MuiDayCalendar: {
				styleOverrides: {
					weekDayLabel: {
						fontSize: px( SIZES.fontSizeSmall ),
						color: wp.textSecondary,
					},
				},
			},
			MuiPickersDay: {
				styleOverrides: {
					root: {
						fontSize: px( SIZES.fontSize ),
						'&:hover': {
							backgroundColor: alpha( accentText, 0.08 ),
						},
						'&.Mui-selected, &.Mui-selected:hover, &.Mui-selected:focus':
							{
								backgroundColor: accent.main,
								color: onAccent,
							},
						'&:not(.Mui-selected).MuiPickersDay-today': {
							borderColor: accentText,
						},
					},
				},
			},
			MuiPickersYear: {
				styleOverrides: {
					yearButton: {
						fontSize: px( SIZES.fontSize ),
						borderRadius: SIZES.radiusControl,
						'&.Mui-selected, &.Mui-selected:hover': {
							backgroundColor: accent.main,
							color: onAccent,
						},
					},
				},
			},
		},
	} );
}
