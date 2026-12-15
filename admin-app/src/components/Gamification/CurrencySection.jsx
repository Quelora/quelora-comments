/**
 * Gamification → Currency (specs/gamification.md §6.2): the coins' plural and singular names and symbol, as members
 * see them in the widget. Takes the place of the currency card of the cloud dashboard's Dashboard tab.
 *
 * The config's other two settings are not shown: `resetStrategy` is stored and does nothing (Q4), and
 * `effects.gifRequiresItem` would refuse every GIF until the shop (task 7.4) sells the item that unlocks them.
 *
 * The names can be given in the widget's languages (task 7.10, TranslationsField); the symbol is the same in all.
 *
 * SPDX-License-Identifier: MIT
 */
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Box, Typography } from '@mui/material';
import { updateConfig } from '../../api/gamification';
import useUnsavedGuard from '../../hooks/useUnsavedGuard';
import { useNotify } from '../../platform/notify/useNotify';
import CustomTextField from '../Common/CustomTextField';
import SaveBar from '../Common/SaveBar';
import { failureText } from '../Moderation/moderationText';
import {
	currencyErrors,
	currencyForm,
	LIMITS,
	sameForm,
	translationsBody,
	translationsErrors,
	translationsForm,
} from './gamification';
import TranslationsField from './TranslationsField';

/** The fields: form key, label key, helper key, longest value. */
const FIELDS = [
	[
		'name',
		'gamification.currency.name',
		'gamification.currency.name_help',
		LIMITS.currencyName,
	],
	[
		'singularName',
		'gamification.currency.singular',
		'gamification.currency.singular_help',
		LIMITS.currencyName,
	],
	[
		'symbol',
		'gamification.currency.symbol',
		'gamification.currency.symbol_help',
		LIMITS.currencySymbol,
	],
];

/**
 * @param {Object}           props
 * @param {Object}           props.config  The config document.
 * @param {(config) => void} props.onSaved Receives the saved config document.
 * @return {Element} The section.
 */
export default function CurrencySection( { config, onSaved } ) {
	const { t, i18n } = useTranslation();
	const notify = useNotify();
	const saved = currencyForm( config );
	const savedTranslations = useMemo(
		() => translationsForm( 'currency', config?.currency?.translations ),
		[ config ]
	);
	const [ form, setForm ] = useState( saved );
	const [ translations, setTranslations ] = useState( savedTranslations );
	const [ submitted, setSubmitted ] = useState( false );
	const [ saving, setSaving ] = useState( false );
	const dirty =
		! sameForm( form, saved ) ||
		! sameForm( translations, savedTranslations );
	const errors = submitted ? currencyErrors( form ) : {};
	const translationErrors = submitted
		? translationsErrors( 'currency', translations )
		: {};

	useUnsavedGuard( dirty );

	const save = async () => {
		setSubmitted( true );
		if (
			Object.keys( currencyErrors( form ) ).length ||
			Object.keys( translationsErrors( 'currency', translations ) ).length
		) {
			return;
		}
		setSaving( true );
		try {
			const next = await updateConfig( {
				currency: {
					name: form.name.trim(),
					singularName: form.singularName.trim(),
					symbol: form.symbol.trim(),
					translations: translationsBody( 'currency', translations ),
				},
			} );
			setForm( currencyForm( next ) );
			setTranslations(
				translationsForm( 'currency', next?.currency?.translations )
			);
			setSubmitted( false );
			onSaved( next );
			notify( t( 'gamification.saved' ), 'success' );
		} catch ( error ) {
			notify(
				failureText( error, t( 'gamification.save_error' ) ),
				'error'
			);
		} finally {
			setSaving( false );
		}
	};

	const number = new Intl.NumberFormat( i18n.language );
	return (
		<Box data-testid="qlc-gamification-currency">
			<Typography variant="body2" color="text.secondary" sx={ { mb: 1 } }>
				{ t( 'gamification.currency.help' ) }
			</Typography>
			<Box sx={ { maxWidth: 480 } }>
				{ FIELDS.map( ( [ key, label, help, max ] ) => (
					<CustomTextField
						key={ key }
						label={ t( label ) }
						value={ form[ key ] }
						onChange={ ( event ) =>
							setForm( ( prev ) => ( {
								...prev,
								[ key ]: event.target.value,
							} ) )
						}
						error={ Boolean( errors[ key ] ) }
						helperText={
							errors[ key ]
								? t( errors[ key ], { max } )
								: t( help )
						}
						required
						margin="normal"
						inputProps={ {
							maxLength: max,
							'data-testid': `qlc-gamification-currency-${ key }`,
						} }
					/>
				) ) }
			</Box>
			<Typography
				variant="body2"
				sx={ { mt: 2, mb: 3 } }
				data-testid="qlc-gamification-currency-preview"
			>
				{ t( 'gamification.currency.preview', {
					one: `${ number.format( 1 ) } ${ form.symbol } ${ form.singularName }`,
					many: `${ number.format( 120 ) } ${ form.symbol } ${ form.name }`,
				} ) }
			</Typography>
			<Box sx={ { maxWidth: 480, mb: 3 } }>
				<TranslationsField
					kind="currency"
					base={ {
						name: form.name,
						singularName: form.singularName,
					} }
					value={ translations }
					onChange={ setTranslations }
					errors={ translationErrors }
					labels={ {
						name: t( 'gamification.currency.name' ),
						singularName: t( 'gamification.currency.singular' ),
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
				testId="qlc-gamification-currency"
			/>
		</Box>
	);
}
