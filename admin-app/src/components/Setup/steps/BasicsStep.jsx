/**
 * Setup step 1, Basics: the site name, pre-filled with the saved label (else the WordPress site title). Ported from
 * quelora-dashboard (src/components/Setup/steps/Step2Basics.jsx).
 *
 * Port changes: the address and the language are WordPress's, so they are shown read only with where to change
 * them; the optional description is gone, because the plugin keeps one label, the site name (setupWizard.js).
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import { Box, Link, Typography } from '@mui/material';
import CustomTextField from '../../Common/CustomTextField';
import { SITE_NAME_MAX_LENGTH } from '../setupWizard';

/**
 * The name of a WordPress locale in the interface language, or the locale itself.
 *
 * @param {string} locale   A WordPress locale (`pt_BR`).
 * @param {string} language The interface language.
 * @return {string} Its name.
 */
function languageName( locale, language ) {
	try {
		return (
			new Intl.DisplayNames( [ language ], { type: 'language' } ).of(
				locale.replace( '_', '-' )
			) || locale
		);
	} catch {
		return locale;
	}
}

/**
 * @param {Object}                    props
 * @param {Object}                    props.formData  The wizard's form.
 * @param {Object<string, string>}    props.errors    Problems by field.
 * @param {(updates: Object) => void} props.onChange  Changes fields.
 * @param {Object}                    props.bootstrap The bootstrap object.
 * @return {Element} The step.
 */
export default function BasicsStep( {
	formData,
	errors,
	onChange,
	bootstrap,
} ) {
	const { t, i18n } = useTranslation();
	const settings = (
		<Link href={ bootstrap.auth?.settingsUrl }>
			{ t( 'admin.setup.general_settings' ) }
		</Link>
	);

	return (
		<Box>
			<Typography variant="h5" fontWeight={ 700 } gutterBottom>
				{ t( 'setup.basics.title' ) }
			</Typography>
			<Typography variant="body2" color="text.secondary" mb={ 3 }>
				{ t( 'setup.basics.subtitle' ) }
			</Typography>

			<CustomTextField
				label={ t( 'setup.basics.site_name' ) }
				fullWidth
				required

				value={ formData.siteName }
				onChange={ ( e ) => onChange( { siteName: e.target.value } ) }
				error={ !! errors.siteName }
				helperText={
					errors.siteName || t( 'setup.basics.site_name_help' )
				}
				inputProps={ {
					maxLength: SITE_NAME_MAX_LENGTH,
					'data-testid': 'qlc-setup-site-name',
				} }
			/>

			<CustomTextField
				label={ t( 'setup.basics.site_url' ) }
				fullWidth
				value={ formData.siteUrl }
				disabled
				sx={ { mt: 2 } }
				inputProps={ { 'data-testid': 'qlc-setup-site-url' } }
			/>

			<CustomTextField
				label={ t( 'setup.basics.language' ) }
				fullWidth
				value={ languageName(
					bootstrap.site?.locale || 'en_US',
					i18n.language
				) }
				disabled
				sx={ { mt: 2 } }
			/>
			<Typography variant="caption" color="text.secondary">
				{ t( 'admin.setup.wordpress_owned' ) } { settings }
			</Typography>
		</Box>
	);
}
