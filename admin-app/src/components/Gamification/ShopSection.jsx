/**
 * Gamification → Shop (specs/gamification.md §6.11, §6.12, §9, task 7.4): what members spend their coins on. The
 * section has the GIF unlock setting, every item (active or not) and one item's form in place of the list
 * (`item=<_id>`, or `item=new`), with the Save bar and a Delete button. Takes the place of the cloud dashboard's Shop
 * tab; item packs are imported in the Packs section (PacksSection, task 7.5).
 *
 * - The effect decides the item's type (what members wear or keep is permanent, a streak freeze is used up) and its
 *   fields: a frame's image, thumbnail and shape, a name color, a length increase. Items with an effect the plugin
 *   does not act on (`POST_BOOST`, `GHOST_MODE`, kept from Quelora Cloud) are shown read only and never sold.
 * - An item some member owns cannot be deleted (the server answers why): it is turned off instead.
 * - Its name and description can be given in the widget's languages (task 7.10, TranslationsField).
 * - `effects.gifRequiresItem` closes GIFs to members without an active GIF unlock; turning it on asks first.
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
import {
	deleteShopItem,
	getShopItems,
	saveShopItem,
	updateConfig,
} from '../../api/gamification';
import useUnsavedGuard from '../../hooks/useUnsavedGuard';
import { getBootstrap } from '../../platform/bootstrap';
import { useConfirm } from '../../platform/notify/useConfirm';
import { useNotify } from '../../platform/notify/useNotify';
import AdminLink from '../../platform/router/AdminLink';
import { navigate } from '../../platform/router/navigate';
import CustomTextField from '../Common/CustomTextField';
import SaveBar from '../Common/SaveBar';
import { failureText } from '../Moderation/moderationText';
import ImageField from './ImageField';
import { BackLink } from './LevelsSection';
import {
	assetUrl,
	FRAME_SHAPES,
	isSupportedEffect,
	ITEM_CATEGORIES,
	ITEM_EFFECTS,
	ITEM_TYPES,
	itemBody,
	itemErrors,
	itemForm,
	LIMITS,
	routeOf,
	sameForm,
	translationsBody,
	translationsErrors,
	translationsForm,
} from './gamification';
import TranslationsField from './TranslationsField';

/** The `item` parameter of a new item. */
const NEW = 'new';

/** Hides text from the eye but not from screen readers. */
const visuallyHidden = {
	position: 'absolute',
	width: 1,
	height: 1,
	overflow: 'hidden',
	clip: 'rect(0 0 0 0)',
	whiteSpace: 'nowrap',
};

/** Two fields side by side on wide screens. */
const twoColumns = {
	display: 'grid',
	gridTemplateColumns: {
		xs: 'minmax(0, 1fr)',
		sm: 'repeat(2, minmax(0, 1fr))',
	},
	columnGap: 2,
};

/**
 * The GIF unlock setting, saved as it is switched.
 *
 * @param {Object}           props
 * @param {Object}           props.config   The config document.
 * @param {(config) => void} props.onConfig Receives the saved config document.
 * @return {Element} The setting.
 */
