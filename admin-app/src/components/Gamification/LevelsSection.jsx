/**
 * Gamification → Levels (specs/gamification.md §6.5): the levels by the XP that reaches them, and one level's form in
 * place of the list (`level=<_id>`, or `level=new`), with the Save bar and a Delete button. Takes the place of the
 * cloud dashboard's Levels tab and its dialog.
 *
 * Every change moves the members whose level changed, in the background (the `gamification-relevel` job, §4.6). A
 * level's frame image (§6.12, task 7.4) is uploaded in the form and shown round around the avatars of the level's
 * members who wear no frame of their own. Its name and description can be given in the widget's languages (task 7.10,
 * TranslationsField).
 *
 * SPDX-License-Identifier: MIT
 */
import { useCallback, useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Alert,
	Box,
	Button,
	CircularProgress,
	Link,
	Table,
	TableBody,
	TableCell,
	TableContainer,
	TableHead,
	TableRow,
	Typography,
} from '@mui/material';
import {
	Add as AddIcon,
	ArrowBack as ArrowBackIcon,
} from '@mui/icons-material';
import { deleteLevel, getLevels, saveLevel } from '../../api/gamification';
import useUnsavedGuard from '../../hooks/useUnsavedGuard';
import { useConfirm } from '../../platform/notify/useConfirm';
import { useNotify } from '../../platform/notify/useNotify';
import AdminLink from '../../platform/router/AdminLink';
import { navigate } from '../../platform/router/navigate';
import CustomTextField from '../Common/CustomTextField';
import SaveBar from '../Common/SaveBar';
import { failureText } from '../Moderation/moderationText';
import ImageField from './ImageField';
import {
	LIMITS,
	levelBody,
	levelErrors,
	levelForm,
	routeOf,
	sameForm,
	translationsBody,
	translationsErrors,
	translationsForm,
} from './gamification';
import TranslationsField from './TranslationsField';

/** The `level` parameter of a new level. */
const NEW = 'new';

/**
 * A link back to the list, its arrow pointing the way back in either direction.
 *
 * @param {Object} props
 * @param {string} props.section The section.
 * @param {string} props.label   The link's text.
 * @return {Element} The link.
 */
export function BackLink( { section, label } ) {
	return (
		<Link
			component={ AdminLink }
			to={ routeOf( section ) }
			underline="hover"
			data-testid={ `qlc-gamification-${ section }-back` }
			sx={ {
				display: 'inline-flex',
				alignItems: 'center',
				gap: 0.5,
				mb: 2,
				fontSize: 13,
			} }
		>
			<ArrowBackIcon
				fontSize="small"
				sx={ ( theme ) => ( {
					transform:
						theme.direction === 'rtl' ? 'scaleX(-1)' : 'none',
				} ) }
			/>
			{ label }
		</Link>
	);
}

/**
 * One level's form.
 *
 * @param {Object}        props
 * @param {Object|null}   props.level    The level; null for a new one.
 * @param {Array<Object>} props.levels   Every level.
 * @param {() => void}    props.onChange Reloads the levels.
 * @return {Element} The form.
 */
