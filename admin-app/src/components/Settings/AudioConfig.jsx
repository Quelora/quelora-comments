/**
 * Settings → Audio (stage 11.3, plan specs/audio-comments.md §2.2): the site's audio comments, `postConfig.audio` of
 * the site's post defaults. Off by default. The site switch turns them off everywhere, whatever a post says, and the
 * transcription switch is the only way a member's voice reaches a browser vendor. Every audio comment waits for a
 * moderator's approval, which no setting changes. Part of the one form and Save bar of the Settings tab; this
 * section owns the `audio` block, which the Comment defaults section no longer saves.
 *
 * In cloud mode Quelora Cloud's settings decide: the fields are read-only, with a note.
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import { Alert, Box, Typography } from '@mui/material';
import { getBootstrap } from '../../platform/bootstrap';
import AudioFields from '../Post/AudioFields';

/**
 * @param {Object}                                                props
 * @param {Object}                                                props.config    The settings form (useSiteConfig).
 * @param {(next: Object|((previous: Object) => Object)) => void} props.setConfig Its setter.
 * @return {Element} The section.
 */
const AudioConfig = ( { config, setConfig } ) => {
	const { t } = useTranslation();
	const cloud = getBootstrap().mode === 'cloud';

	const change = ( key, value ) =>
		setConfig( ( prev ) => ( {
			...prev,
			postConfig: {
				...prev.postConfig,
				audio: { ...prev.postConfig?.audio, [ key ]: value },
			},
		} ) );

	return (
		<Box data-testid="qlc-settings-audio">
			{ cloud && (
				<Alert
					severity="info"
					sx={ { mb: 2 } }
					data-testid="qlc-settings-audio-cloud"
				>
					{ t( 'admin.settings.audio_cloud_note' ) }
				</Alert>
			) }
			<Typography variant="body2" color="text.secondary" sx={ { mb: 2 } }>
				{ t( 'admin.settings.audio_lead' ) }
			</Typography>
			<AudioFields
				audio={ config.postConfig?.audio || {} }
				onChange={ change }
				idPrefix="qlc-settings-audio"
				disabled={ cloud }
			/>
		</Box>
	);
};

export default AudioConfig;