function GifSetting( { config, onConfig } ) {
	const { t } = useTranslation();
	const confirm = useConfirm();
	const notify = useNotify();
	const [ busy, setBusy ] = useState( false );
	const on = Boolean( config?.effects?.gifRequiresItem );

	const change = async ( value ) => {
		if (
			value &&
			! ( await confirm( {
				title: t( 'gamification.shop.gif_on_title' ),
				text: t( 'gamification.shop.gif_on_text' ),
				confirmText: t( 'gamification.shop.gif_on_confirm' ),
				cancelText: t( 'client.cancel' ),
			} ) )
		) {
			return;
		}
		setBusy( true );
		try {
			onConfig(
				await updateConfig( { effects: { gifRequiresItem: value } } )
			);
			notify( t( 'gamification.saved' ), 'success' );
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
			sx={ {
				border: 1,
				borderColor: 'divider',
				borderRadius: 1,
				p: 2,
				mb: 3,
			} }
		>
			<FormControlLabel
				sx={ { m: 0 } }
				control={
					<Switch
						checked={ on }
						disabled={ busy }
						onChange={ ( event ) => change( event.target.checked ) }
						slotProps={ {
							input: {
								'data-testid': 'qlc-gamification-shop-gif',
								'aria-describedby':
									'qlc-gamification-shop-gif-help',
							},
						} }
					/>
				}
				label={ t( 'gamification.shop.gif_label' ) }
			/>
			<Typography
				id="qlc-gamification-shop-gif-help"
				variant="body2"
				color="text.secondary"
				sx={ { mt: 0.5 } }
			>
				{ t( 'gamification.shop.gif_help' ) }
			</Typography>
		</Box>
	);
}

/**
 * The fields of an item's effect.
 *
 * @param {Object}                                           props
 * @param {Object}                                           props.form     The form.
 * @param {Object<string, string>}                           props.errors   The errors, as translation keys.
 * @param {(field: string, value: (string|boolean)) => void} props.setValue Changes a field.
 * @return {Element|null} The fields.
 */
function EffectFields( { form, errors, setValue } ) {
	const { t } = useTranslation();
	const message = ( field, args ) =>
		errors[ field ] ? t( errors[ field ], args ) : undefined;

	switch ( form.effectType ) {
		case 'PROFILE_FRAME':
			return (
				<>
					<ImageField
						label={ t( 'gamification.shop.frame_image' ) }
						value={ form.assetUrl }
						onChange={ ( path ) => setValue( 'assetUrl', path ) }
						frame={ form.shape }
						error={ message( 'assetUrl' ) }
						testId="qlc-gamification-item-image"
					/>
					<ImageField
						label={ t( 'gamification.shop.thumbnail' ) }
						value={ form.thumbnailUrl }
						onChange={ ( path ) =>
							setValue( 'thumbnailUrl', path )
						}
						kind="thumb"
						help={ t( 'gamification.shop.thumbnail_help' ) }
						testId="qlc-gamification-item-thumb"
					/>
					<CustomTextField
						select
						label={ t( 'gamification.shop.shape' ) }
						value={ form.shape }
						onChange={ ( event ) =>
							setValue( 'shape', event.target.value )
						}
						SelectProps={ {
							SelectDisplayProps: {
								'data-testid': 'qlc-gamification-item-shape',
							},
						} }
					>
						{ FRAME_SHAPES.map( ( shape ) => (
							<MenuItem key={ shape } value={ shape }>
								{ t( `gamification.shop.shapes.${ shape }` ) }
							</MenuItem>
						) ) }
					</CustomTextField>
				</>
			);
		case 'CHAR_LIMIT_INCREASE':
			return (
				<CustomTextField
					label={ t( 'gamification.shop.length_value' ) }
					value={ form.value }
					onChange={ ( event ) =>
						setValue( 'value', event.target.value )
					}
					error={ Boolean( errors.value ) }
					helperText={
						message( 'value' ) ||
						t( 'gamification.shop.length_help', {
							max: LIMITS.lengthBonus,
						} )
					}
					inputProps={ {
						inputMode: 'numeric',
						dir: 'ltr',
						'data-testid': 'qlc-gamification-item-value',
					} }
				/>
			);
		case 'NICKNAME_COLOR':
			return (
				<Box sx={ { display: 'flex', alignItems: 'center', gap: 2 } }>
					<CustomTextField
						label={ t( 'gamification.shop.color' ) }
						value={ form.color }
						onChange={ ( event ) =>
							setValue( 'color', event.target.value )
						}
						error={ Boolean( errors.color ) }
						helperText={
							message( 'color' ) ||
							t( 'gamification.shop.color_help' )
						}
						inputProps={ {
							dir: 'ltr',
							maxLength: 7,
							'data-testid': 'qlc-gamification-item-color',
						} }
					/>
					<Box
						component="input"
						type="color"
						aria-label={ t( 'gamification.shop.color_pick' ) }
						value={
							/^#[0-9A-Fa-f]{6}$/.test( form.color )
								? form.color
								: '#000000'
						}
						onChange={ ( event ) =>
							setValue(
								'color',
								event.target.value.toUpperCase()
							)
						}
						sx={ {
							width: 44,
							height: 36,
							p: 0,
							border: 1,
							borderColor: 'divider',
							borderRadius: 1,
							bgcolor: 'transparent',
							flex: '0 0 auto',
						} }
					/>
				</Box>
			);
		case 'UNLOCK_MEDIA_GIF':
			return (
				<Typography variant="body2" color="text.secondary">
					{ t( 'gamification.shop.gif_item_help' ) }
				</Typography>
			);
		case 'STREAK_FREEZE':
			return (
				<Typography variant="body2" color="text.secondary">
					{ t( 'gamification.shop.freeze_help' ) }
				</Typography>
			);
		default:
			return null;
	}
}

/**
 * One item's form.
 *
 * @param {Object}      props
 * @param {Object|null} props.item     The item; null for a new one.
 * @param {() => void}  props.onChange Reloads the items.
 * @return {Element} The form.
 */
function ItemEditor( { item, onChange } ) {
	const { t } = useTranslation();
	const notify = useNotify();
	const confirm = useConfirm();
	const id = item?._id || null;
	const supported = ! item || isSupportedEffect( item.effectType );
	const saved = useMemo( () => itemForm( item ), [ item ] );
	const savedTranslations = useMemo(
		() => translationsForm( 'item', item?.translations ),
		[ item ]
	);
	const [ form, setForm ] = useState( saved );
	const [ translations, setTranslations ] = useState( savedTranslations );
	const [ submitted, setSubmitted ] = useState( false );
	const [ saving, setSaving ] = useState( false );
	const dirty =
		supported &&
		( ! sameForm( form, saved ) ||
			! sameForm( translations, savedTranslations ) );
	const errors = submitted ? itemErrors( form ) : {};
	const translationErrors = submitted
		? translationsErrors( 'item', translations )
		: {};

	useUnsavedGuard( dirty );

	const setValue = ( field, value ) =>
		setForm( ( prev ) => ( { ...prev, [ field ]: value } ) );
	const set = ( field ) => ( event ) => setValue( field, event.target.value );

	const save = async () => {
		setSubmitted( true );
		if (
			Object.keys( itemErrors( form ) ).length ||
			Object.keys( translationsErrors( 'item', translations ) ).length
		) {
			return;
		}
		setSaving( true );
		try {
			const stored = await saveShopItem(
				{
					...itemBody( form ),
					translations: translationsBody( 'item', translations ),
				},
				id
			);
			setForm( itemForm( stored ) );
			setTranslations( translationsForm( 'item', stored.translations ) );
			setSubmitted( false );
			notify( t( 'gamification.shop.saved' ), 'success' );
			await onChange();
			if ( ! id ) {
				navigate( routeOf( 'shop', { item: stored._id } ), {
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
			title: t( 'gamification.shop.delete_title' ),
			text: t( 'gamification.shop.delete_text', { name: item.name } ),
			confirmText: t( 'gamification.delete' ),
			cancelText: t( 'client.cancel' ),
			tone: 'danger',
		} );
		if ( ! sure ) {
			return;
		}
		setSaving( true );
		try {
			await deleteShopItem( id );
			notify( t( 'gamification.shop.deleted' ), 'success' );
			await onChange();
			navigate( routeOf( 'shop' ), { force: true } );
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

	return (
		<Box data-testid="qlc-gamification-item-editor">
			<BackLink section="shop" label={ t( 'gamification.shop.all' ) } />
			<Typography
				variant="subtitle1"
				component="h3"
				sx={ { fontWeight: 600, mb: 1 } }
			>
				{ id
					? t( 'gamification.shop.edit', { name: item.name } )
					: t( 'gamification.shop.new' ) }
			</Typography>
			{ ! supported && (
				<Alert
					severity="info"
					sx={ { mb: 2, maxWidth: 560 } }
					data-testid="qlc-gamification-item-unsupported"
				>
					{ t( 'gamification.shop.unsupported_help' ) }
				</Alert>
			) }
			<Box
				component="fieldset"
				disabled={ ! supported }
				sx={ { border: 0, p: 0, m: 0, maxWidth: 560, mb: 3 } }
			>
				<CustomTextField
					label={ t( 'gamification.shop.name' ) }
					value={ form.name }
					onChange={ set( 'name' ) }
					required
					disabled={ ! supported }
					error={ Boolean( errors.name ) }
					helperText={ message( 'name', { max: LIMITS.itemName } ) }
					inputProps={ {
						maxLength: LIMITS.itemName,
						'data-testid': 'qlc-gamification-item-name',
					} }
				/>
				<CustomTextField
					label={ t( 'gamification.shop.description' ) }
					value={ form.description }
					onChange={ set( 'description' ) }
					multiline
					minRows={ 2 }
					disabled={ ! supported }
					error={ Boolean( errors.description ) }
					helperText={ message( 'description', {
						max: LIMITS.itemDescription,
					} ) }
					inputProps={ {
						maxLength: LIMITS.itemDescription,
						'data-testid': 'qlc-gamification-item-description',
					} }
				/>
				<Box sx={ twoColumns }>
					<CustomTextField
						label={ t( 'gamification.shop.price' ) }
						value={ form.priceCoins }
						onChange={ set( 'priceCoins' ) }
						required
						disabled={ ! supported }
						error={ Boolean( errors.priceCoins ) }
						helperText={
							message( 'priceCoins' ) ||
							t( 'gamification.shop.price_help' )
						}
						inputProps={ {
							inputMode: 'numeric',
							dir: 'ltr',
							'data-testid': 'qlc-gamification-item-price',
						} }
					/>
					<CustomTextField
						label={ t( 'gamification.shop.icon' ) }
						value={ form.icon }
						onChange={ set( 'icon' ) }
						disabled={ ! supported }
						error={ Boolean( errors.icon ) }
						helperText={
							message( 'icon', { max: LIMITS.itemIcon } ) ||
							t( 'gamification.shop.icon_help' )
						}
						inputProps={ {
							maxLength: LIMITS.itemIcon,
							'data-testid': 'qlc-gamification-item-icon',
						} }
					/>
				</Box>
				<Box sx={ twoColumns }>
					<CustomTextField
						select
						label={ t( 'gamification.shop.effect' ) }
						value={ form.effectType }
						onChange={ set( 'effectType' ) }
						disabled={ ! supported }
						helperText={ t( 'gamification.shop.type', {
							type: t(
								`gamification.shop.types.${
									ITEM_TYPES[ form.effectType ] ||
									item?.type ||
									'PERMANENT'
								}`
							),
						} ) }
						SelectProps={ {
							SelectDisplayProps: {
								'data-testid': 'qlc-gamification-item-effect',
							},
						} }
					>
						{ ( supported
							? ITEM_EFFECTS
							: [ form.effectType ]
						).map( ( effect ) => (
							<MenuItem key={ effect } value={ effect }>
								{ t( `gamification.shop.effects.${ effect }` ) }
							</MenuItem>
						) ) }
					</CustomTextField>
					<CustomTextField
						select
						label={ t( 'gamification.shop.category' ) }
						value={ form.category }
						onChange={ set( 'category' ) }
						disabled={ ! supported }
					>
						{ ITEM_CATEGORIES.map( ( category ) => (
							<MenuItem key={ category } value={ category }>
								{ t(
									`gamification.shop.categories.${ category }`
								) }
							</MenuItem>
						) ) }
					</CustomTextField>
				</Box>
				{ supported && (
					<EffectFields
						form={ form }
						errors={ errors }
						setValue={ setValue }
					/>
				) }
				<FormControlLabel
					sx={ { my: 1, display: 'flex' } }
					disabled={ ! supported }
					control={
						<Switch
							checked={ form.active }
							onChange={ ( event ) =>
								setValue( 'active', event.target.checked )
							}
							slotProps={ {
								input: {
									'data-testid':
										'qlc-gamification-item-active',
								},
							} }
						/>
					}
					label={ t( 'gamification.shop.active' ) }
				/>
				<CustomTextField
					label={ t( 'gamification.shop.order' ) }
					value={ form.order }
					onChange={ set( 'order' ) }
					disabled={ ! supported }
					error={ Boolean( errors.order ) }
					helperText={
						message( 'order' ) ||
						t( 'gamification.shop.order_help' )
					}
					inputProps={ { inputMode: 'numeric', dir: 'ltr' } }
				/>
				<TranslationsField
					kind="item"
					base={ { name: form.name, description: form.description } }
					value={ translations }
					onChange={ setTranslations }
					errors={ translationErrors }
					labels={ {
						name: t( 'gamification.shop.name' ),
						description: t( 'gamification.shop.description' ),
					} }
					disabled={ saving || ! supported }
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
				testId="qlc-gamification-item"
			>
				{ id && (
					<Button
						color="error"
						onClick={ remove }
						disabled={ saving }
						data-testid="qlc-gamification-item-delete"
					>
						{ t( 'gamification.delete' ) }
					</Button>
				) }
			</SaveBar>
		</Box>
	);
}

/**
 * An item's picture in the list: its thumbnail or image, else its emoji.
 *
 * @param {Object} props
 * @param {Object} props.item The item.
 * @return {Element} The picture.
 */
function ItemPicture( { item } ) {
	const base = getBootstrap().gamificationAssetBaseUrl;
	const src =
		assetUrl( item.metadata?.thumbnailUrl, base ) ||
		assetUrl( item.metadata?.assetUrl, base );
	return (
		<Box
			sx={ {
				width: 40,
				height: 40,
				display: 'flex',
				alignItems: 'center',
				justifyContent: 'center',
				borderRadius: 1,
				bgcolor: 'action.hover',
				fontSize: 22,
				overflow: 'hidden',
			} }
		>
			{ src ? (
				<Box
					component="img"
					src={ src }
					alt=""
					loading="lazy"
					sx={ {
						width: '100%',
						height: '100%',
						objectFit: 'contain',
					} }
				/>
			) : (
				<span aria-hidden="true">{ item.icon || '' }</span>
			) }
		</Box>
	);
}

/**
 * @param {Object}           props
 * @param {string|undefined} props.item     The `item` parameter: an item's `_id`, `new`, or none for the list.
 * @param {Object}           props.config   The config document.
 * @param {(config) => void} props.onConfig Receives a saved config document.
 * @return {Element} The section.
 */
export default function ShopSection( { item, config, onConfig } ) {
	const { t, i18n } = useTranslation();
	const [ items, setItems ] = useState( null );
	const [ loadError, setLoadError ] = useState( '' );

	const load = useCallback( async () => {
		try {
			setItems( await getShopItems() );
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
	if ( ! items ) {
		return <CircularProgress />;
	}

	if ( item ) {
		const stored =
			item === NEW ? null : items.find( ( entry ) => entry._id === item );
		if ( item !== NEW && ! stored ) {
			return (
				<>
					<BackLink
						section="shop"
						label={ t( 'gamification.shop.all' ) }
					/>
					<Alert severity="warning">
						{ t( 'gamification.shop.missing' ) }
					</Alert>
				</>
			);
		}
		return <ItemEditor key={ item } item={ stored } onChange={ load } />;
	}

	const number = new Intl.NumberFormat( i18n.language );
	const currency = config?.currency?.name || t( 'gamification.coins' );
	return (
		<Box data-testid="qlc-gamification-shop">
			<GifSetting config={ config } onConfig={ onConfig } />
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
					{ t( 'gamification.shop.help', { currency } ) }
				</Typography>
				<Button
					variant="contained"
					component={ AdminLink }
					to={ routeOf( 'shop', { item: NEW } ) }
					startIcon={ <AddIcon /> }
					data-testid="qlc-gamification-item-add"
				>
					{ t( 'gamification.shop.add' ) }
				</Button>
			</Box>
			{ items.length === 0 ? (
				<Alert severity="info">{ t( 'gamification.shop.none' ) }</Alert>
			) : (
				<TableContainer>
					<Table
						size="small"
						aria-labelledby="qlc-gamification-heading"
					>
						<TableHead>
							<TableRow>
								<TableCell>
									<Box component="span" sx={ visuallyHidden }>
										{ t( 'gamification.shop.picture' ) }
									</Box>
								</TableCell>
								<TableCell>
									{ t( 'gamification.shop.name' ) }
								</TableCell>
								<TableCell>
									{ t( 'gamification.shop.effect' ) }
								</TableCell>
								<TableCell align="right">
									{ t( 'gamification.shop.price' ) }
								</TableCell>
								<TableCell>
									{ t( 'gamification.shop.state' ) }
								</TableCell>
							</TableRow>
						</TableHead>
						<TableBody>
							{ items.map( ( entry ) => (
								<TableRow
									key={ entry._id }
									hover
									data-testid="qlc-gamification-item"
									data-name={ entry.name }
								>
									<TableCell sx={ { width: 56 } }>
										<ItemPicture item={ entry } />
									</TableCell>
									<TableCell component="th" scope="row">
										<Link
											component={ AdminLink }
											to={ routeOf( 'shop', {
												item: entry._id,
											} ) }
											underline="hover"
											sx={ { fontWeight: 600 } }
										>
											{ entry.name }
										</Link>
									</TableCell>
									<TableCell>
										{ t(
											`gamification.shop.effects.${ entry.effectType }`,
											entry.effectType
										) }
									</TableCell>
									<TableCell align="right">
										{ number.format( entry.priceCoins ) }
									</TableCell>
									<TableCell>
										{ ! isSupportedEffect(
											entry.effectType
										) ? (
											<Chip
												size="small"
												variant="outlined"
												label={ t(
													'gamification.shop.not_sold'
												) }
											/>
										) : (
											<Chip
												size="small"
												color={
													entry.active
														? 'success'
														: 'default'
												}
												variant={
													entry.active
														? 'filled'
														: 'outlined'
												}
												label={
													entry.active
														? t(
																'gamification.shop.on'
															)
														: t(
																'gamification.shop.off'
															)
												}
											/>
										) }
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
