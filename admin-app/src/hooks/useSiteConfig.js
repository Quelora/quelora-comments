/**
 * The site's settings form: loads the site (S1), keeps the edited state, checks it and saves it (S2). Replaces the
 * dashboard's `useClient` (src/hooks/useClient.js) for the one site the plugin serves; the rules are in
 * ./siteConfig.js. Messages go through useNotify in place of SweetAlert2.
 *
 * SPDX-License-Identifier: MIT
 */
import { useCallback, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { fetchSessionClients, saveClientConfig } from '../api/settings';
import { useNotify } from '../platform/notify/useNotify';
import {
	clientOf,
	DEFAULT_CONFIG,
	extractServerError,
	formOf,
	parseFieldErrors,
	validateConfig,
	validateGeneralConfig,
} from './siteConfig';

/**
 * @return {Object} The form: `config` and `setConfig` (the edited client, as the dashboard's forms expect it),
 * `loading`, `loadError`, `saving`, `isFormSubmitted`, `fieldErrors` and `clearFieldError( module, field )`,
 * `save( { postConfig, errorMessage } )` (checks and saves the edited client, with `postConfig` in place of the
 * form's when given, the comment defaults merged over it, C9; says the settings are saved, or shows the server's
 * message, through `errorMessage( detail )` when given; resolves to the saved client, or null), `reset()` (back to
 * the saved values), `reload()`, `validateGeneralConfig( postConfig )` and `savedClient` (the site as last loaded
 * or saved).
 */
export default function useSiteConfig() {
	const { t } = useTranslation();
	const notify = useNotify();
	const [ config, setConfig ] = useState( () => formOf( DEFAULT_CONFIG ) );
	const [ loading, setLoading ] = useState( true );
	const [ loadError, setLoadError ] = useState( null );
	const [ saving, setSaving ] = useState( false );
	const [ isFormSubmitted, setIsFormSubmitted ] = useState( false );
	const [ fieldErrors, setFieldErrors ] = useState( {} );
	const [ savedClient, setSavedClient ] = useState( null );
	const saved = useRef( null );

	const remember = useCallback( ( client ) => {
		saved.current = client;
		setSavedClient( client );
	}, [] );

	const apply = useCallback(
		( client ) => {
			remember( client );
			setConfig( formOf( client ) );
		},
		[ remember ]
	);

	const reload = useCallback( async () => {
		setLoading( true );
		setLoadError( null );
		try {
			const [ client ] = await fetchSessionClients();
			if ( ! client ) {
				throw new Error( 'No client' );
			}
			apply( client );
		} catch ( error ) {
			setLoadError( error );
		} finally {
			setLoading( false );
		}
	}, [ apply ] );

	useEffect( () => {
		reload();
	}, [ reload ] );

	const reset = useCallback( () => {
		if ( saved.current ) {
			setConfig( formOf( saved.current ) );
		}
		setIsFormSubmitted( false );
		setFieldErrors( {} );
	}, [] );

	const save = useCallback(
		async ( { postConfig, errorMessage } = {} ) => {
			setIsFormSubmitted( true );
			const problem = validateConfig( config, t );
			if ( problem ) {
				notify( problem, 'error' );
				return null;
			}
			setSaving( true );
			try {
				const { newClient } = await saveClientConfig(
					config.cid,
					clientOf( postConfig ? { ...config, postConfig } : config )
				);
				apply( newClient );
				setFieldErrors( {} );
				setIsFormSubmitted( false );
				notify( t( 'admin.settings.saved' ), 'success' );
				return newClient;
			} catch ( error ) {
				const serverMessage =
					extractServerError( error ) ||
					t( 'client.save_client_error' );
				setFieldErrors( parseFieldErrors( serverMessage ) );
				notify(
					errorMessage
						? errorMessage( serverMessage )
						: serverMessage,
					'error'
				);
				return null;
			} finally {
				setSaving( false );
			}
		},
		[ apply, config, notify, t ]
	);

	const clearFieldError = useCallback( ( module, field ) => {
		setFieldErrors( ( previous ) => {
			if ( ! previous[ module ]?.[ field ] ) {
				return previous;
			}
			const { [ field ]: cleared, ...rest } = previous[ module ];
			return { ...previous, [ module ]: rest };
		} );
	}, [] );

	const checkGeneralConfig = useCallback(
		( postConfig ) => {
			const problem = validateGeneralConfig( postConfig, t );
			if ( problem ) {
				notify( problem, 'error' );
			}
			return ! problem;
		},
		[ notify, t ]
	);

	return {
		config,
		savedClient,
		setConfig,
		loading,
		loadError,
		saving,
		isFormSubmitted,
		fieldErrors,
		clearFieldError,
		save,
		reset,
		reload,
		validateGeneralConfig: checkGeneralConfig,
	};
}
