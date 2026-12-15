/**
 * An image of the gamification asset folder in a form (specs/gamification.md §6.12): a preview, a button that picks
 * a file and uploads it at once (the form then holds the stored path, `/gamification/<file>`), and a button that
 * clears it. Nothing is stored on the item or level until the form is saved, so clearing needs no question: the Save
 * bar's Cancel brings the image back. The server decides what is an image by the file's content; the picker only
 * narrows the choice.
 *
 * A frame is previewed over a neutral avatar in its shape, as the comments show it.
 *
 * SPDX-License-Identifier: MIT
 */
import { useId, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Box,
	Button,
	CircularProgress,
	FormHelperText,
	Typography,
} from '@mui/material';
import {
	Delete as DeleteIcon,
	Upload as UploadIcon,
} from '@mui/icons-material';
import { uploadImage } from '../../api/gamification';
import { getBootstrap } from '../../platform/bootstrap';
import { useNotify } from '../../platform/notify/useNotify';
import { failureText } from '../Moderation/moderationText';
import { assetUrl, IMAGE_TYPES } from './gamification';

/**
 * @param {Object}                    props
 * @param {string}                    props.label    The field's name.
 * @param {string}                    props.value    The stored path, or ''.
 * @param {(path: string) => void}    props.onChange Receives the new path ('' when cleared).
 * @param {'asset'|'thumb'}           [props.kind]   The upload route.
 * @param {'CIRCULAR'|'SQUARED'|null} [props.frame]  The frame's shape, to preview it over an avatar; null for a plain
 *                                                   image.
 * @param {string}                    [props.help]   A line under the field.
 * @param {string}                    [props.error]  The field's error.
 * @param {string}                    props.testId   Prefix of the controls' test ids.
 * @return {Element} The field.
 */
export default function ImageField( {
	label,
	value,
	onChange,
	kind = 'asset',
	frame = null,
	help,
	error,
	testId,
} ) {
	const { t } = useTranslation();
	const notify = useNotify();
	const input = useRef( null );
	const [ busy, setBusy ] = useState( false );
	const id = useId();
	const src = assetUrl( value, getBootstrap().gamificationAssetBaseUrl );

	const pick = async ( event ) => {
		const file = event.target.files?.[ 0 ];
		// The same file may be picked again after a failure.
		event.target.value = '';
		if ( ! file ) {
			return;
		}
		setBusy( true );
		try {
			onChange( await uploadImage( file, kind ) );
		} catch ( failure ) {
			notify(
				failureText( failure, t( 'gamification.shop.upload_error' ) ),
				'error'
			);
		} finally {
			setBusy( false );
		}
	};

	const radius = frame === 'SQUARED' ? '12%' : '50%';
	return (
		<Box
			role="group"
			aria-labelledby={ `${ id }-label` }
			sx={ { my: 1.5 } }
			data-testid={ `${ testId }-field` }
		>
			<Typography
				id={ `${ id }-label` }
				variant="body2"
				sx={ { fontWeight: 600, mb: 0.5 } }
			>
				{ label }
			</Typography>
			<Box
				sx={ {
					display: 'flex',
					alignItems: 'center',
					flexWrap: 'wrap',
					gap: 2,
				} }
			>
				<Box
					sx={ {
						position: 'relative',
						width: 72,
						height: 72,
						flex: '0 0 auto',
						borderRadius: 1,
						border: 1,
						borderColor: 'divider',
						bgcolor: 'action.hover',
						display: 'flex',
						alignItems: 'center',
						justifyContent: 'center',
						overflow: 'hidden',
					} }
				>
					{ frame && (
						<Box
							aria-hidden="true"
							sx={ {
								position: 'absolute',
								inset: '18%',
								borderRadius: radius,
								bgcolor: 'text.disabled',
							} }
						/>
					) }
					{ src ? (
						<Box
							component="img"
							src={ src }
							alt={ t( 'gamification.shop.image_preview', {
								name: label,
							} ) }
							data-testid={ `${ testId }-preview` }
							sx={ {
								position: 'absolute',
								inset: frame ? '6%' : 0,
								width: frame ? '88%' : '100%',
								height: frame ? '88%' : '100%',
								objectFit: 'contain',
							} }
						/>
					) : (
						<Typography
							variant="caption"
							color="text.secondary"
							sx={ { position: 'relative', textAlign: 'center' } }
						>
							{ t( 'gamification.shop.no_image' ) }
						</Typography>
					) }
				</Box>
				<Box sx={ { display: 'flex', gap: 1, flexWrap: 'wrap' } }>
					<input
						ref={ input }
						type="file"
						accept={ IMAGE_TYPES }
						hidden
						onChange={ pick }
						data-testid={ `${ testId }-file` }
						aria-label={ label }
					/>
					<Button
						variant="outlined"
						size="small"
						startIcon={
							busy ? (
								<CircularProgress size={ 16 } />
							) : (
								<UploadIcon />
							)
						}
						disabled={ busy }
						onClick={ () => input.current?.click() }
						aria-describedby={ `${ id }-help` }
						data-testid={ `${ testId }-upload` }
					>
						{ value
							? t( 'gamification.shop.replace_image' )
							: t( 'gamification.shop.upload_image' ) }
					</Button>
					{ value && (
						<Button
							size="small"
							color="error"
							startIcon={ <DeleteIcon /> }
							disabled={ busy }
							onClick={ () => onChange( '' ) }
							data-testid={ `${ testId }-remove` }
						>
							{ t( 'gamification.shop.remove_image' ) }
						</Button>
					) }
				</Box>
			</Box>
			<FormHelperText id={ `${ id }-help` } error={ Boolean( error ) }>
				{ error || help || t( 'gamification.shop.image_help' ) }
			</FormHelperText>
		</Box>
	);
}
