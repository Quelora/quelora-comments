/**
 * Gamification → Rules (specs/gamification.md §6.4): what each action pays in XP and coins, its daily cap and whether
 * it pays at all, edited in one table and saved together. Takes the place of the cloud dashboard's Rules tab.
 *
 * The cloud's 17 action types are all listed, as the cloud lists them, but only the 7 a WordPress site produces are
 * editable (`supported`, §3.5); the others follow in a table of their own, marked as not available, with their
 * stored values. The streak bonus is claimed once a day whatever its daily cap (§4.8), so its cap is not editable.
 *
 * SPDX-License-Identifier: MIT
 */
import { useCallback, useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Alert,
	Box,
	Button,
	Chip,
	CircularProgress,
	Switch,
	Table,
	TableBody,
	TableCell,
	TableContainer,
	TableHead,
	TableRow,
	TextField,
	Typography,
} from '@mui/material';
import { getRules, saveRule } from '../../api/gamification';
import useUnsavedGuard from '../../hooks/useUnsavedGuard';
import { useNotify } from '../../platform/notify/useNotify';
import SaveBar from '../Common/SaveBar';
import { failureText } from '../Moderation/moderationText';
import {
	changedRules,
	rulesErrors,
	rulesForm,
	sameForm,
	splitRules,
} from './gamification';

/** The rule whose daily cap is never read (§4.8). */
const STREAK = 'STREAK_BONUS';

/**
 * A number cell of the table.
 *
 * @param {Object}            props
 * @param {string}            props.value      The text.
 * @param {(v: string)=>void} props.onChange   Receives the text.
 * @param {string}            props.label      The accessible name.
 * @param {string}            [props.error]    The error, if any.
 * @param {boolean}           [props.disabled]
 * @param {string}            props.testId     `data-testid` of the input.
 * @return {Element} The field.
 */
function NumberCell( { value, onChange, label, error, disabled, testId } ) {
	return (
		<TextField
			size="small"
			value={ value }
			onChange={ ( event ) => onChange( event.target.value ) }
			error={ Boolean( error ) }
			helperText={ error || undefined }
			disabled={ disabled }
			sx={ { width: 120 } }
			inputProps={ {
				inputMode: 'numeric',
				'aria-label': label,
				'data-testid': testId,
				dir: 'ltr',
			} }
		/>
	);
}

/**
 * @return {Element} The section.
 */
