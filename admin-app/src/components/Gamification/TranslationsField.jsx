/**
 * The Translations part of the level, quest, shop item and currency forms (specs/gamification.md §3.13, task 7.10):
 * the texts above in each of the widget's twelve languages, one panel per language. Members whose widget shows a
 * language read its texts; a language without them shows the base texts.
 *
 * "Translate automatically" fills the empty texts, one language after the other, with the translation provider set
 * up for comments (`POST /gamification/translate`, §6.14); nothing is saved until the administrator saves the form,
 * and what they typed meanwhile is kept. The site's language is skipped: the base texts are taken to be in it.
 * Without a provider the button is off and a note says where to set one up.
 *
 * The texts are shown as text (React escapes them), as the base texts are.
 *
 * SPDX-License-Identifier: MIT
 */
import { useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Accordion,
	AccordionDetails,
	AccordionSummary,
	Alert,
	Box,
	Button,
	Chip,
	Link,
	Typography,
} from '@mui/material';
import {
	ExpandMore as ExpandMoreIcon,
	Translate as TranslateIcon,
} from '@mui/icons-material';
import { getTranslateStatus, translateTexts } from '../../api/gamification';
import AdminLink from '../../platform/router/AdminLink';
import CustomTextField from '../Common/CustomTextField';
import {
	fillTranslations,
	TRANSLATION_FIELDS,
	TRANSLATION_LANGUAGES,
	translationState,
	untranslated,
} from './gamification';

/** The chip of each state. */
const STATE_COLORS = {
	none: 'default',
	partial: 'warning',
	complete: 'success',
};

/**
 * A language's name in the administrator's language, or its code.
 *
 * @param {Intl.DisplayNames|null} names    The names.
 * @param {string}                 language The code.
 * @return {string} The name.
 */
function nameOf( names, language ) {
	try {
		return names?.of( language ) || language;
	} catch {
		return language;
	}
}

/**
 * The setter of the translations form: React's, which takes an updater.
 *
 * @callback TranslationsSetter
 * @param {(previous: Object) => Object} update Makes the next form from the previous one.
 */

/**
 * @param {Object}                 props
 * @param {string}                 props.kind       `level`, `quest`, `item` or `currency`.
 * @param {Object<string, string>} props.base       The base texts by field, as the form above has them.
 * @param {Object}                 props.value      The translations form (gamification.js translationsForm()).
 * @param {TranslationsSetter}     props.onChange   Sets the translations form.
 * @param {Object}                 props.errors     `{language: {field: key}}`.
 * @param {Object<string, string>} props.labels     The label of each field.
 * @param {boolean}                [props.disabled] Whether the form is saving.
 * @return {Element} The part.
 */
