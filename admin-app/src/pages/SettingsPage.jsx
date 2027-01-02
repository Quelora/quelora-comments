/**
 * The Settings tab (`tab=settings`): the site's settings, every section reachable from one navigation
 * (SettingsPanel), with the comment defaults as one of them. Takes the role of the dashboard's `Client.jsx` for the
 * one site the plugin serves (specs/admin-ui-porting.md §1.1, §4.4; decision D117). The URL's `section` parameter
 * names the open section. A link above the settings opens the setup wizard (`tab=setup`), which has no tab of its
 * own. While an essential setup item is missing, one alert (SetupAlert) names it; its link opens the item's section
 * and moves the focus to it. The cloud dashboard's status card is not shown (task 3.16, decision D147).
 *
 * The site's settings (useSiteConfig) and the comment defaults (usePostForm in general mode) are edited together:
 * switching sections keeps unsaved values, Save saves both in one request (the defaults' sections merged over the
 * post settings, C9, only when they changed) and Cancel puts both back. While something is unsaved, leaving the tab
 * asks first (the app's links and the browser's Back, through the router's guard) and a reload or a link out of the
 * app gets the browser's own warning.
 *
 * SPDX-License-Identifier: MIT
 */
import { useEffect, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import Alert from '@mui/material/Alert';
import Box from '@mui/material/Box';
import Button from '@mui/material/Button';
import CircularProgress from '@mui/material/CircularProgress';
import SettingsPanel from '../components/Settings/SettingsPanel';
import { sectionOf } from '../components/Settings/settingsSections';
import CommentsClosedAlert from '../components/Settings/CommentsClosedAlert';
import SetupAlert from '../components/Settings/SetupAlert';
import {
	generalConfigOf,
	getDefaultFormData,
	mergeGeneralConfig,
} from '../hooks/postForm';
import { canonicalJson, formOf, sameSettings } from '../hooks/siteConfig';
import usePostForm from '../hooks/usePostForm';
import useSiteConfig from '../hooks/useSiteConfig';
import useUnsavedGuard from '../hooks/useUnsavedGuard';
import { navigate } from '../platform/router/navigate';
import { useAdminRoute } from '../platform/router/useAdminRoute';

/**
 * The comment defaults' sections of a post settings object, as the defaults form holds them.
 *
 * @param {Object} postConfig The post settings.
 * @return {string} Their JSON, for comparisons.
 */
const defaultsOf = ( postConfig ) =>
	canonicalJson(
		generalConfigOf( getDefaultFormData( { config: postConfig } ) )
	);

/**
 * Whether a route keeps the Settings tab's unsaved values: its own sections do.
 *
 * @param {Object} params The route's parameters.
 * @return {boolean} Whether it does.
 */
const keepsSettings = ( params ) => params.tab === 'settings';

/**
 * The loaded Settings tab.
 *
 * @param {Object} props
 * @param {Object} props.form The site's settings (useSiteConfig), loaded.
 * @return {Element} The tab.
 */
function SettingsScreen( { form } ) {
	const { t } = useTranslation();
	const route = useAdminRoute();
	const section = sectionOf( route.section ).key;
	const headingRef = useRef( null );
	const [ focusRequest, setFocusRequest ] = useState( 0 );

	const saved = useMemo(
		() => formOf( form.savedClient ),
		[ form.savedClient ]
	);
	const defaults = usePostForm(
		{ config: saved.postConfig },
		'edit',
		true,
		'admin'
	);
	const defaultsDirty =
		canonicalJson( generalConfigOf( defaults.formData ) ) !==
		defaultsOf( saved.postConfig );
	const siteDirty = ! sameSettings( form.config, saved );
	const dirty = siteDirty || defaultsDirty;

	// Leaving the tab with unsaved values asks first; moving between sections keeps them.
	useUnsavedGuard( dirty, keepsSettings );

	useEffect( () => {
		if ( focusRequest > 0 ) {
			headingRef.current?.focus();
		}
	}, [ focusRequest ] );

	/**
	 * Opens a section and moves the focus to its heading (the setup alert's links, which are above the settings).
	 *
	 * @param {string} key The section.
	 */
	const openSection = ( key ) => {
		navigate( { tab: 'settings', section: key } );
		setFocusRequest( ( count ) => count + 1 );
	};

	const handleSave = async () => {
		let postConfig;
		if ( defaultsDirty ) {
			if ( ! defaults.validateForm() ) {
				defaults.setError( t( 'postForm.validationError' ) );
				if ( section !== 'defaults' ) {
					openSection( 'defaults' );
				}
				return;
			}
			const sections = generalConfigOf( defaults.formData );
			if ( ! form.validateGeneralConfig( sections ) ) {
				return;
			}
			defaults.setError( null );
			postConfig = mergeGeneralConfig( form.config.postConfig, sections );
		}
		// One request saves both, so the success message is the same; a failure that may be the defaults' says so, as
		// the server's message alone ("'comment_text' in limits must be a non-negative number") does not.
		let errorKey;
		if ( defaultsDirty ) {
			errorKey = siteDirty
				? 'admin.settings.save_error'
				: 'admin.settings.defaults_save_error';
		}
		const client = await form.save( {
			postConfig,
			errorMessage:
				errorKey && ( ( detail ) => t( errorKey, { detail } ) ),
		} );
		if ( client ) {
			defaults.reset( { config: formOf( client ).postConfig } );
		}
	};

	const handleCancel = () => {
		form.reset();
		defaults.reset( { config: saved.postConfig } );
	};

	return (
		<>
			<Box sx={ { display: 'flex', justifyContent: 'flex-end', mb: 1 } }>
				<Button
					size="small"
					onClick={ () => navigate( { tab: 'setup' } ) }
					data-testid="qlc-settings-run-wizard"
				>
					{ t( 'admin.setup.run_wizard' ) }
				</Button>
			</Box>
			<CommentsClosedAlert />
			<SetupAlert
				client={ form.savedClient }
				onSection={ openSection }
				wizard={ false }
			/>
			<SettingsPanel
				form={ form }
				defaults={ defaults }
				section={ section }
				dirty={ dirty }
				onSave={ handleSave }
				onCancel={ handleCancel }
				headingRef={ headingRef }
			/>
		</>
	);
}

/**
 * @return {Element} The page.
 */
export default function SettingsPage() {
	const { t } = useTranslation();
	const form = useSiteConfig();

	if ( form.loading ) {
		return (
			<Box sx={ { display: 'flex', justifyContent: 'center', py: 6 } }>
				<CircularProgress />
			</Box>
		);
	}
	if ( form.loadError || ! form.savedClient ) {
		return (
			<Alert
				severity="error"
				action={
					<Button
						color="inherit"
						size="small"
						onClick={ form.reload }
					>
						{ t( 'admin.reload' ) }
					</Button>
				}
			>
				{ t( 'client.load_clients_error' ) }
			</Alert>
		);
	}

	return <SettingsScreen form={ form } />;
}
