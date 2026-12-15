/**
 * Gamification → Quests (specs/gamification.md §6.6): the quests, active ones first, and one quest's form in place of
 * the list (`quest=<_id>`, or `quest=new`), with the Save bar and a Delete button. Takes the place of the cloud
 * dashboard's Quests tab and its dialog.
 *
 * A quest counts one action type: the actions a WordPress site produces, the streak bonus excepted, and bookmarks
 * (§3.7). A changed target applies to the next claim at once; deleting a quest keeps the claims already paid as
 * history (§6.6). What the form does not show of a stored quest (its metadata filter, reputation and quality check,
 * stored only) is sent back as stored. Its title and description can be given in the widget's languages (task 7.10,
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
	Chip,
	CircularProgress,
	FormControlLabel,
	Link,
	MenuItem,
	Switch,
	Table,
	TableBody,
	TableCell,
	TableContainer,
	TableHead,
	TableRow,
	Typography,
} from '@mui/material';
import { Add as AddIcon } from '@mui/icons-material';
import { DateTimePicker } from '@mui/x-date-pickers/DateTimePicker';
import { deleteQuest, getQuests, saveQuest } from '../../api/gamification';
import useUnsavedGuard from '../../hooks/useUnsavedGuard';
import DatesProvider from '../../platform/dates/DatesProvider';
import { useConfirm } from '../../platform/notify/useConfirm';
import { useNotify } from '../../platform/notify/useNotify';
import AdminLink from '../../platform/router/AdminLink';
import { navigate } from '../../platform/router/navigate';
import CustomTextField from '../Common/CustomTextField';
import SaveBar from '../Common/SaveBar';
import { failureText } from '../Moderation/moderationText';
import {
	FREQUENCIES,
	LIMITS,
	QUEST_ACTION_TYPES,
	questBody,
	questErrors,
	questForm,
	routeOf,
	sameForm,
	translationsBody,
	translationsErrors,
	translationsForm,
} from './gamification';
import { BackLink } from './LevelsSection';
import TranslationsField from './TranslationsField';

/** The `quest` parameter of a new quest. */
const NEW = 'new';

/**
 * An optional date and time.
 *
 * @param {Object}            props
 * @param {string}            props.label    The label.
 * @param {string}            props.value    ISO text, or ''.
 * @param {(v: string)=>void} props.onChange Receives ISO text, or ''.
 * @param {string}            [props.error]  The error, if any.
 * @param {string}            props.help     The helper text.
 * @param {string}            props.testId   `data-testid` of the input.
 * @return {Element} The picker.
 */
function DateField( { label, value, onChange, error, help, testId } ) {
	const date = value ? new Date( value ) : null;
	return (
		<DateTimePicker
			label={ label }
			value={ date && ! Number.isNaN( date.getTime() ) ? date : null }
			onChange={ ( next ) =>
				onChange(
					next && ! Number.isNaN( next.getTime() )
						? next.toISOString()
						: ''
				)
			}
			slotProps={ {
				field: { clearable: true },
				textField: {
					fullWidth: true,
					margin: 'normal',
					error: Boolean( error ),
					helperText: error || help,
					inputProps: { 'data-testid': testId },
				},
			} }
		/>
	);
}

/**
 * One quest's form.
 *
 * @param {Object}      props
 * @param {Object|null} props.quest    The quest; null for a new one.
 * @param {() => void}  props.onChange Reloads the quests.
 * @return {Element} The form.
 */
