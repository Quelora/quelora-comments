/**
 * Settings → E-mail notifications (decision D155): the optional branding of the notification e-mails, a preview of
 * each e-mail in each of the 12 languages, and a test e-mail to the administrator's own address. Plugin addition, not
 * ported (the dashboard's e-mails were the cloud's).
 *
 * Like PushConfig, the section is not part of the settings form: the branding is saved with its own button through
 * `/settings/email`, so the bar's Save and Cancel never change it. The preview is the HTML the site sends, composed
 * by the server as the e-mail job composes it, with sample data; it is shown in a sandboxed frame that runs no script
 * (`sandbox` without `allow-scripts`, `srcdoc`). The test e-mail goes to the administrator's own address only. In cloud
 * mode Quelora Cloud sends the e-mails: the section says so and offers nothing.
 *
 * SPDX-License-Identifier: MIT
 */
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Alert,
	Box,
	Button,
	FormControl,
	FormControlLabel,
	InputLabel,
	Link,
	MenuItem,
	Select,
	Switch,
	Typography,
} from '@mui/material';
import CustomTextField from '../Common/CustomTextField';
import {
	fetchEmailPreview,
	fetchEmailSettings,
	saveEmailBranding,
	sendEmailTest,
} from '../../api/email';
import { SUPPORTED_LOCALES } from '../../platform/i18n/localeMap';
import { useNotify } from '../../platform/notify/useNotify';
import {
	colorError,
	colorValue,
	EMAIL_TYPES,
	pickerValue,
	SMTP_PLUGINS_URL,
	testFailure,
} from './emailRules';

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
 * The language's own name, as the language menus of the app show it.
 *
 * @param {string} code A two-letter language.
 * @return {string} Its name.
 */
function languageName( code ) {
	return (
		SUPPORTED_LOCALES.find( ( locale ) => locale.code === code )?.native ||
		code
	);
}

/**
 * @return {Element} The section.
 */
