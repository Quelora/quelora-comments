/**
 * Gamification → Members (specs/gamification.md §6.7–§6.10): a member picked by name (the Profiles tab's search,
 * `GET /client/users`), then the member's level, XP, coins and streak, a coin adjustment, a level assignment, and the
 * ledger, newest first. `member=<author>` in the URL opens a member. Takes the place of the cloud dashboard's Users
 * tab and its dialogs.
 *
 * An adjustment changes coins only, either way, and the balance may go negative (§6.8); an assignment moves the
 * member's XP into the level's range with one ledger row, so the level follows from the points (§6.9). Both apply at
 * once, after a confirmation: there is nothing to save.
 *
 * SPDX-License-Identifier: MIT
 */
import { useCallback, useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Alert,
	Autocomplete,
	Avatar,
	Box,
	Button,
	CircularProgress,
	LinearProgress,
	MenuItem,
	Paper,
	Table,
	TableBody,
	TableCell,
	TableContainer,
	TableHead,
	TablePagination,
	TableRow,
	TextField,
	Typography,
} from '@mui/material';
import {
	adjustCoins,
	assignLevel,
	getLedger,
	getLevels,
	getMemberStatus,
} from '../../api/gamification';
import { getUsersByClient } from '../../api/users';
import useDebounce from '../../hooks/useDebounce';
import { useConfirm } from '../../platform/notify/useConfirm';
import { useNotify } from '../../platform/notify/useNotify';
import { navigate } from '../../platform/router/navigate';
import CustomTextField from '../Common/CustomTextField';
import { failureText } from '../Moderation/moderationText';
import { cleanTextInput } from '../User/userList';
import {
	adjustmentErrors,
	LIMITS,
	parseInteger,
	pointsAfterAssignment,
	routeOf,
} from './gamification';

/** Ledger rows per page. */
const PAGE_SIZE = 20;

/**
 * The member search.
 *
 * @param {Object}                   props
 * @param {(member: Object) => void} props.onPick Receives the picked member (`author`, `name`, `picture`).
 * @return {Element} The search.
 */
function MemberPicker( { onPick } ) {
	const { t } = useTranslation();
	const [ input, setInput ] = useState( '' );
	const [ options, setOptions ] = useState( [] );
	const [ loading, setLoading ] = useState( false );
	const search = useDebounce( cleanTextInput( input ), 300 );

	useEffect( () => {
		let current = true;
		setLoading( true );
		getUsersByClient( null, {
			search,
			limit: 10,
			sort: 'name',
			order: 'asc',
		} )
			.then(
				( answer ) => current && setOptions( answer.data?.users || [] )
			)
			.catch( () => current && setOptions( [] ) )
			.finally( () => current && setLoading( false ) );
		return () => {
			current = false;
		};
	}, [ search ] );

	return (
		<Autocomplete
			options={ options }
			loading={ loading }
			filterOptions={ ( items ) => items }
			getOptionLabel={ ( option ) => option.name || option.author }
			isOptionEqualToValue={ ( a, b ) => a.author === b.author }
			onInputChange={ ( event, value ) => setInput( value ) }
			onChange={ ( event, value ) => value && onPick( value ) }
			noOptionsText={ t( 'gamification.members.no_match' ) }
			loadingText={ t( 'common.loading' ) }
			renderOption={ ( props, option ) => {
				const { key, ...rest } = props;
				return (
					<Box
						component="li"
						key={ key }
						{ ...rest }
						sx={ { display: 'flex', gap: 1, alignItems: 'center' } }
					>
						<Avatar
							src={ option.picture || undefined }
							alt=""
							sx={ { width: 24, height: 24 } }
						/>
						<span>{ option.name || option.author }</span>
					</Box>
				);
			} }
			renderInput={ ( params ) => (
				<TextField
					{ ...params }
					label={ t( 'gamification.members.search' ) }
					helperText={ t( 'gamification.members.search_help' ) }
					inputProps={ {
						...params.inputProps,
						'data-testid': 'qlc-gamification-member-search',
					} }
				/>
			) }
			sx={ { maxWidth: 480, mb: 3 } }
		/>
	);
}

/**
 * A figure of the member's state.
 *
 * @param {Object} props
 * @param {string} props.label    The label.
 * @param {string} props.value    The value.
 * @param {string} [props.testId]
 * @return {Element} The figure.
 */
