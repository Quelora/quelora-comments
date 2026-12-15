/**
 * The audio settings' choices, without React, so the unit tests read them (AudioFields; plan
 * specs/audio-comments.md §2.2).
 *
 * SPDX-License-Identifier: MIT
 */
import { RANGES } from '../../hooks/postForm';

/** The qualities offered, bits per second. */
export const AUDIO_BITRATES = Object.freeze( [ 16000, 24000, 32000 ] );

/**
 * The label key of a bitrate.
 *
 * @param {number} bitrate Bits per second.
 * @return {string|null} The key, or null for a value the list does not offer.
 */
export function bitrateLabelKey( bitrate ) {
	return (
		{
			16000: 'admin.settings.audio_quality_standard',
			24000: 'admin.settings.audio_quality_high',
			32000: 'admin.settings.audio_quality_best',
		}[ bitrate ] || null
	);
}

/**
 * Whether a longest recording is accepted: a whole number of seconds in RANGES.recordingSeconds.
 *
 * @param {unknown} seconds The value.
 * @return {boolean} Whether it is valid.
 */
export function validRecordingSeconds( seconds ) {
	return (
		Number.isInteger( seconds ) &&
		seconds >= RANGES.recordingSeconds.min &&
		seconds <= RANGES.recordingSeconds.max
	);
}