export default function EmailConfig() {
	const { t, i18n } = useTranslation();
	const notify = useNotify();
	const [ state, setState ] = useState( null );
	const [ loadError, setLoadError ] = useState( '' );
	const [ color, setColor ] = useState( '' );
	const [ logo, setLogo ] = useState( false );
	const [ saving, setSaving ] = useState( false );
	const [ type, setType ] = useState( 'reply' );
	const [ language, setLanguage ] = useState( '' );
	const [ preview, setPreview ] = useState( null );
	const [ previewError, setPreviewError ] = useState( '' );
	const [ sending, setSending ] = useState( false );
	const [ testResult, setTestResult ] = useState( null );

	useEffect( () => {
		let active = true;
		fetchEmailSettings()
			.then( ( value ) => {
				if ( ! active ) {
					return;
				}
				setState( value );
				setColor( value.brandColor || '' );
				setLogo( value.useSiteLogo === true );
				setLanguage(
					value.languages.includes( i18n.language )
						? i18n.language
						: 'en'
				);
			} )
			.catch(
				( failure ) => active && setLoadError( detailOf( failure ) )
			);
		return () => {
			active = false;
		};
		// The app's language only picks the first preview language.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	useEffect( () => {
		if ( ! language || ! state || state.cloud ) {
			return undefined;
		}
		let active = true;
		setPreviewError( '' );
		fetchEmailPreview( type, language )
			.then( ( value ) => active && setPreview( value ) )
			.catch( ( failure ) => {
				if ( active ) {
					setPreview( null );
					setPreviewError( detailOf( failure ) );
				}
			} );
		return () => {
			active = false;
		};
	}, [ type, language, state ] );

	const saveBranding = async () => {
		setSaving( true );
		try {
			const next = await saveEmailBranding( {
				brandColor: colorValue( color ),
				useSiteLogo: logo,
			} );
			setState( next );
			setColor( next.brandColor || '' );
			setLogo( next.useSiteLogo === true );
			notify( t( 'admin.settings.email_branding_saved' ), 'success' );
		} catch ( failure ) {
			notify(
				t( 'admin.settings.email_error', {
					detail: detailOf( failure ),
				} ),
				'error'
			);
		} finally {
			setSaving( false );
		}
	};

	const sendTest = async () => {
		setSending( true );
		setTestResult( null );
		try {
			const result = await sendEmailTest( type, language );
			setTestResult( {
				severity: 'success',
				text: t( 'admin.settings.email_test_sent', {
					address: result.to,
				} ),
				smtp: false,
			} );
		} catch ( failure ) {
			const message = testFailure( failure );
			setTestResult( {
				severity: 'error',
				text: t( message.key, message.values ),
				smtp: message.smtp,
			} );
		} finally {
			setSending( false );
		}
	};

	if ( loadError ) {
		return (
			<Alert severity="error" data-testid="qlc-settings-email-error">
				{ t( 'admin.settings.email_load_error', {
					detail: loadError,
				} ) }
			</Alert>
		);
	}
	if ( ! state ) {
		return null;
	}
	if ( state.cloud ) {
		return (
			<Alert severity="info" data-testid="qlc-settings-email-cloud">
				{ t( 'admin.settings.email_cloud_note' ) }
			</Alert>
		);
	}

	const invalidColor = colorError( color );
	const swatch = pickerValue( color, state.defaultColor );

	return (
		<Box data-testid="qlc-settings-email">
			<Typography variant="body2" color="text.secondary" sx={ { mb: 2 } }>
				{ t( 'admin.settings.email_lead' ) }
			</Typography>

			<Box sx={ { pt: 2, borderTop: 1, borderColor: 'divider' } }>
				<Typography variant="subtitle1" component="h3">
					{ t( 'admin.settings.email_branding_heading' ) }
				</Typography>
				<Box
					sx={ {
						display: 'flex',
						gap: 2,
						alignItems: 'flex-start',
						maxWidth: 420,
					} }
				>
					<CustomTextField
						label={ t( 'admin.settings.email_brand_color' ) }
						value={ color }
						placeholder={ state.defaultColor }
						onChange={ ( e ) => setColor( e.target.value ) }
						error={ invalidColor }
						helperText={
							invalidColor
								? t(
										'admin.settings.email_brand_color_invalid'
									)
								: t( 'admin.settings.email_brand_color_help' )
						}
						inputProps={ {
							'data-testid': 'qlc-settings-email-color',
							spellCheck: false,
						} }
					/>
					<Box
						component="input"
						type="color"
						value={ swatch }
						onChange={ ( e ) => setColor( e.target.value ) }
						aria-label={ t(
							'admin.settings.email_brand_color_picker'
						) }
						data-testid="qlc-settings-email-color-picker"
						sx={ {
							mt: 1,
							width: 56,
							height: 40,
							p: 0.5,
							border: 1,
							borderColor: 'divider',
							borderRadius: 1,
							bgcolor: 'background.paper',
							cursor: 'pointer',
						} }
					/>
				</Box>
				<FormControlLabel
					control={
						<Switch
							checked={ logo }
							onChange={ ( e ) => setLogo( e.target.checked ) }
							slotProps={ {
								input: {
									'data-testid': 'qlc-settings-email-logo',
								},
							} }
						/>
					}
					label={ t( 'admin.settings.email_use_logo' ) }
				/>
				<Typography
					variant="caption"
					color="textSecondary"
					display="block"
				>
					{ state.siteLogo
						? t( 'admin.settings.email_use_logo_help' )
						: t( 'admin.settings.email_use_logo_none' ) }
				</Typography>
				<Button
					variant="outlined"
					sx={ { mt: 2 } }
					disabled={ saving || invalidColor }
					onClick={ saveBranding }
					data-testid="qlc-settings-email-save"
				>
					{ t( 'admin.settings.email_branding_save' ) }
				</Button>
			</Box>

			<Box sx={ { mt: 3, pt: 2, borderTop: 1, borderColor: 'divider' } }>
				<Typography variant="subtitle1" component="h3">
					{ t( 'admin.settings.email_preview_heading' ) }
				</Typography>
				<Typography
					variant="caption"
					color="textSecondary"
					display="block"
					sx={ { mb: 2 } }
				>
					{ t( 'admin.settings.email_preview_help' ) }
				</Typography>
				<Box
					sx={ {
						display: 'grid',
						gridTemplateColumns: {
							xs: 'minmax(0, 1fr)',
							sm: 'repeat(2, minmax(0, 1fr))',
						},
						gap: 2,
						maxWidth: 640,
					} }
				>
					<FormControl fullWidth size="small">
						<InputLabel id="qlc-settings-email-type-label">
							{ t( 'admin.settings.email_type' ) }
						</InputLabel>
						<Select
							labelId="qlc-settings-email-type-label"
							label={ t( 'admin.settings.email_type' ) }
							value={ type }
							onChange={ ( e ) => setType( e.target.value ) }
							data-testid="qlc-settings-email-type"
						>
							{ EMAIL_TYPES.filter( ( entry ) =>
								state.types.includes( entry.key )
							).map( ( entry ) => (
								<MenuItem key={ entry.key } value={ entry.key }>
									{ t( entry.labelKey ) }
								</MenuItem>
							) ) }
						</Select>
					</FormControl>
					<FormControl fullWidth size="small">
						<InputLabel id="qlc-settings-email-language-label">
							{ t( 'admin.settings.email_language' ) }
						</InputLabel>
						<Select
							labelId="qlc-settings-email-language-label"
							label={ t( 'admin.settings.email_language' ) }
							value={ language }
							onChange={ ( e ) => setLanguage( e.target.value ) }
							data-testid="qlc-settings-email-language"
						>
							{ state.languages.map( ( code ) => (
								<MenuItem
									key={ code }
									value={ code }
									lang={ code }
								>
									{ languageName( code ) }
								</MenuItem>
							) ) }
						</Select>
					</FormControl>
				</Box>
				{ previewError && (
					<Alert
						severity="error"
						sx={ { mt: 2 } }
						data-testid="qlc-settings-email-preview-error"
					>
						{ t( 'admin.settings.email_error', {
							detail: previewError,
						} ) }
					</Alert>
				) }
				{ preview && (
					<Box sx={ { mt: 2 } }>
						<Typography
							variant="body2"
							data-testid="qlc-settings-email-subject"
						>
							{ t( 'admin.settings.email_subject', {
								subject: preview.subject,
							} ) }
						</Typography>
						<Box
							component="iframe"
							title={ t( 'admin.settings.email_preview_frame' ) }
							sandbox=""
							srcDoc={ preview.html }
							data-testid="qlc-settings-email-preview"
							sx={ {
								display: 'block',
								mt: 1,
								width: '100%',
								maxWidth: 680,
								height: 560,
								border: 1,
								borderColor: 'divider',
								borderRadius: 1,
								bgcolor: '#ffffff',
							} }
						/>
					</Box>
				) }
			</Box>

			<Box sx={ { mt: 3, pt: 2, borderTop: 1, borderColor: 'divider' } }>
				<Typography variant="subtitle1" component="h3">
					{ t( 'admin.settings.email_test_heading' ) }
				</Typography>
				<Typography
					variant="caption"
					color="textSecondary"
					display="block"
				>
					{ state.address
						? t( 'admin.settings.email_test_help', {
								address: state.address,
							} )
						: t( 'admin.settings.email_test_no_address' ) }
				</Typography>
				<Button
					variant="outlined"
					sx={ { mt: 1 } }
					disabled={ sending || ! state.address || ! language }
					onClick={ sendTest }
					data-testid="qlc-settings-email-test"
				>
					{ t( 'admin.settings.email_test' ) }
				</Button>
				{ testResult && (
					<Alert
						severity={ testResult.severity }
						sx={ { mt: 2 } }
						data-testid="qlc-settings-email-test-result"
					>
						{ testResult.text }
						{ testResult.smtp && (
							<>
								{ ' ' }
								<Link
									href={ SMTP_PLUGINS_URL }
									target="_blank"
									rel="noopener noreferrer"
								>
									{ t(
										'admin.settings.email_test_smtp_link'
									) }
								</Link>
							</>
						) }
					</Alert>
				) }
			</Box>
		</Box>
	);
}