function QuestEditor( { quest, onChange } ) {
	const { t } = useTranslation();
	const notify = useNotify();
	const confirm = useConfirm();
	const id = quest?._id || null;
	const saved = useMemo( () => questForm( quest ), [ quest ] );
	const savedTranslations = useMemo(
		() => translationsForm( 'quest', quest?.translations ),
		[ quest ]
	);
	const [ form, setForm ] = useState( saved );
	const [ translations, setTranslations ] = useState( savedTranslations );
	const [ submitted, setSubmitted ] = useState( false );
	const [ saving, setSaving ] = useState( false );
	const dirty =
		! sameForm( form, saved ) ||
		! sameForm( translations, savedTranslations );
	const errors = submitted ? questErrors( form ) : {};
	const translationErrors = submitted
		? translationsErrors( 'quest', translations )
		: {};

	useUnsavedGuard( dirty );

	const setValue = ( field, value ) =>
		setForm( ( prev ) => ( { ...prev, [ field ]: value } ) );
	const set = ( field ) => ( event ) => setValue( field, event.target.value );
	const message = ( field, args ) =>
		errors[ field ] ? t( errors[ field ], args ) : undefined;

	const save = async () => {
		setSubmitted( true );
		if (
			Object.keys( questErrors( form ) ).length ||
			Object.keys( translationsErrors( 'quest', translations ) ).length
		) {
			return;
		}
		setSaving( true );
		try {
			const stored = await saveQuest(
				{
					...questBody( form, quest ),
					translations: translationsBody( 'quest', translations ),
				},
				id
			);
			setForm( questForm( stored ) );
			setTranslations( translationsForm( 'quest', stored.translations ) );
			setSubmitted( false );
			notify( t( 'gamification.quests.saved' ), 'success' );
			await onChange();
			if ( ! id ) {
				navigate( routeOf( 'quests', { quest: stored._id } ), {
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
			title: t( 'gamification.quests.delete_title' ),
			text: t( 'gamification.quests.delete_text', {
				title: quest.title,
			} ),
			confirmText: t( 'gamification.delete' ),
			cancelText: t( 'client.cancel' ),
			tone: 'danger',
		} );
		if ( ! sure ) {
			return;
		}
		setSaving( true );
		try {
			await deleteQuest( id );
			notify( t( 'gamification.quests.deleted' ), 'success' );
			await onChange();
			navigate( routeOf( 'quests' ), { force: true } );
		} catch ( error ) {
			notify(
				failureText( error, t( 'gamification.save_error' ) ),
				'error'
			);
			setSaving( false );
		}
	};

	const twoColumns = {
		display: 'grid',
		gridTemplateColumns: {
			xs: 'minmax(0, 1fr)',
			sm: 'repeat(2, minmax(0, 1fr))',
		},
		columnGap: 2,
	};

	return (
		<Box data-testid="qlc-gamification-quest-editor">
			<BackLink
				section="quests"
				label={ t( 'gamification.quests.all' ) }
			/>
			<Typography
				variant="subtitle1"
				component="h3"
				sx={ { fontWeight: 600, mb: 1 } }
			>
				{ id
					? t( 'gamification.quests.edit', { title: quest.title } )
					: t( 'gamification.quests.new' ) }
			</Typography>
			<Box sx={ { maxWidth: 720, mb: 3 } }>
				<CustomTextField
					label={ t( 'gamification.quests.quest_title' ) }
					value={ form.title }
					onChange={ set( 'title' ) }
					required
					error={ Boolean( errors.title ) }
					helperText={
						message( 'title', { max: LIMITS.questTitle } ) ||
						t( 'gamification.quests.title_help' )
					}
					inputProps={ {
						maxLength: LIMITS.questTitle,
						'data-testid': 'qlc-gamification-quest-title',
					} }
				/>
				<CustomTextField
					label={ t( 'gamification.quests.description' ) }
					value={ form.description }
					onChange={ set( 'description' ) }
					multiline
					minRows={ 2 }
					error={ Boolean( errors.description ) }
					helperText={ message( 'description', {
						max: LIMITS.questDescription,
					} ) }
					inputProps={ { maxLength: LIMITS.questDescription } }
				/>
				<FormControlLabel
					sx={ { my: 1 } }
					control={
						<Switch
							checked={ form.active }
							onChange={ ( event ) =>
								setValue( 'active', event.target.checked )
							}
							slotProps={ {
								input: {
									'data-testid':
										'qlc-gamification-quest-active',
								},
							} }
						/>
					}
					label={ t( 'gamification.quests.active' ) }
				/>

				<Typography variant="subtitle2" component="h4" sx={ { mt: 2 } }>
					{ t( 'gamification.quests.goal' ) }
				</Typography>
				<Box sx={ twoColumns }>
					<CustomTextField
						select
						label={ t( 'gamification.quests.action' ) }
						value={ form.actionType }
						onChange={ set( 'actionType' ) }
						error={ Boolean( errors.actionType ) }
						helperText={ message( 'actionType' ) }
						SelectProps={ {
							SelectDisplayProps: {
								'data-testid': 'qlc-gamification-quest-action',
							},
						} }
					>
						{ QUEST_ACTION_TYPES.map( ( type ) => (
							<MenuItem key={ type } value={ type }>
								{ t( `gamification.actions.${ type }` ) }
							</MenuItem>
						) ) }
					</CustomTextField>
					<CustomTextField
						label={ t( 'gamification.quests.target' ) }
						value={ form.targetCount }
						onChange={ set( 'targetCount' ) }
						error={ Boolean( errors.targetCount ) }
						helperText={
							message( 'targetCount' ) ||
							t( 'gamification.quests.target_help' )
						}
						inputProps={ {
							inputMode: 'numeric',
							dir: 'ltr',
							'data-testid': 'qlc-gamification-quest-target',
						} }
					/>
					<CustomTextField
						select
						label={ t( 'gamification.quests.frequency' ) }
						value={ form.frequency }
						onChange={ set( 'frequency' ) }
						helperText={ t(
							`gamification.quests.frequency_help.${ form.frequency }`
						) }
					>
						{ FREQUENCIES.map( ( frequency ) => (
							<MenuItem key={ frequency } value={ frequency }>
								{ t(
									`gamification.quests.frequencies.${ frequency }`
								) }
							</MenuItem>
						) ) }
					</CustomTextField>
					<CustomTextField
						label={ t( 'gamification.quests.icon' ) }
						value={ form.icon }
						onChange={ set( 'icon' ) }
						error={ Boolean( errors.icon ) }
						helperText={
							message( 'icon' ) ||
							t( 'gamification.quests.icon_help' )
						}
						inputProps={ { dir: 'ltr', maxLength: 40 } }
					/>
				</Box>

				<Typography variant="subtitle2" component="h4" sx={ { mt: 2 } }>
					{ t( 'gamification.quests.rewards' ) }
				</Typography>
				<Box sx={ twoColumns }>
					<CustomTextField
						label={ t( 'gamification.rules.xp' ) }
						value={ form.xp }
						onChange={ set( 'xp' ) }
						error={ Boolean( errors.xp ) }
						helperText={ message( 'xp' ) }
						inputProps={ {
							inputMode: 'numeric',
							dir: 'ltr',
							'data-testid': 'qlc-gamification-quest-xp',
						} }
					/>
					<CustomTextField
						label={ t( 'gamification.rules.coins' ) }
						value={ form.coins }
						onChange={ set( 'coins' ) }
						error={ Boolean( errors.coins ) }
						helperText={ message( 'coins' ) }
						inputProps={ {
							inputMode: 'numeric',
							dir: 'ltr',
							'data-testid': 'qlc-gamification-quest-coins',
						} }
					/>
				</Box>

				<Typography variant="subtitle2" component="h4" sx={ { mt: 2 } }>
					{ t( 'gamification.quests.schedule' ) }
				</Typography>
				<DatesProvider>
					<Box sx={ twoColumns }>
						<DateField
							label={ t( 'gamification.quests.start' ) }
							value={ form.startDate }
							onChange={ ( value ) =>
								setValue( 'startDate', value )
							}
							error={ message( 'startDate' ) }
							help={ t( 'gamification.quests.start_help' ) }
							testId="qlc-gamification-quest-start"
						/>
						<DateField
							label={ t( 'gamification.quests.end' ) }
							value={ form.endDate }
							onChange={ ( value ) =>
								setValue( 'endDate', value )
							}
							error={ message( 'endDate' ) }
							help={ t( 'gamification.quests.end_help' ) }
							testId="qlc-gamification-quest-end"
						/>
					</Box>
				</DatesProvider>
				<CustomTextField
					label={ t( 'gamification.levels.order' ) }
					value={ form.order }
					onChange={ set( 'order' ) }
					error={ Boolean( errors.order ) }
					helperText={
						message( 'order' ) ||
						t( 'gamification.quests.order_help' )
					}
					inputProps={ { inputMode: 'numeric', dir: 'ltr' } }
					sx={ { maxWidth: 240 } }
				/>
				<TranslationsField
					kind="quest"
					base={ {
						title: form.title,
						description: form.description,
					} }
					value={ translations }
					onChange={ setTranslations }
					errors={ translationErrors }
					labels={ {
						title: t( 'gamification.quests.quest_title' ),
						description: t( 'gamification.quests.description' ),
					} }
					disabled={ saving }
				/>
			</Box>
			<SaveBar
				dirty={ dirty }
				saving={ saving }
				onSave={ save }
				onCancel={ () => {
					setForm( saved );
					setTranslations( savedTranslations );
					setSubmitted( false );
				} }
				testId="qlc-gamification-quest"
			>
				{ id && (
					<Button
						color="error"
						onClick={ remove }
						disabled={ saving }
						data-testid="qlc-gamification-quest-delete"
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
 * @param {string|undefined} props.item The `quest` parameter: a quest's `_id`, `new`, or none for the list.
 * @return {Element} The section.
 */
export default function QuestsSection( { item } ) {
	const { t, i18n } = useTranslation();
	const [ quests, setQuests ] = useState( null );
	const [ loadError, setLoadError ] = useState( '' );

	const load = useCallback( async () => {
		try {
			setQuests( await getQuests() );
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
	if ( ! quests ) {
		return <CircularProgress />;
	}

	if ( item ) {
		const quest =
			item === NEW
				? null
				: quests.find( ( entry ) => entry._id === item );
		if ( item !== NEW && ! quest ) {
			return (
				<>
					<BackLink
						section="quests"
						label={ t( 'gamification.quests.all' ) }
					/>
					<Alert severity="warning">
						{ t( 'gamification.quests.missing' ) }
					</Alert>
				</>
			);
		}
		return <QuestEditor key={ item } quest={ quest } onChange={ load } />;
	}

	const number = new Intl.NumberFormat( i18n.language );
	const rewards = ( quest ) =>
		[
			quest.rewards?.xp
				? t( 'gamification.quests.reward_xp', {
						value: number.format( quest.rewards.xp ),
					} )
				: '',
			quest.rewards?.coins
				? t( 'gamification.quests.reward_coins', {
						value: number.format( quest.rewards.coins ),
					} )
				: '',
		]
			.filter( Boolean )
			.join( ' · ' ) || '—';

	return (
		<Box data-testid="qlc-gamification-quests">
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
					{ t( 'gamification.quests.help' ) }
				</Typography>
				<Button
					variant="contained"
					component={ AdminLink }
					to={ routeOf( 'quests', { quest: NEW } ) }
					startIcon={ <AddIcon /> }
					data-testid="qlc-gamification-quest-add"
				>
					{ t( 'gamification.quests.add' ) }
				</Button>
			</Box>
			{ quests.length === 0 ? (
				<Alert
					severity="info"
					data-testid="qlc-gamification-quests-none"
				>
					{ t( 'gamification.quests.none' ) }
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
									{ t( 'gamification.quests.quest_title' ) }
								</TableCell>
								<TableCell>
									{ t( 'gamification.quests.goal' ) }
								</TableCell>
								<TableCell>
									{ t( 'gamification.quests.frequency' ) }
								</TableCell>
								<TableCell>
									{ t( 'gamification.quests.rewards' ) }
								</TableCell>
								<TableCell>
									{ t( 'gamification.quests.state' ) }
								</TableCell>
							</TableRow>
						</TableHead>
						<TableBody>
							{ quests.map( ( quest ) => (
								<TableRow
									key={ quest._id }
									hover
									data-testid="qlc-gamification-quest"
									data-title={ quest.title }
								>
									<TableCell component="th" scope="row">
										<Link
											component={ AdminLink }
											to={ routeOf( 'quests', {
												quest: quest._id,
											} ) }
											underline="hover"
											sx={ { fontWeight: 600 } }
										>
											{ quest.title }
										</Link>
									</TableCell>
									<TableCell>
										{ t( 'gamification.quests.goal_text', {
											target: number.format(
												quest.criteria?.targetCount ?? 1
											),
											action: t(
												`gamification.actions.${ quest.criteria?.actionType }`
											),
										} ) }
									</TableCell>
									<TableCell>
										{ t(
											`gamification.quests.frequencies.${ quest.frequency }`
										) }
									</TableCell>
									<TableCell>{ rewards( quest ) }</TableCell>
									<TableCell>
										<Chip
											size="small"
											variant="outlined"
											color={
												quest.active
													? 'success'
													: 'default'
											}
											label={
												quest.active
													? t(
															'gamification.quests.on'
														)
													: t(
															'gamification.quests.off'
														)
											}
										/>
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