function Figure( { label, value, testId } ) {
	return (
		<Box>
			<Typography
				variant="caption"
				color="text.secondary"
				component="div"
			>
				{ label }
			</Typography>
			<Typography variant="h6" component="p" data-testid={ testId }>
				{ value }
			</Typography>
		</Box>
	);
}

/**
 * The member's state.
 *
 * @param {Object} props
 * @param {Object} props.status The state (§5.2).
 * @param {string} props.name   The member's name.
 * @return {Element} The state.
 */
function StatusCard( { status, name } ) {
	const { t, i18n } = useTranslation();
	const number = new Intl.NumberFormat( i18n.language );
	const currency = status.currency || {};
	return (
		<Paper
			variant="outlined"
			sx={ { p: 2, mb: 3 } }
			data-testid="qlc-gamification-member-status"
		>
			<Typography
				variant="subtitle1"
				component="h3"
				sx={ { fontWeight: 600, mb: 1 } }
			>
				{ name }
			</Typography>
			<Box
				sx={ {
					display: 'grid',
					gridTemplateColumns:
						'repeat(auto-fill, minmax(150px, 1fr))',
					gap: 2,
					mb: 2,
				} }
			>
				<Figure
					label={ t( 'gamification.members.level' ) }
					value={ status.level?.name || '—' }
					testId="qlc-gamification-member-level"
				/>
				<Figure
					label={ t( 'gamification.members.xp' ) }
					value={ number.format( status.lifetimePoints || 0 ) }
					testId="qlc-gamification-member-xp"
				/>
				<Figure
					label={ t( 'gamification.members.monthly_xp' ) }
					value={ number.format( status.monthlyPoints || 0 ) }
				/>
				<Figure
					label={ currency.name || t( 'gamification.coins' ) }
					value={ `${ number.format( status.walletBalance || 0 ) } ${
						currency.symbol || ''
					}`.trim() }
					testId="qlc-gamification-member-coins"
				/>
				<Figure
					label={ t( 'gamification.members.streak' ) }
					value={ number.format( status.streak || 0 ) }
				/>
			</Box>
			{ status.nextLevel ? (
				<Box>
					<Typography
						variant="body2"
						id="qlc-gamification-member-progress"
						sx={ { mb: 0.5 } }
					>
						{ t( 'gamification.members.progress', {
							percent: number.format( status.progress || 0 ),
							level: status.nextLevel.name,
							points: number.format( status.nextLevel.minPoints ),
						} ) }
					</Typography>
					<LinearProgress
						variant="determinate"
						value={ Math.max(
							0,
							Math.min( 100, status.progress || 0 )
						) }
						aria-labelledby="qlc-gamification-member-progress"
					/>
				</Box>
			) : (
				<Typography variant="body2" color="text.secondary">
					{ status.level
						? t( 'gamification.members.top_level' )
						: t( 'gamification.members.no_level' ) }
				</Typography>
			) }
		</Paper>
	);
}

/**
 * Adds or takes coins.
 *
 * @param {Object}     props
 * @param {string}     props.author   The member.
 * @param {string}     props.name     The member's name.
 * @param {Object}     props.currency The currency.
 * @param {() => void} props.onDone   Reloads the member.
 * @return {Element} The form.
 */
