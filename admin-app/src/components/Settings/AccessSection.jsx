/**
 * Settings → Access protection (task 6.9, decision D140): the read limits of anonymous comment reads and the block
 * list of the public API. Plugin addition, not ported.
 *
 * Like "Delete all data on uninstall", it is not part of the settings form: the limits save with their own button and
 * each entry is added or removed at once through the section's routes (`/settings/access`), so the bar's Save and
 * Cancel never change them. The screen shows where the counts live and the address the site sees for the
 * administrator, and warns before an entry that covers it is added.
 *
 * SPDX-License-Identifier: MIT
 */
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Alert,
	Box,
	Button,
	IconButton,
	Stack,
	Table,
	TableBody,
	TableCell,
	TableContainer,
	TableHead,
	TableRow,
	TextField,
	Tooltip,
	Typography,
} from '@mui/material';
import { DeleteOutline as RemoveIcon } from '@mui/icons-material';
import {
	addBlockEntry,
	fetchAccess,
	removeBlockEntry,
	saveReadLimits,
} from '../../api/access';
import { useConfirm } from '../../platform/notify/useConfirm';
import { useNotify } from '../../platform/notify/useNotify';
import { blockCovers, limitError } from './accessRules';

/**
 * The failure's text: the API's message when it has one.
 *
 * @param {Object} failure The rejected request.
 * @return {string} The text.
 */
function detailOf( failure ) {
	return failure?.response?.data?.error || failure?.message || '';
}

/**
 * The read limits' fields and their Save button.
 *
 * @param {Object}                 props
 * @param {Object}                 props.state   The section's state.
 * @param {function(Object): void} props.onSaved Receives the new state.
 * @return {Element} The fields.
 */
function ReadLimits( { state, onSaved } ) {
	const { t } = useTranslation();
	const notify = useNotify();
	const [ perMinute, setPerMinute ] = useState(
		String( state.readLimits.perMinute )
	);
	const [ perHour, setPerHour ] = useState(
		String( state.readLimits.perHour )
	);
	const [ busy, setBusy ] = useState( false );
	const minuteError = limitError( perMinute );
	const hourError = limitError( perHour );
	const changed =
		perMinute !== String( state.readLimits.perMinute ) ||
		perHour !== String( state.readLimits.perHour );

	const save = async () => {
		setBusy( true );
		try {
			const next = await saveReadLimits( {
				perMinute: Number( perMinute ),
				perHour: Number( perHour ),
			} );
			onSaved( next );
			notify( t( 'admin.settings.access_limits_saved' ), 'success' );
		} catch ( failure ) {
			notify(
				t( 'admin.settings.access_error', {
					detail: detailOf( failure ),
				} ),
				'error'
			);
		} finally {
			setBusy( false );
		}
	};

	const field = ( key, value, setValue, error, label ) => (
		<TextField
			label={ label }
			value={ value }
			onChange={ ( e ) => setValue( e.target.value.trim() ) }
			error={ Boolean( error ) }
			helperText={
				error ? t( 'admin.settings.access_limit_invalid' ) : ' '
			}
			size="small"
			inputMode="numeric"
			slotProps={ {
				htmlInput: {
					'data-testid': `qlc-access-${ key }`,
					inputMode: 'numeric',
				},
			} }
			sx={ { width: 220 } }
		/>
	);

	return (
		<Box data-testid="qlc-access-limits">
			<Typography variant="subtitle1" component="h3">
				{ t( 'admin.settings.access_limits_title' ) }
			</Typography>
			<Typography variant="body2" color="textSecondary" sx={ { mb: 2 } }>
				{ t( 'admin.settings.access_limits_help', {
					perMinute: state.defaults.perMinute,
					perHour: state.defaults.perHour,
				} ) }
			</Typography>
			<Stack direction={ { xs: 'column', sm: 'row' } } spacing={ 2 }>
				{ field(
					'per-minute',
					perMinute,
					setPerMinute,
					minuteError,
					t( 'admin.settings.access_per_minute' )
				) }
				{ field(
					'per-hour',
					perHour,
					setPerHour,
					hourError,
					t( 'admin.settings.access_per_hour' )
				) }
				<Box>
					<Button
						variant="contained"
						onClick={ save }
						disabled={
							busy || ! changed || minuteError || hourError
						}
						data-testid="qlc-access-limits-save"
					>
						{ t( 'admin.settings.access_limits_save' ) }
					</Button>
				</Box>
			</Stack>
			<Typography variant="caption" color="textSecondary" display="block">
				{ t(
					`admin.settings.access_counting_${ state.counting.replace(
						'-',
						'_'
					) }`
				) }
			</Typography>
		</Box>
	);
}

/**
 * The block list: the entries and the form that adds one.
 *
 * @param {Object}                 props
 * @param {Object}                 props.state   The section's state.
 * @param {function(Object): void} props.onSaved Receives the new state.
 * @return {Element} The list.
 */
