/**
 * The four audio settings of `postConfig.audio` (plan specs/audio-comments.md §2): allow audio comments, transcribe
 * in the browser, the longest recording and its quality. Settings → Audio edits the site's values with them, and the
 * post form's Audio tab a post's own values; each passes the values and a change handler.
 *
 * The quality is one of three bitrates (the original dashboard's free number field took 16000–64000): a stored value
 * outside them stays selectable, so opening the form never changes it.
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import {
	Box,
	Checkbox,
	FormControlLabel,
	FormHelperText,
	MenuItem,
	TextField,
} from '@mui/material';
import {
	AUDIO_BITRATES,
	bitrateLabelKey,
	validRecordingSeconds,
} from './audioSettings';
import { RANGES } from '../../hooks/postForm';

/**
 * @param {Object}                                props
 * @param {Object}                                props.audio                The values (`postConfig.audio`).
 * @param {(key: string, value: unknown) => void} props.onChange             A value change.
 * @param {string}                                props.idPrefix             Prefix of the fields' ids and test ids.
 * @param {boolean}                               [props.disabled]           Read-only (cloud mode).
 * @param {string}                                [props.allowLabelKey]      Label of the first switch.
 * @param {string}                                [props.transcribeLabelKey] Label of the second switch.
 * @return {Element} The fields.
 */
export default function AudioFields( {
	audio,
	onChange,
	idPrefix,
	disabled = false,
	allowLabelKey = 'admin.settings.audio_allow',
	transcribeLabelKey = 'admin.settings.audio_transcribe',
} ) {
	const { t } = useTranslation();
	const allowed = audio?.save_comment_audio === true;
	const seconds = audio?.max_recording_seconds;
	const bitrate = audio?.bitrate ?? AUDIO_BITRATES[ 0 ];
	const bitrates = AUDIO_BITRATES.includes( bitrate )
		? AUDIO_BITRATES
		: [ ...AUDIO_BITRATES, bitrate ];
	const secondsInvalid = ! validRecordingSeconds( seconds );

	return (
		<Box sx={ { display: 'flex', flexDirection: 'column', gap: 1 } }>
			<Box>
				<FormControlLabel
					control={
						<Checkbox
							checked={ allowed }
							disabled={ disabled }
							onChange={ ( event ) =>
								onChange(
									'save_comment_audio',
									event.target.checked
								)
							}
							inputProps={ {
								'data-testid': `${ idPrefix }-allow`,
							} }
						/>
					}
					label={ t( allowLabelKey ) }
				/>
				<FormHelperText sx={ { mt: 0, ml: 4 } }>
					{ t( 'admin.settings.audio_allow_help' ) }
				</FormHelperText>
			</Box>
			{ allowed && (
				<>
					<Box>
						<FormControlLabel
							control={
								<Checkbox
									checked={
										audio?.enable_mic_transcription === true
									}
									disabled={ disabled }
									onChange={ ( event ) =>
										onChange(
											'enable_mic_transcription',
											event.target.checked
										)
									}
									inputProps={ {
										'data-testid': `${ idPrefix }-transcribe`,
									} }
								/>
							}
							label={ t( transcribeLabelKey ) }
						/>
						<FormHelperText sx={ { mt: 0, ml: 4 } }>
							{ t( 'admin.settings.audio_transcribe_help' ) }
						</FormHelperText>
					</Box>
					<Box
						sx={ {
							display: 'flex',
							gap: 2,
							flexWrap: 'wrap',
							mt: 1,
						} }
					>
						<TextField
							id={ `${ idPrefix }-seconds` }
							type="number"
							label={ t( 'admin.settings.audio_max_seconds' ) }
							value={ seconds ?? '' }
							disabled={ disabled }
							onChange={ ( event ) =>
								onChange(
									'max_recording_seconds',
									event.target.value === ''
										? ''
										: Number( event.target.value )
								)
							}
							error={ secondsInvalid }
							helperText={ t(
								'admin.settings.audio_max_seconds_help'
							) }
							inputProps={ {
								min: RANGES.recordingSeconds.min,
								max: RANGES.recordingSeconds.max,
								step: 1,
								'data-testid': `${ idPrefix }-seconds`,
							} }
							sx={ { width: 240 } }
						/>
						<TextField
							id={ `${ idPrefix }-quality` }
							select
							label={ t( 'admin.settings.audio_quality' ) }
							value={ bitrate }
							disabled={ disabled }
							onChange={ ( event ) =>
								onChange(
									'bitrate',
									Number( event.target.value )
								)
							}
							helperText={ t(
								'admin.settings.audio_quality_help'
							) }
							inputProps={ {
								'data-testid': `${ idPrefix }-quality`,
							} }
							sx={ { width: 240 } }
						>
							{ bitrates.map( ( value ) => (
								<MenuItem key={ value } value={ value }>
									{ bitrateLabelKey( value )
										? t( bitrateLabelKey( value ) )
										: t(
												'admin.settings.audio_quality_other',
												{ kbps: value / 1000 }
											) }
								</MenuItem>
							) ) }
						</TextField>
					</Box>
				</>
			) }
		</Box>
	);
}
