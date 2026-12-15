/**
 * The post form's state: loads the post (P2) when editing one, keeps the edited values and checks them. Ported from
 * quelora-dashboard (src/hooks/usePostForm.js); the rules are in ./postForm.js, where the port changes are listed
 * (no Live mode, D5 and C8 fixes, the editor variant). The embed-mode argument is gone (the hook never used it). In
 * the editor variant a post without a Quelora post yet (a draft, P2 answers 404) is not loaded, and not an error: the
 * form starts from the settings it was given.
 *
 * SPDX-License-Identifier: MIT
 */
import { useCallback, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { getPost } from '../api/posts';
import {
	changeFormData,
	getDefaultFormData,
	loadsPost,
	startsFromInitialData,
	validatePostForm,
} from './postForm';

/**
 * @param {Object}  [initialData]     The post (`entity` and what the caller knows of it), or `{ config }` for the
 *                                    comment defaults.
 * @param {string}  [mode]            `create` or `edit`.
 * @param {boolean} [isGeneralConfig] Whether the form edits the comment defaults (nothing is loaded).
 * @param {string}  [variant]         `admin` or `editor`.
 * @return {Object} `formData`, `loading` (loading or saving), `ready` (the post is loaded), `error`,
 * `validationErrors`, `handleChange`, `handleNumberChange`, `validateForm`, `setError`, `setLoading` and
 * `reset( initialData )` (starts again from other data, without problems or error; the comment defaults after a save
 * or a cancel).
 */
export default function usePostForm(
	initialData = {},
	mode = 'create',
	isGeneralConfig = false,
	variant = 'admin'
) {
	const { t } = useTranslation();
	const [ formData, setFormData ] = useState( () =>
		getDefaultFormData( initialData )
	);
	const [ loading, setLoading ] = useState( () =>
		loadsPost( initialData, mode, isGeneralConfig )
	);
	const [ ready, setReady ] = useState(
		() => ! loadsPost( initialData, mode, isGeneralConfig )
	);
	const [ error, setError ] = useState( null );
	const [ validationErrors, setValidationErrors ] = useState( {} );
	const loadInitiated = useRef( false );

	useEffect( () => {
		if ( ! loadsPost( initialData, mode, isGeneralConfig ) ) {
			setLoading( false );
			setReady( true );
			return;
		}
		if ( loadInitiated.current ) {
			return;
		}
		loadInitiated.current = true;
		( async () => {
			try {
				setLoading( true );
				const response = await getPost(
					initialData.entity,
					initialData.cid,
					initialData
				);
				setFormData(
					getDefaultFormData( { ...initialData, ...response.data } )
				);
			} catch ( err ) {
				// A draft in the post editor: the form keeps the settings it was given.
				if ( ! startsFromInitialData( err, variant, initialData ) ) {
					setError(
						err.response?.data?.error ||
							t( 'postForm.errorLoading' )
					);
				}
			} finally {
				setLoading( false );
				setReady( true );
			}
		} )();
		// The original loads once per entity; the rest of initialData only seeds the request.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ mode, initialData?.entity, isGeneralConfig, t ] );

	const handleChange = useCallback( ( e ) => {
		const { name } = e.target;
		setFormData( ( previous ) => changeFormData( previous, e.target ) );
		setValidationErrors( ( previous ) => ( {
			...previous,
			[ name.split( '.' ).pop() ]: false,
		} ) );
	}, [] );

	const handleNumberChange = useCallback(
		( e ) => {
			const { name, value } = e.target;
			handleChange( {
				target: {
					name,
					value: value === '' ? '' : Number( value ),
					type: 'number',
				},
			} );
		},
		[ handleChange ]
	);

	const validateForm = useCallback( () => {
		const errors = validatePostForm(
			formData,
			{ mode, isGeneralConfig, variant },
			t
		);
		setValidationErrors( errors );
		return Object.keys( errors ).length === 0;
	}, [ formData, mode, isGeneralConfig, variant, t ] );

	const reset = useCallback( ( data = {} ) => {
		setFormData( getDefaultFormData( data ) );
		setValidationErrors( {} );
		setError( null );
	}, [] );

	return {
		formData,
		loading,
		ready,
		error,
		validationErrors,
		handleChange,
		handleNumberChange,
		validateForm,
		setError,
		setLoading,
		reset,
	};
}