function AdjustCoins( { author, name, currency, onDone } ) {
	const { t, i18n } = useTranslation();
	const notify = useNotify();
	const confirm = useConfirm();
	const [ form, setForm ] = useState( { amount: '', description: '' } );
	const [ submitted, setSubmitted ] = useState( false );
	const [ busy, setBusy ] = useState( false );
	const errors = submitted ? adjustmentErrors( form ) : {};

	const apply = async ( event ) => {
		event.preventDefault();
		setSubmitted( true );
		if ( Object.keys( adjustmentErrors( form ) ).length ) {
			return;
		}
		const amount = parseInteger(
			form.amount,
			-LIMITS.adjustment,
			LIMITS.adjustment
		);
		const number = new Intl.NumberFormat( i18n.language, {
			signDisplay: 'always',
		} );
		const sure = await confirm( {
			title: t( 'gamification.members.adjust_title' ),
			text: t( 'gamification.members.adjust_confirm', {
				amount: `${ number.format( amount ) } ${ currency.symbol || '' }`.trim(),
				name,
			} ),
			confirmText: t( 'gamification.members.adjust_apply' ),
			cancelText: t( 'client.cancel' ),
		} );
		if ( ! sure ) {
			return;
		}
		setBusy( true );
		try {
			await adjustCoins( author, amount, form.description.trim() );
			notify( t( 'gamification.members.adjusted' ), 'success' );
			setForm( { amount: '', description: '' } );
			setSubmitted( false );
			onDone();
		} catch ( error ) {
			notify(
				failureText( error, t( 'gamification.save_error' ) ),
				'error'
			);
		} finally {
			setBusy( false );
		}
	};

	return (
		<Box
			component="form"
			onSubmit={ apply }
			aria-labelledby="qlc-gamification-adjust-title"
			data-testid="qlc-gamification-adjust"
		>
			<Typography
				variant="subtitle2"
				component="h3"
				id="qlc-gamification-adjust-title"
			>
				{ t( 'gamification.members.adjust_title' ) }
			</Typography>
			<Typography variant="caption" color="text.secondary" component="p">
				{ t( 'gamification.members.adjust_help' ) }
			</Typography>
			<CustomTextField
				label={ t( 'gamification.members.amount' ) }
				value={ form.amount }
				onChange={ ( event ) =>
					setForm( ( prev ) => ( {
						...prev,
						amount: event.target.value,
					} ) )
				}
				error={ Boolean( errors.amount ) }
				helperText={
					errors.amount
						? t( errors.amount )
						: t( 'gamification.members.amount_help' )
				}
				inputProps={ {
					inputMode: 'numeric',
					dir: 'ltr',
					'data-testid': 'qlc-gamification-adjust-amount',
				} }
			/>
			<CustomTextField
				label={ t( 'gamification.members.reason' ) }
				value={ form.description }
				onChange={ ( event ) =>
					setForm( ( prev ) => ( {
						...prev,
						description: event.target.value,
					} ) )
				}
				error={ Boolean( errors.description ) }
				helperText={
					errors.description
						? t( errors.description, {
								max: LIMITS.adjustmentDescription,
							} )
						: undefined
				}
				inputProps={ {
					maxLength: LIMITS.adjustmentDescription,
					'data-testid': 'qlc-gamification-adjust-reason',
				} }
			/>
			<Button
				type="submit"
				variant="contained"
				disabled={ busy }
				sx={ { mt: 1 } }
				data-testid="qlc-gamification-adjust-apply"
			>
				{ t( 'gamification.members.adjust_apply' ) }
			</Button>
		</Box>
	);
}

/**
 * Moves the member into a level.
 *
 * @param {Object}        props
 * @param {string}        props.author The member.
 * @param {string}        props.name   The member's name.
 * @param {number}        props.points The member's XP.
 * @param {Array<Object>} props.levels Every level.
 * @param {() => void}    props.onDone Reloads the member.
 * @return {Element} The form.
 */