function BlockList( { state, onSaved } ) {
	const { t } = useTranslation();
	const notify = useNotify();
	const confirm = useConfirm();
	const [ value, setValue ] = useState( '' );
	const [ note, setNote ] = useState( '' );
	const [ busy, setBusy ] = useState( false );

	const run = async ( action, done ) => {
		setBusy( true );
		try {
			onSaved( await action() );
			done();
		} catch ( failure ) {
			notify(
				t( 'admin.settings.access_error', {
					detail: detailOf( failure ),
				} ),
				'error'
			);
		} finally {
			setBusy( false );
		}
	};

	const add = async ( event ) => {
		event.preventDefault();
		if (
			blockCovers( value, state.yourAddress ) &&
			! ( await confirm( {
				title: t( 'admin.settings.access_self_title' ),
				text: t( 'admin.settings.access_self_text', {
					address: state.yourAddress,
				} ),
				confirmText: t( 'admin.settings.access_add' ),
				cancelText: t( 'client.cancel' ),
				tone: 'danger',
			} ) )
		) {
			return;
		}
		await run(
			() => addBlockEntry( value.trim(), note.trim() ),
			() => {
				setValue( '' );
				setNote( '' );
				notify( t( 'admin.settings.access_added' ), 'success' );
			}
		);
	};

	const remove = ( entry ) =>
		run(
			() => removeBlockEntry( entry.value ),
			() => notify( t( 'admin.settings.access_removed' ), 'success' )
		);

	return (
		<Box
			sx={ { mt: 4, pt: 2, borderTop: 1, borderColor: 'divider' } }
			data-testid="qlc-access-block-list"
		>
			<Typography variant="subtitle1" component="h3">
				{ t( 'admin.settings.access_block_title' ) }
			</Typography>
			<Typography variant="body2" color="textSecondary" sx={ { mb: 2 } }>
				{ t( 'admin.settings.access_block_help' ) }
			</Typography>
			{ state.yourAddress && (
				<Typography
					variant="body2"
					sx={ { mb: 2 } }
					data-testid="qlc-access-your-address"
				>
					{ t( 'admin.settings.access_your_address', {
						address: state.yourAddress,
					} ) }
				</Typography>
			) }
			<Stack
				component="form"
				onSubmit={ add }
				direction={ { xs: 'column', md: 'row' } }
				spacing={ 2 }
				sx={ { mb: 2 } }
			>
				<TextField
					label={ t( 'admin.settings.access_address' ) }
					value={ value }
					onChange={ ( e ) => setValue( e.target.value ) }
					placeholder="203.0.113.7, 198.51.100.0/24, 2001:db8::/32"
					size="small"
					required
					slotProps={ {
						htmlInput: {
							'data-testid': 'qlc-access-address',
							maxLength: 64,
							dir: 'ltr',
						},
					} }
					sx={ { minWidth: 260 } }
				/>
				<TextField
					label={ t( 'admin.settings.access_note' ) }
					value={ note }
					onChange={ ( e ) => setNote( e.target.value ) }
					size="small"
					slotProps={ {
						htmlInput: {
							'data-testid': 'qlc-access-note',
							maxLength: 200,
						},
					} }
					sx={ { flexGrow: 1 } }
				/>
				<Box>
					<Button
						type="submit"
						variant="contained"
						disabled={ busy || value.trim() === '' }
						data-testid="qlc-access-add"
					>
						{ t( 'admin.settings.access_add' ) }
					</Button>
				</Box>
			</Stack>
			{ state.blockList.length === 0 ? (
				<Typography
					variant="body2"
					color="textSecondary"
					data-testid="qlc-access-empty"
				>
					{ t( 'admin.settings.access_empty' ) }
				</Typography>
			) : (
				<TableContainer>
					<Table size="small" data-testid="qlc-access-entries">
						<TableHead>
							<TableRow>
								<TableCell>
									{ t( 'admin.settings.access_address' ) }
								</TableCell>
								<TableCell>
									{ t( 'admin.settings.access_note' ) }
								</TableCell>
								<TableCell>
									{ t( 'admin.settings.access_added_at' ) }
								</TableCell>
								<TableCell align="right">
									<span className="screen-reader-text">
										{ t( 'admin.settings.access_remove' ) }
									</span>
								</TableCell>
							</TableRow>
						</TableHead>
						<TableBody>
							{ state.blockList.map( ( entry ) => (
								<TableRow
									key={ entry.value }
									data-testid="qlc-access-entry"
									data-value={ entry.value }
								>
									<TableCell dir="ltr">
										<code>{ entry.value }</code>
									</TableCell>
									<TableCell>{ entry.note }</TableCell>
									<TableCell>
										{ entry.addedAt
											? new Date(
													entry.addedAt
												).toLocaleString()
											: '' }
									</TableCell>
									<TableCell align="right">
										<Tooltip
											title={ t(
												'admin.settings.access_remove'
											) }
										>
											<span>
												<IconButton
													aria-label={ t(
														'admin.settings.access_remove_entry',
														{ value: entry.value }
													) }
													onClick={ () =>
														remove( entry )
													}
													disabled={ busy }
													size="small"
													data-testid="qlc-access-remove"
												>
													<RemoveIcon fontSize="small" />
												</IconButton>
											</span>
										</Tooltip>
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

/**
 * @return {Element} The section: the read limits, then the block list.
 */
export default function AccessSection() {
	const { t } = useTranslation();
	const [ state, setState ] = useState( null );
	const [ failed, setFailed ] = useState( false );

	useEffect( () => {
		let active = true;
		fetchAccess()
			.then( ( next ) => active && setState( next ) )
			.catch( () => active && setFailed( true ) );
		return () => {
			active = false;
		};
	}, [] );

	if ( failed ) {
		return (
			<Alert severity="error" data-testid="qlc-access-failed">
				{ t( 'admin.settings.access_load_error' ) }
			</Alert>
		);
	}
	if ( ! state ) {
		return null;
	}

	return (
		<Box data-testid="qlc-settings-access">
			<Typography variant="body2" sx={ { mb: 3 } }>
				{ t( 'admin.settings.access_intro' ) }
			</Typography>
			<ReadLimits state={ state } onSaved={ setState } />
			<BlockList state={ state } onSaved={ setState } />
		</Box>
	);
}
