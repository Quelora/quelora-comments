/**
 * The WordPress admin's design values the app's styling follows (decision D79): wp-admin's font stack and sizes,
 * its grays, borders, radii, control heights and notice colors, as WordPress 7's admin and design tokens
 * (`wp-admin/css/colors/_tokens.scss`, `forms.css`, `buttons.css`, `common.css`, `list-tables.css`) set them, and a
 * dark variant of the same values for the app's dark mode (decision D57), which WordPress itself does not have.
 *
 * The accent is not here: it is the user's admin color scheme (./adminColor.js).
 *
 * SPDX-License-Identifier: MIT
 */

/** wp-admin's font stack (`common.css`, `body`). */
export const FONT_FAMILY = [
	'-apple-system',
	'BlinkMacSystemFont',
	'"Segoe UI"',
	'Roboto',
	'Oxygen-Sans',
	'Ubuntu',
	'Cantarell',
	'"Helvetica Neue"',
	'sans-serif',
].join( ',' );

/** The monospace stack of wp-admin's `code`. */
export const MONO_FONT_FAMILY = 'Consolas, Monaco, monospace';

/** Sizes shared by both modes. */
export const SIZES = Object.freeze( {
	// Base text and controls (`$font-size-m`), small text (`-s`), labels and badges (`-xs`).
	fontSize: 13,
	fontSizeSmall: 12,
	fontSizeXSmall: 11,
	// Text inside fields (`forms.css`: inputs, selects and textareas are 14px).
	fontSizeInput: 14,
	// Controls: default 40px, compact 32px, small 24px (`buttons.css`, `forms.css`).
	controlHeight: 40,
	controlHeightCompact: 32,
	controlHeightSmall: 24,
	// Radii: buttons and fields 2px, popovers and tooltips 4px, cards and dashboard widgets 8px.
	radiusControl: 2,
	radiusPopover: 4,
	radiusCard: 8,
	// Focus ring width (`--wp-admin-border-width-focus`).
	focusWidth: 1.5,
} );

/** The notice colors (`common.css`, `.notice-*`; `_tokens.scss`, `$alert-*`). */
const NOTICE = Object.freeze( {
	success: '#4ab866',
	warning: '#f0b849',
	error: '#cc1818',
	info: '#3858e9',
} );

/**
 * The values of each mode.
 */
export const TOKENS = Object.freeze( {
	light: Object.freeze( {
		text: '#1e1e1e',
		textSecondary: '#757575',
		textDisabled: '#8a8a8a',
		// wp-admin's page background (`body`), panels, list-table stripes and hovered rows.
		page: '#f0f0f1',
		surface: '#ffffff',
		stripe: '#f6f7f7',
		hover: '#f0f0f0',
		// Panel and list-table borders (`.postbox`, `table.widefat`), lines inside a panel.
		border: '#c3c4c7',
		divider: '#dcdcde',
		// Fields (`forms.css`).
		inputBackground: '#ffffff',
		inputBorder: '#949494',
		inputDisabledBackground: '#f0f0f0',
		inputDisabledBorder: '#cccccc',
		// Disabled buttons (`buttons.css`).
		disabledBackground: '#e2e2e2',
		disabledBorder: '#d8d8d8',
		// Tooltips (`.components-tooltip`).
		tooltipBackground: '#000000',
		tooltipText: '#f0f0f0',
		// Toasts (`.components-snackbar`).
		snackbarBackground: '#1e1e1e',
		snackbarText: '#ffffff',
		notice: NOTICE,
		noticeBackground: Object.freeze( {
			success: '#eff9f1',
			warning: '#fef8ee',
			error: '#fcf0f0',
			info: '#ffffff',
		} ),
		// Colors for text and icons in a semantic color (readable on white).
		success: '#008a20',
		warning: '#996800',
		error: '#cc1818',
		info: '#3858e9',
	} ),
	dark: Object.freeze( {
		text: '#f0f0f0',
		textSecondary: '#b4b4b4',
		textDisabled: '#8a8a8a',
		page: '#1e1e1e',
		surface: '#2c2c2c',
		stripe: '#323232',
		hover: '#383838',
		border: '#4a4a4a',
		divider: '#3c3c3c',
		inputBackground: '#1e1e1e',
		inputBorder: '#8a8a8a',
		inputDisabledBackground: '#262626',
		inputDisabledBorder: '#4a4a4a',
		disabledBackground: '#3c3c3c',
		disabledBorder: '#4a4a4a',
		tooltipBackground: '#f0f0f0',
		tooltipText: '#1e1e1e',
		snackbarBackground: '#f0f0f0',
		snackbarText: '#1e1e1e',
		notice: NOTICE,
		noticeBackground: Object.freeze( {
			success: '#26352a',
			warning: '#3b3427',
			error: '#3d2626',
			info: '#2c2c2c',
		} ),
		success: '#4ab866',
		warning: '#f0b849',
		error: '#f86368',
		info: '#7b90ff',
	} ),
} );

/**
 * The chart colors besides the accent: WordPress's green, purple, amber, blue and red. Each chart's first series
 * takes the accent and its second the color of this list whose hue is farthest from it (./chartColors.js).
 */
export const CHART_PALETTE = Object.freeze( [
	'#008a20',
	'#7b4fc4',
	'#b26200',
	'#2271b1',
	'#d63638',
] );
