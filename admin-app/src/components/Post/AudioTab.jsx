/**
 * The post form's Audio tab (stage 11.3, plan specs/audio-comments.md §2.3; the original dashboard's AudioTab): the
 * post's own `config.audio`, which can only narrow Settings → Audio. Not shown for the comment defaults: the site's
 * values have their own section.
 *
 * SPDX-License-Identifier: MIT
 */
import { Alert, Box } from '@mui/material';
import AudioFields from './AudioFields';

/**
 * @param {Object}                  props
 * @param {Object}                  props.formData     The form state.
 * @param {(event: Object) => void} props.handleChange A field change (`{ target: { name, value } }`).
 * @param {(key: string) => string} props.t            The translator.
 * @return {Element} The tab.
 */
export default function AudioTab( { formData, handleChange, t } ) {
	const change = ( key, value ) =>
		handleChange( { target: { name: `config.audio.${ key }`, value } } );

	return (
		<Box sx={ { p: 3 } } data-testid="qlc-post-audio">
			<Alert severity="info" sx={ { mb: 2 } }>
				{ t( 'admin.settings.audio_post_note' ) }
			</Alert>
			<AudioFields
				audio={ formData.config.audio }
				onChange={ change }
				idPrefix="qlc-post-audio"
				allowLabelKey="admin.settings.audio_post_allow"
				transcribeLabelKey="admin.settings.audio_post_transcribe"
			/>
		</Box>
	);
}
