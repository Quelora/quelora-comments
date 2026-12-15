/**
 * The confirmations, prompts and toasts (platform/notify/), with a text that looks like markup: it must show as
 * typed, never as HTML (specs/admin-ui-porting.md T6). The last answer and the number of answers are printed for
 * the end-to-end checks.
 *
 * SPDX-License-Identifier: MIT
 */
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import Button from '@mui/material/Button';
import Stack from '@mui/material/Stack';
import Typography from '@mui/material/Typography';
import { useConfirm } from '../../platform/notify/useConfirm';
import { useNotify } from '../../platform/notify/useNotify';
import { usePrompt } from '../../platform/notify/usePrompt';

/**
 * Text shaped like the stored XSS the dashboard's popups rendered as HTML (finding C2).
 */
export const MARKUP_SAMPLE = '<img src=x onerror=alert(1)>';

/**
 * @return {Element} The sample.
 */
export default function NotifySample() {
	const { t } = useTranslation();
	const confirm = useConfirm();
	const prompt = usePrompt();
	const notify = useNotify();
	const [ answer, setAnswer ] = useState( { count: 0, text: '' } );

	const show = ( value ) =>
		setAnswer( ( previous ) => ( {
			count: previous.count + 1,
			text: JSON.stringify( value ),
		} ) );

	return (
		<Stack spacing={ 1 }>
			<Stack direction="row" spacing={ 2 } flexWrap="wrap" useFlexGap>
				<Button
					variant="outlined"
					data-testid="qlc-open-confirm"
					onClick={ async () =>
						show(
							await confirm( {
								title: t( 'common.are_you_sure' ),
								text: MARKUP_SAMPLE,
								confirmText: t( 'common.delete' ),
								tone: 'danger',
							} )
						)
					}
				>
					{ t( 'common.delete' ) }
				</Button>
				<Button
					variant="outlined"
					data-testid="qlc-open-prompt"
					onClick={ async () =>
						show(
							await prompt( {
								title: MARKUP_SAMPLE,
								label: t( 'common.user' ),
								multiline: true,
								required: true,
							} )
						)
					}
				>
					{ t( 'common.send' ) }
				</Button>
				<Button
					variant="outlined"
					data-testid="qlc-open-toast"
					onClick={ () => notify( MARKUP_SAMPLE, 'error' ) }
				>
					{ t( 'common.error' ) }
				</Button>
			</Stack>
			<Typography
				variant="body2"
				data-testid="qlc-notify-answer"
				data-count={ answer.count }
			>
				{ answer.text }
			</Typography>
		</Stack>
	);
}