function LevelEditor( { level, levels, onChange } ) {
	const { t, i18n } = useTranslation();
	const notify = useNotify();
	const confirm = useConfirm();
	const id = level?._id || null;
	const saved = useMemo(
		() => levelForm( level, levels ),
		[ level, levels ]
	);
	const savedTranslations = useMemo(
		() => translationsForm( 'level', level?.translations ),
		[ level ]
	);
	const [ form, setForm ] = useState( saved );
	const [ translations, setTranslations ] = useState( savedTranslations );
	const [ submitted, setSubmitted ] = useState( false );
	const [ saving, setSaving ] = useState( false );
	const dirty =
		! sameForm( form, saved ) ||
		! sameForm( translations, savedTranslations );
	const errors = submitted ? levelErrors( form, levels, id ) : {};
	const translationErrors = submitted
		? translationsErrors( 'level', translations )
		: {};

	useUnsavedGuard( dirty );

	const set = ( field ) => ( event ) =>
		setForm( ( prev ) => ( { ...prev, [ field ]: event.target.value } ) );

	const save = async () => {
		setSubmitted( true );
		if (
			Object.keys( levelErrors( form, levels, id ) ).length ||
			Object.keys( translationsErrors( 'level', translations ) ).length
		) {
			return;
		}
		setSaving( true );
		try {
			const stored = await saveLevel( {
				...levelBody( form, id ),
				translations: translationsBody( 'level', translations ),
			} );
			setForm( levelForm( stored ) );
			setTranslations( translationsForm( 'level', stored.translations ) );
			setSubmitted( false );
			notify( t( 'gamification.levels.saved' ), 'success' );
			await onChange();
			if ( ! id ) {
				navigate( routeOf( 'levels', { level: stored._id } ), {
					replace: true,
					force: true,
				} );
			}
		} catch ( error ) {
			notify(
				failureText( error, t( 'gamification.save_error' ) ),
				'error'
			);
		} finally {
			setSaving( false );
		}
	};

	const remove = async () => {
		const sure = await confirm( {
			title: t( 'gamification.levels.delete_title' ),
			text: t( 'gamification.levels.delete_text', { name: level.name } ),
			confirmText: t( 'gamification.delete' ),
			cancelText: t( 'client.cancel' ),
			tone: 'danger',
		} );
		if ( ! sure ) {
			return;
		}
		setSaving( true );
		try {
			await deleteLevel( id );
			notify( t( 'gamification.levels.deleted' ), 'success' );
			await onChange();
			navigate( routeOf( 'levels' ), { force: true } );
		} catch ( error ) {
			notify(
				failureText( error, t( 'gamification.save_error' ) ),
				'error'
			);
			setSaving( false );
		}
	};

	const message = ( field, args ) =>
		errors[ field ] ? t( errors[ field ], args ) : undefined;
	const number = new Intl.NumberFormat( i18n.language );

	return (
		<Box data-testid="qlc-gamification-level-editor">
			<BackLink
				section="levels"
				label={ t( 'gamification.levels.all' ) }
			/>
			<Typography
				variant="subtitle1"
				component="h3"
				sx={ { fontWeight: 600, mb: 1 } }
			>
				{ id
					? t( 'gamification.levels.edit', { name: level.name } )
					: t( 'gamification.levels.new' ) }
			</Typography>
			<Box sx={ { maxWidth: 560, mb: 3 } }>
				<CustomTextField
					label={ t( 'gamification.levels.name' ) }
					value={ form.name }
					onChange={ set( 'name' ) }
					required
					error={ Boolean( errors.name ) }
					helperText={ message( 'name', { max: LIMITS.levelName } ) }
					inputProps={ {
						maxLength: LIMITS.levelName,
						'data-testid': 'qlc-gamification-level-name',
					} }
				/>
				<CustomTextField
					label={ t( 'gamification.levels.min_points' ) }
					value={ form.minPoints }
					onChange={ set( 'minPoints' ) }
					required
					error={ Boolean( errors.minPoints ) }
					helperText={
						message( 'minPoints' ) ||
						t( 'gamification.levels.min_points_help' )
					}
					inputProps={ {
						inputMode: 'numeric',
						dir: 'ltr',
						'data-testid': 'qlc-gamification-level-points',
					} }
				/>
				<CustomTextField
					label={ t( 'gamification.levels.description' ) }
					value={ form.description }
					onChange={ set( 'description' ) }
					multiline
					minRows={ 2 }
					error={ Boolean( errors.description ) }
					helperText={ message( 'description', {
						max: LIMITS.levelDescription,
					} ) }
					inputProps={ {
						maxLength: LIMITS.levelDescription,
						'data-testid': 'qlc-gamification-level-description',
					} }
				/>
				<CustomTextField
					label={ t( 'gamification.levels.order' ) }
					value={ form.order }
					onChange={ set( 'order' ) }
					error={ Boolean( errors.order ) }
					helperText={
						message( 'order' ) ||
						t( 'gamification.levels.order_help' )
					}
					inputProps={ { inputMode: 'numeric', dir: 'ltr' } }
				/>
				<ImageField
					label={ t( 'gamification.levels.frame' ) }
					value={ form.avatarFrameUrl }
					onChange={ ( path ) =>
						setForm( ( prev ) => ( {
							...prev,
							avatarFrameUrl: path,
						} ) )
					}
					frame="CIRCULAR"
					help={ t( 'gamification.levels.frame_help' ) }
					testId="qlc-gamification-level-frame"
				/>
				<TranslationsField
					kind="level"
					base={ { name: form.name, description: form.description } }
					value={ translations }
					onChange={ setTranslations }
					errors={ translationErrors }
					labels={ {
						name: t( 'gamification.levels.name' ),
						description: t( 'gamification.levels.description' ),
					} }
					disabled={ saving }
				/>
			</Box>
			<Typography variant="body2" color="text.secondary" sx={ { mb: 2 } }>
				{ t( 'gamification.levels.relevel_help', {
					example: number.format( 1000 ),
				} ) }
			</Typography>
			<SaveBar
				dirty={ dirty }
				saving={ saving }
				onSave={ save }
				onCancel={ () => {
					setForm( saved );
					setTranslations( savedTranslations );
					setSubmitted( false );
				} }
				testId="qlc-gamification-level"
			>
				{ id && (
					<Button
						color="error"
						onClick={ remove }
						disabled={ saving }
						data-testid="qlc-gamification-level-delete"
					>
						{ t( 'gamification.delete' ) }
					</Button>
				) }
			</SaveBar>
		</Box>
	);
}