function AssignLevel( { author, name, points, levels, onDone } ) {
	const { t, i18n } = useTranslation();
	const notify = useNotify();
	const confirm = useConfirm();
	const [ levelId, setLevelId ] = useState( '' );
	const [ reason, setReason ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const number = new Intl.NumberFormat( i18n.language );
	const level = levels.find( ( entry ) => entry._id === levelId );
	const after = level
		? pointsAfterAssignment( points, level, levels )
		: points;

	const apply = async ( event ) => {
		event.preventDefault();
		if ( ! level ) {
			return;
		}
		const sure = await confirm( {
			title: t( 'gamification.members.assign_title' ),
			text: t( 'gamification.members.assign_confirm', {
				name,
				level: level.name,
				points: number.format( after ),
			} ),
			confirmText: t( 'gamification.members.assign_apply' ),
			cancelText: t( 'client.cancel' ),
		} );
		if ( ! sure ) {
			return;
		}
		setBusy( true );
		try {
			await assignLevel( author, levelId, reason.trim() );
			notify( t( 'gamification.members.assigned' ), 'success' );
			setLevelId( '' );
			setReason( '' );
			onDone();
		} catch ( error ) {
			notify(
				failureText( error, t( 'gamification.save_error' ) ),
				'error'
			);
		} finally {
			setBusy( false );
		}
	};

	return (
		<Box
			component="form"
			onSubmit={ apply }
			aria-labelledby="qlc-gamification-assign-title"
			data-testid="qlc-gamification-assign"
		>
			<Typography
				variant="subtitle2"
				component="h3"
				id="qlc-gamification-assign-title"
			>
				{ t( 'gamification.members.assign_title' ) }
			</Typography>
			<Typography variant="caption" color="text.secondary" component="p">
				{ t( 'gamification.members.assign_help' ) }
			</Typography>
			<CustomTextField
				select
				label={ t( 'gamification.members.level' ) }
				value={ levelId }
				onChange={ ( event ) => setLevelId( event.target.value ) }
				helperText={
					level
						? t( 'gamification.members.assign_preview', {
								points: number.format( after ),
							} )
						: undefined
				}
				SelectProps={ {
					SelectDisplayProps: {
						'data-testid': 'qlc-gamification-assign-level',
					},
				} }
			>
				{ levels.map( ( entry ) => (
					<MenuItem key={ entry._id } value={ entry._id }>
						{ entry.name } ({ number.format( entry.minPoints ) } XP)
					</MenuItem>
				) ) }
			</CustomTextField>
			<CustomTextField
				label={ t( 'gamification.members.reason' ) }
				value={ reason }
				onChange={ ( event ) => setReason( event.target.value ) }
				inputProps={ { maxLength: LIMITS.reason } }
			/>
			<Button
				type="submit"
				variant="contained"
				disabled={ busy || ! level }
				sx={ { mt: 1 } }
				data-testid="qlc-gamification-assign-apply"
			>
				{ t( 'gamification.members.assign_apply' ) }
			</Button>
		</Box>
	);
}

/**
 * The member's ledger.
 *
 * @param {Object}                 props
 * @param {Object|null}            props.ledger The page (`data`, `pagination`).
 * @param {number}                 props.page   The page, from 1.
 * @param {(page: number) => void} props.onPage Opens a page.
 * @return {Element} The table.
 */
function Ledger( { ledger, page, onPage } ) {
	const { t, i18n } = useTranslation();
	const number = new Intl.NumberFormat( i18n.language, {
		signDisplay: 'exceptZero',
	} );
	const dates = new Intl.DateTimeFormat( i18n.language, {
		dateStyle: 'medium',
		timeStyle: 'short',
	} );
	const source = ( value ) =>
		t( `gamification.actions.${ value }`, {
			defaultValue: t( `gamification.ledger.sources.${ value }`, {
				defaultValue: value,
			} ),
		} );

	return (
		<Box data-testid="qlc-gamification-ledger">
			<Typography
				variant="subtitle1"
				component="h3"
				id="qlc-gamification-ledger-title"
				sx={ { fontWeight: 600, mb: 1 } }
			>
				{ t( 'gamification.ledger.title' ) }
			</Typography>
			{ ! ledger && <CircularProgress size={ 24 } /> }
			{ ledger && ledger.data.length === 0 && (
				<Typography variant="body2" color="text.secondary">
					{ t( 'gamification.ledger.empty' ) }
				</Typography>
			) }
			{ ledger && ledger.data.length > 0 && (
				<>
					<TableContainer>
						<Table
							size="small"
							aria-labelledby="qlc-gamification-ledger-title"
						>
							<TableHead>
								<TableRow>
									<TableCell>
										{ t( 'gamification.ledger.date' ) }
									</TableCell>
									<TableCell>
										{ t( 'gamification.ledger.type' ) }
									</TableCell>
									<TableCell>
										{ t( 'gamification.ledger.source' ) }
									</TableCell>
									<TableCell>
										{ t(
											'gamification.ledger.description'
										) }
									</TableCell>
									<TableCell align="right">
										{ t( 'gamification.rules.coins' ) }
									</TableCell>
									<TableCell align="right">
										{ t( 'gamification.rules.xp' ) }
									</TableCell>
								</TableRow>
							</TableHead>
							<TableBody>
								{ ledger.data.map( ( row ) => (
									<TableRow
										key={ row._id }
										data-testid="qlc-gamification-ledger-row"
										data-type={ row.type }
									>
										<TableCell
											sx={ { whiteSpace: 'nowrap' } }
										>
											{ row.created_at
												? dates.format(
														new Date(
															row.created_at
														)
													)
												: '' }
										</TableCell>
										<TableCell>
											{ t(
												`gamification.ledger.types.${ row.type }`,
												{
													defaultValue: row.type,
												}
											) }
										</TableCell>
										<TableCell>
											{ source( row.source ) }
										</TableCell>
										<TableCell
											sx={ {
												color: 'text.secondary',
												overflowWrap: 'anywhere',
											} }
										>
											{ row.description || '' }
										</TableCell>
										<TableCell
											align="right"
											data-testid="qlc-gamification-ledger-coins"
										>
											{ row.amount
												? number.format( row.amount )
												: '' }
										</TableCell>
										<TableCell align="right">
											{ row.xpAmount
												? number.format( row.xpAmount )
												: '' }
										</TableCell>
									</TableRow>
								) ) }
							</TableBody>
						</Table>
					</TableContainer>
					<TablePagination
						component="div"
						count={ ledger.pagination?.total || 0 }
						page={ page - 1 }
						rowsPerPage={ PAGE_SIZE }
						rowsPerPageOptions={ [] }
						onPageChange={ ( event, next ) => onPage( next + 1 ) }
						labelDisplayedRows={ ( { from, to, count } ) =>
							t( 'common.displayedRows', { from, to, count } )
						}
						getItemAriaLabel={ ( type ) =>
							t( `gamification.ledger.page_${ type }` )
						}
					/>
				</>
			) }
		</Box>
	);
}

/**
 * @param {Object}           props
 * @param {string|undefined} props.member The `member` parameter: an `author` id.
 * @return {Element} The section.
 */
export default function MembersSection( { member } ) {
	const { t } = useTranslation();
	const [ picked, setPicked ] = useState( null );
	const [ status, setStatus ] = useState( null );
	const [ ledger, setLedger ] = useState( null );
	const [ levels, setLevels ] = useState( [] );
	const [ page, setPage ] = useState( 1 );
	const [ error, setError ] = useState( '' );
	const [ reload, setReload ] = useState( 0 );

	useEffect( () => {
		getLevels()
			.then( setLevels )
			.catch( () => setLevels( [] ) );
	}, [] );

	useEffect( () => {
		setPage( 1 );
		setStatus( null );
		setLedger( null );
		setError( '' );
	}, [ member ] );

	useEffect( () => {
		if ( ! member ) {
			return undefined;
		}
		let current = true;
		Promise.all( [
			getMemberStatus( member ),
			getLedger( member, page, PAGE_SIZE ),
		] )
			.then( ( [ state, rows ] ) => {
				if ( current ) {
					setStatus( state );
					setLedger( rows );
				}
			} )
			.catch( ( failure ) => {
				if ( current ) {
					setError(
						failureText( failure, t( 'gamification.load_error' ) )
					);
				}
			} );
		return () => {
			current = false;
		};
	}, [ member, page, reload, t ] );

	const refresh = useCallback( () => {
		setPage( 1 );
		setReload( ( count ) => count + 1 );
	}, [] );

	const name =
		( picked?.author === member && picked?.name ) ||
		ledger?.data?.[ 0 ]?.profile_id?.name ||
		member;

	return (
		<Box data-testid="qlc-gamification-members">
			<Typography variant="body2" color="text.secondary" sx={ { mb: 2 } }>
				{ t( 'gamification.members.help' ) }
			</Typography>
			<MemberPicker
				onPick={ ( value ) => {
					setPicked( value );
					navigate( routeOf( 'members', { member: value.author } ) );
				} }
			/>
			{ member && error && <Alert severity="error">{ error }</Alert> }
			{ member && ! error && ! status && <CircularProgress /> }
			{ member && status && (
				<>
					<StatusCard status={ status } name={ name } />
					<Box
						sx={ {
							display: 'grid',
							gridTemplateColumns: {
								xs: 'minmax(0, 1fr)',
								md: 'repeat(2, minmax(0, 1fr))',
							},
							gap: 3,
							mb: 3,
						} }
					>
						<AdjustCoins
							author={ member }
							name={ name }
							currency={ status.currency || {} }
							onDone={ refresh }
						/>
						<AssignLevel
							author={ member }
							name={ name }
							points={ status.lifetimePoints || 0 }
							levels={ levels }
							onDone={ refresh }
						/>
					</Box>
					<Ledger
						ledger={ ledger }
						page={ page }
						onPage={ setPage }
					/>
				</>
			) }
		</Box>
	);
}
