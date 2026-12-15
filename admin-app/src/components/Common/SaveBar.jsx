/**
 * The Save and Cancel bar of an inline form: it stays at the bottom of the window (sticky) and says when something is
 * unsaved; a progress line runs along its top while saving. The Settings tab (decision D117) and the Gamification
 * tab use it.
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import { Box, Button, LinearProgress, Typography } from '@mui/material';

/**
 * @param {Object}          props
 * @param {boolean}         props.dirty      Whether something is unsaved.
 * @param {boolean}         props.saving     Whether a save runs.
 * @param {() => void}      props.onSave     Saves.
 * @param {() => void}      props.onCancel   Goes back to the saved values.
 * @param {string}          props.testId     Prefix of the test ids (`<prefix>-actions`, `-unsaved`, `-cancel`,
 *                                           `-save`).
 * @param {Object}          [props.sx]       Styles merged over the bar's (its place in a grid).
 * @param {React.ReactNode} [props.children] More buttons, before Cancel.
 * @return {Element} The bar.
 */
export default function SaveBar( {
	dirty,
	saving,
	onSave,
	onCancel,
	testId,
	sx,
	children,
} ) {
	const { t } = useTranslation();

	return (
		<Box
			data-testid={ `${ testId }-actions` }
			sx={ ( theme ) => ( {
				position: 'sticky',
				bottom: 0,
				zIndex: 2,
				display: 'flex',
				alignItems: 'center',
				flexWrap: 'wrap',
				gap: 1,
				px: 2,
				py: 1.5,
				bgcolor: 'background.paper',
				border: `1px solid ${ theme.wp.border }`,
				borderRadius: '8px',
				overflow: 'hidden',
				...( typeof sx === 'function' ? sx( theme ) : sx ),
			} ) }
		>
			{ saving && (
				<LinearProgress
					sx={ {
						position: 'absolute',
						top: 0,
						left: 0,
						right: 0,
					} }
				/>
			) }
			<Typography
				role="status"
				variant="body2"
				color="text.secondary"
				sx={ { flexGrow: 1 } }
				data-testid={ `${ testId }-unsaved` }
			>
				{ dirty ? t( 'admin.settings.unsaved' ) : '' }
			</Typography>
			{ children }
			<Button
				onClick={ onCancel }
				disabled={ saving || ! dirty }
				data-testid={ `${ testId }-cancel` }
			>
				{ t( 'client.cancel' ) }
			</Button>
			<Button
				onClick={ onSave }
				variant="contained"
				disabled={ saving }
				data-testid={ `${ testId }-save` }
			>
				{ t( 'client.save' ) }
			</Button>
		</Box>
	);
}