export default function TranslationsField( {
	kind,
	base,
	value,
	onChange,
	errors,
	labels,
	disabled = false,
} ) {
	const { t, i18n } = useTranslation();
	const [ status, setStatus ] = useState( null );
	const [ expanded, setExpanded ] = useState( [] );
	const [ progress, setProgress ] = useState( null );
	const [ result, setResult ] = useState( null );
	const fields = Object.entries( TRANSLATION_FIELDS[ kind ] );

	useEffect( () => {
		let current = true;
		getTranslateStatus()
			.then( ( answer ) => current && setStatus( answer ) )
			.catch(
				() =>
					current &&
					setStatus( { available: false, siteLanguage: '' } )
			);
		return () => {
			current = false;
		};
	}, [] );

	const names = useMemo( () => {
		try {
			return new Intl.DisplayNames( [ i18n.language ], {
				type: 'language',
			} );
		} catch {
			return null;
		}
	}, [ i18n.language ] );

	const siteLanguage = status?.siteLanguage || '';
	const requests = untranslated( kind, value, base, siteLanguage );
	const busy = progress !== null;
	const listed = ( languages ) =>
		languages.map( ( language ) => nameOf( names, language ) ).join( ', ' );

	// The panels with an error open, so the administrator sees why the form is not saved.
	const withErrors = Object.keys( errors || {} );
	const isOpen = ( language ) =>
		expanded.includes( language ) || withErrors.includes( language );

	const translateAll = async () => {
		const filled = [];
		const failed = [];
		setResult( null );
		setProgress( { done: 0, total: requests.length } );
		for ( const [ index, request ] of requests.entries() ) {
			try {
				const texts = await translateTexts(
					kind,
					request.language,
					request.texts
				);
				onChange( ( previous ) =>
					fillTranslations( previous, request.language, texts )
				);
				filled.push( request.language );
			} catch {
				failed.push( request.language );
			}
			setProgress( { done: index + 1, total: requests.length } );
		}
		setProgress( null );
		setExpanded( ( previous ) => [
			...new Set( [ ...previous, ...filled ] ),
		] );
		setResult( { filled, failed } );
	};

	return (
		<Box
			component="section"
			sx={ { mt: 3 } }
			data-testid="qlc-gamification-translations"
		>
			<Typography variant="subtitle2" component="h4">
				{ t( 'gamification.translations.title' ) }
			</Typography>
			<Typography variant="body2" color="text.secondary" sx={ { mb: 1 } }>
				{ t( 'gamification.translations.help' ) }
			</Typography>
			<Box
				sx={ {
					display: 'flex',
					alignItems: 'center',
					flexWrap: 'wrap',
					gap: 1.5,
					mb: 1.5,
				} }
			>
				<Button
					variant="outlined"
					startIcon={ <TranslateIcon /> }
					onClick={ translateAll }
					disabled={
						disabled ||
						busy ||
						! status?.available ||
						requests.length === 0
					}
					data-testid="qlc-gamification-translate"
				>
					{ busy
						? t(
								'gamification.translations.auto_running',
								progress
							)
						: t( 'gamification.translations.auto' ) }
				</Button>
				{ status && ! status.available && (
					<Typography
						variant="body2"
						color="text.secondary"
						data-testid="qlc-gamification-translate-unavailable"
					>
						{ t( 'gamification.translations.auto_unavailable' ) }{ ' ' }
						<Link
							component={ AdminLink }
							to={ { tab: 'settings', section: 'translation' } }
							underline="hover"
						>
							{ t( 'gamification.translations.auto_settings' ) }
						</Link>
					</Typography>
				) }
				{ status?.available && ! busy && requests.length === 0 && (
					<Typography variant="body2" color="text.secondary">
						{ t( 'gamification.translations.auto_nothing' ) }
					</Typography>
				) }
			</Box>
			{ status?.available && (
				<Typography
					variant="caption"
					color="text.secondary"
					component="p"
					sx={ { mb: 1.5 } }
				>
					{ t( 'gamification.translations.auto_help' ) }
				</Typography>
			) }
			{ result && (
				<Alert
					severity={ result.failed.length ? 'warning' : 'success' }
					onClose={ () => setResult( null ) }
					sx={ { mb: 1.5 } }
					data-testid="qlc-gamification-translate-result"
				>
					{ result.filled.length > 0 &&
						t( 'gamification.translations.auto_done', {
							languages: listed( result.filled ),
						} ) }
					{ result.filled.length > 0 &&
						result.failed.length > 0 &&
						' ' }
					{ result.failed.length > 0 &&
						t( 'gamification.translations.auto_failed', {
							languages: listed( result.failed ),
						} ) }
				</Alert>
			) }
			{ TRANSLATION_LANGUAGES.map( ( language ) => {
				const texts = value[ language ] || {};
				const state = translationState( kind, texts, base );
				const panel = `qlc-gamification-translation-${ language }`;
				return (
					<Accordion
						key={ language }
						disableGutters
						variant="outlined"
						expanded={ isOpen( language ) }
						onChange={ ( event, open ) =>
							setExpanded( ( previous ) =>
								open
									? [ ...previous, language ]
									: previous.filter(
											( entry ) => entry !== language
										)
							)
						}
						data-testid={ panel }
						data-state={ state }
					>
						<AccordionSummary
							expandIcon={ <ExpandMoreIcon /> }
							aria-controls={ `${ panel }-content` }
							id={ `${ panel }-header` }
						>
							<Box
								sx={ {
									display: 'flex',
									alignItems: 'center',
									flexWrap: 'wrap',
									gap: 1,
								} }
							>
								<Typography sx={ { fontWeight: 600 } }>
									{ nameOf( names, language ) }
								</Typography>
								<Typography
									variant="caption"
									color="text.secondary"
									dir="ltr"
								>
									{ language }
								</Typography>
								<Chip
									size="small"
									variant="outlined"
									color={ STATE_COLORS[ state ] }
									label={ t(
										`gamification.translations.state_${ state }`
									) }
								/>
								{ language === siteLanguage && (
									<Chip
										size="small"
										label={ t(
											'gamification.translations.site_language'
										) }
									/>
								) }
							</Box>
						</AccordionSummary>
						<AccordionDetails id={ `${ panel }-content` }>
							{ language === siteLanguage && (
								<Typography
									variant="body2"
									color="text.secondary"
								>
									{ t(
										'gamification.translations.site_language_help'
									) }
								</Typography>
							) }
							{ fields.map( ( [ field, max ] ) => {
								const error = errors?.[ language ]?.[ field ];
								return (
									<CustomTextField
										key={ field }
										label={ labels[ field ] }
										value={ texts[ field ] || '' }
										onChange={ ( event ) => {
											const text = event.target.value;
											onChange( ( previous ) => ( {
												...previous,
												[ language ]: {
													...previous[ language ],
													[ field ]: text,
												},
											} ) );
										} }
										placeholder={ base[ field ] || '' }
										multiline={ field === 'description' }
										minRows={
											field === 'description'
												? 2
												: undefined
										}
										disabled={ disabled || busy }
										error={ Boolean( error ) }
										helperText={
											error ? t( error, { max } ) : ''
										}
										margin="normal"
										inputProps={ {
											maxLength: max,
											lang: language,
											dir: 'auto',
											'data-testid': `${ panel }-${ field }`,
										} }
									/>
								);
							} ) }
						</AccordionDetails>
					</Accordion>
				);
			} ) }
		</Box>
	);
}
