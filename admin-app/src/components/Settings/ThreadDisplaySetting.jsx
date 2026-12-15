/**
 * Settings → General: "Show comments: in a panel (drawer) / in the page on desktop" (plugin addition, decision D146,
 * plan specs/inline-thread.md §13 item 1), stored as `config.thread.display`: `drawer` (the default) or
 * `inline_desktop`, and, under it while `inline_desktop` is chosen, "Maximum height of the comments box", stored as
 * `config.thread.inlineMaxHeight` (CSS pixels, 360 to 1200, default 640): the in-page comments list scrolls inside a
 * box of this height. Part of the one form and Save bar of the Settings tab.
 *
 * It is the site's own display preference, so it stays editable in cloud mode: the server keeps it in the local
 * settings and the page sends it to the widget there too.
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import {
	FormControl,
	FormControlLabel,
	FormLabel,
	InputAdornment,
	Radio,
	RadioGroup,
	TextField,
	Typography,
} from '@mui/material';
import {
	INLINE_MAX_HEIGHT,
	clampInlineMaxHeight,
	threadDisplayOf,
	validInlineMaxHeight,
} from '../../hooks/siteConfig';

/** The stored values, in the screen's order, with their label keys. */
export const THREAD_DISPLAYS = [
	{ value: 'drawer', labelKey: 'admin.settings.thread_display_drawer' },
	{
		value: 'inline_desktop',
		labelKey: 'admin.settings.thread_display_inline',
	},
];

/**
 * @param {Object}                                                props
 * @param {Object}                                                props.config    The settings form (useSiteConfig).
 * @param {(next: Object|((previous: Object) => Object)) => void} props.setConfig Its setter.
 * @return {Element} The setting.
 */
export default function ThreadDisplaySetting( { config, setConfig } ) {
	const { t } = useTranslation();

	const setThread = ( patch ) =>
		setConfig( ( prev ) => ( {
			...prev,
			config: {
				...prev.config,
				thread: { ...prev.config.thread, ...patch },
			},
		} ) );

	const change = ( event ) => setThread( { display: event.target.value } );

	const height = config.config?.thread?.inlineMaxHeight;
	const heightValid = height === undefined || validInlineMaxHeight( height );
	// The field keeps what is typed (an emptied field included) and is brought within the bounds when it is left.
	const typeHeight = ( event ) => {
		const typed = event.target.value;
		setThread( {
			inlineMaxHeight: typed === '' ? '' : Number( typed ),
		} );
	};
	const leaveHeight = () => {
		if ( ! heightValid ) {
			setThread( { inlineMaxHeight: clampInlineMaxHeight( height ) } );
		}
	};
	const inline = threadDisplayOf( config ) === 'inline_desktop';

	return (
		<FormControl
			component="fieldset"
			sx={ { mt: 3, display: 'block' } }
			data-testid="qlc-settings-thread-display"
		>
			<FormLabel
				component="legend"
				id="qlc-settings-thread-display-label"
				sx={ { fontWeight: 600, color: 'text.primary' } }
			>
				{ t( 'admin.settings.thread_display' ) }
			</FormLabel>
			<RadioGroup
				name="thread-display"
				value={ threadDisplayOf( config ) }
				onChange={ change }
				aria-labelledby="qlc-settings-thread-display-label"
				aria-describedby="qlc-settings-thread-display-help"
			>
				{ THREAD_DISPLAYS.map( ( { value, labelKey } ) => (
					<FormControlLabel
						key={ value }
						value={ value }
						control={
							<Radio
								slotProps={ {
									input: {
										'data-testid': `qlc-settings-thread-display-${ value }`,
									},
								} }
							/>
						}
						label={ t( labelKey ) }
					/>
				) ) }
			</RadioGroup>
			<Typography
				id="qlc-settings-thread-display-help"
				variant="caption"
				color="textSecondary"
				display="block"
			>
				{ t( 'admin.settings.thread_display_help' ) }
			</Typography>
			{ inline && (
				<TextField
					type="number"
					size="small"
					sx={ { mt: 2, maxWidth: 320 } }
					label={ t( 'admin.settings.thread_max_height' ) }
					value={ height ?? INLINE_MAX_HEIGHT.fallback }
					onChange={ typeHeight }
					onBlur={ leaveHeight }
					error={ ! heightValid }
					helperText={
						heightValid
							? t( 'admin.settings.thread_max_height_help' )
							: t( 'admin.settings.thread_max_height_range', {
									min: INLINE_MAX_HEIGHT.min,
									max: INLINE_MAX_HEIGHT.max,
								} )
					}
					slotProps={ {
						input: {
							endAdornment: (
								<InputAdornment position="end">
									px
								</InputAdornment>
							),
						},
						htmlInput: {
							min: INLINE_MAX_HEIGHT.min,
							max: INLINE_MAX_HEIGHT.max,
							step: INLINE_MAX_HEIGHT.step,
							'data-testid': 'qlc-settings-thread-max-height',
						},
					} }
				/>
			) }
		</FormControl>
	);
}