/**
 * @param {Object}           props
 * @param {string|undefined} props.item The `level` parameter: a level's `_id`, `new`, or none for the list.
 * @return {Element} The section.
 */
export default function LevelsSection( { item } ) {
	const { t, i18n } = useTranslation();
	const [ levels, setLevels ] = useState( null );
	const [ loadError, setLoadError ] = useState( '' );

	const load = useCallback( async () => {
		try {
			setLevels( await getLevels() );
			setLoadError( '' );
		} catch ( error ) {
			setLoadError(
				failureText( error, t( 'gamification.load_error' ) )
			);
		}
	}, [ t ] );

	useEffect( () => {
		load();
	}, [ load ] );

	if ( loadError ) {
		return (
			<Alert
				severity="error"
				action={
					<Button color="inherit" size="small" onClick={ load }>
						{ t( 'admin.reload' ) }
					</Button>
				}
			>
				{ loadError }
			</Alert>
		);
	}
	if ( ! levels ) {
		return <CircularProgress />;
	}

	if ( item ) {
		const level =
			item === NEW
				? null
				: levels.find( ( entry ) => entry._id === item );
		if ( item !== NEW && ! level ) {
			return (
				<>
					<BackLink
						section="levels"
						label={ t( 'gamification.levels.all' ) }
					/>
					<Alert severity="warning">
						{ t( 'gamification.levels.missing' ) }
					</Alert>
				</>
			);
		}
		return (
			<LevelEditor
				key={ item }
				level={ level }
				levels={ levels }
				onChange={ load }
			/>
		);
	}

	const number = new Intl.NumberFormat( i18n.language );
	return (
		<Box data-testid="qlc-gamification-levels">
			<Box
				sx={ {
					display: 'flex',
					alignItems: 'flex-start',
					justifyContent: 'space-between',
					flexWrap: 'wrap',
					gap: 2,
					mb: 2,
				} }
			>
				<Typography
					variant="body2"
					color="text.secondary"
					sx={ { flex: '1 1 320px' } }
				>
					{ t( 'gamification.levels.help' ) }
				</Typography>
				<Button
					variant="contained"
					component={ AdminLink }
					to={ routeOf( 'levels', { level: NEW } ) }
					startIcon={ <AddIcon /> }
					data-testid="qlc-gamification-level-add"
				>
					{ t( 'gamification.levels.add' ) }
				</Button>
			</Box>
			{ levels.length === 0 ? (
				<Alert severity="info">
					{ t( 'gamification.levels.none' ) }
				</Alert>
			) : (
				<TableContainer>
					<Table
						size="small"
						aria-labelledby="qlc-gamification-heading"
					>
						<TableHead>
							<TableRow>
								<TableCell>
									{ t( 'gamification.levels.name' ) }
								</TableCell>
								<TableCell>
									{ t( 'gamification.levels.min_points' ) }
								</TableCell>
								<TableCell>
									{ t( 'gamification.levels.description' ) }
								</TableCell>
							</TableRow>
						</TableHead>
						<TableBody>
							{ levels.map( ( level ) => (
								<TableRow
									key={ level._id }
									hover
									data-testid="qlc-gamification-level"
									data-name={ level.name }
								>
									<TableCell component="th" scope="row">
										<Link
											component={ AdminLink }
											to={ routeOf( 'levels', {
												level: level._id,
											} ) }
											underline="hover"
											sx={ { fontWeight: 600 } }
										>
											{ level.name }
										</Link>
									</TableCell>
									<TableCell>
										{ number.format( level.minPoints ) }
									</TableCell>
									<TableCell
										sx={ { color: 'text.secondary' } }
									>
										{ level.description || '' }
									</TableCell>
								</TableRow>
							) ) }
						</TableBody>
					</Table>
				</TableContainer>
			) }
		</Box>
	);
}