export default function RulesSection() {
	const { t } = useTranslation();
	const notify = useNotify();
	const [ rules, setRules ] = useState( null );
	const [ saved, setSaved ] = useState( {} );
	const [ form, setForm ] = useState( {} );
	const [ loadError, setLoadError ] = useState( '' );
	const [ submitted, setSubmitted ] = useState( false );
	const [ saving, setSaving ] = useState( false );
	const dirty = ! sameForm( form, saved );
	const errors = submitted ? rulesErrors( form ) : {};

	useUnsavedGuard( dirty );

	const load = useCallback( async () => {
		try {
			const data = await getRules();
			setRules( data );
			setSaved( rulesForm( data ) );
			setForm( rulesForm( data ) );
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

	const change = ( type, field, value ) =>
		setForm( ( prev ) => ( {
			...prev,
			[ type ]: { ...prev[ type ], [ field ]: value },
		} ) );

	const save = async () => {
		setSubmitted( true );
		if ( Object.keys( rulesErrors( form ) ).length ) {
			return;
		}
		setSaving( true );
		try {
			// One rule per request (the route stores one); a failure stops and the table shows what was stored.
			for ( const body of changedRules( saved, form ) ) {
				await saveRule( body );
			}
			notify( t( 'gamification.rules.saved' ), 'success' );
			setSubmitted( false );
			await load();
		} catch ( error ) {
			notify(
				failureText( error, t( 'gamification.save_error' ) ),
				'error'
			);
			await load();
		} finally {
			setSaving( false );
		}
	};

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
	if ( ! rules ) {
		return <CircularProgress />;
	}

	const { supported, unsupported } = splitRules( rules );
	const actionLabel = ( type ) => t( `gamification.actions.${ type }` );
	const fieldError = ( type, field ) =>
		errors[ type ]?.[ field ] ? t( errors[ type ][ field ] ) : '';

	return (
		<Box data-testid="qlc-gamification-rules">
			<Typography variant="body2" color="text.secondary" sx={ { mb: 2 } }>
				{ t( 'gamification.rules.help' ) }
			</Typography>
			<TableContainer sx={ { mb: 1 } }>
				<Table size="small" aria-labelledby="qlc-gamification-heading">
					<TableHead>
						<TableRow>
							<TableCell>
								{ t( 'gamification.rules.action' ) }
							</TableCell>
							<TableCell>
								{ t( 'gamification.rules.xp' ) }
							</TableCell>
							<TableCell>
								{ t( 'gamification.rules.coins' ) }
							</TableCell>
							<TableCell>
								{ t( 'gamification.rules.daily_limit' ) }
							</TableCell>
							<TableCell>
								{ t( 'gamification.rules.active' ) }
							</TableCell>
						</TableRow>
					</TableHead>
					<TableBody>
						{ supported.map( ( rule ) => {
							const type = rule.actionType;
							const values = form[ type ];
							const name = actionLabel( type );
							return (
								<TableRow
									key={ type }
									data-testid="qlc-gamification-rule"
									data-action={ type }
								>
									<TableCell component="th" scope="row">
										<Typography
											variant="body2"
											sx={ { fontWeight: 600 } }
										>
											{ name }
										</Typography>
										<Typography
											variant="caption"
											color="text.secondary"
										>
											{ t(
												`gamification.rules.when.${ type }`
											) }
										</Typography>
									</TableCell>
									<TableCell>
										<NumberCell
											value={ values.xpReward }
											onChange={ ( value ) =>
												change(
													type,
													'xpReward',
													value
												)
											}
											label={ `${ name }: ${ t( 'gamification.rules.xp' ) }` }
											error={ fieldError(
												type,
												'xpReward'
											) }
											testId={ `qlc-gamification-rule-${ type }-xp` }
										/>
									</TableCell>
									<TableCell>
										<NumberCell
											value={ values.coinReward }
											onChange={ ( value ) =>
												change(
													type,
													'coinReward',
													value
												)
											}
											label={ `${ name }: ${ t( 'gamification.rules.coins' ) }` }
											error={ fieldError(
												type,
												'coinReward'
											) }
											testId={ `qlc-gamification-rule-${ type }-coins` }
										/>
									</TableCell>
									<TableCell>
										{ type === STREAK ? (
											<Typography
												variant="caption"
												color="text.secondary"
											>
												{ t(
													'gamification.rules.streak_once'
												) }
											</Typography>
										) : (
											<NumberCell
												value={ values.dailyLimit }
												onChange={ ( value ) =>
													change(
														type,
														'dailyLimit',
														value
													)
												}
												label={ `${ name }: ${ t(
													'gamification.rules.daily_limit'
												) }` }
												error={ fieldError(
													type,
													'dailyLimit'
												) }
												testId={ `qlc-gamification-rule-${ type }-limit` }
											/>
										) }
									</TableCell>
									<TableCell>
										<Switch
											checked={ values.active }
											onChange={ ( event ) =>
												change(
													type,
													'active',
													event.target.checked
												)
											}
											slotProps={ {
												input: {
													'aria-label': `${ name }: ${ t(
														'gamification.rules.active'
													) }`,
													'data-testid': `qlc-gamification-rule-${ type }-active`,
												},
											} }
										/>
									</TableCell>
								</TableRow>
							);
						} ) }
					</TableBody>
				</Table>
			</TableContainer>
			<Typography
				variant="caption"
				color="text.secondary"
				component="p"
				sx={ { mb: 3 } }
			>
				{ t( 'gamification.rules.limit_help' ) }
			</Typography>

			<Typography
				variant="subtitle1"
				component="h3"
				id="qlc-gamification-unsupported"
				sx={ { fontWeight: 600 } }
			>
				{ t( 'gamification.rules.unsupported_title' ) }
			</Typography>
			<Typography variant="body2" color="text.secondary" sx={ { mb: 1 } }>
				{ t( 'gamification.rules.unsupported_help' ) }
			</Typography>
			<TableContainer sx={ { mb: 3 } }>
				<Table
					size="small"
					aria-labelledby="qlc-gamification-unsupported"
					data-testid="qlc-gamification-unsupported"
				>
					<TableHead>
						<TableRow>
							<TableCell>
								{ t( 'gamification.rules.action' ) }
							</TableCell>
							<TableCell>
								{ t( 'gamification.rules.xp' ) }
							</TableCell>
							<TableCell>
								{ t( 'gamification.rules.coins' ) }
							</TableCell>
							<TableCell>
								{ t( 'gamification.rules.state' ) }
							</TableCell>
						</TableRow>
					</TableHead>
					<TableBody>
						{ unsupported.map( ( rule ) => (
							<TableRow
								key={ rule.actionType }
								data-testid="qlc-gamification-rule-unsupported"
								data-action={ rule.actionType }
								sx={ { color: 'text.secondary' } }
							>
								<TableCell component="th" scope="row">
									{ actionLabel( rule.actionType ) }
								</TableCell>
								<TableCell>{ rule.xpReward }</TableCell>
								<TableCell>{ rule.coinReward }</TableCell>
								<TableCell>
									<Chip
										size="small"
										variant="outlined"
										label={ t(
											'gamification.rules.not_supported'
										) }
									/>
								</TableCell>
							</TableRow>
						) ) }
					</TableBody>
				</Table>
			</TableContainer>

			<SaveBar
				dirty={ dirty }
				saving={ saving }
				onSave={ save }
				onCancel={ () => {
					setForm( saved );
					setSubmitted( false );
				} }
				testId="qlc-gamification-rules"
			/>
		</Box>
	);
}
