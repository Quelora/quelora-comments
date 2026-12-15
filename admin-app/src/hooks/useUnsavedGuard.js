/**
 * Asks before unsaved changes are lost: while `dirty`, leaving for a route the form does not keep asks first (the
 * app's links and the browser's Back, through the router's guard), and a reload or a link out of the app gets the
 * browser's own warning. The Settings tab (decision D117) and the Gamification tab use it.
 *
 * SPDX-License-Identifier: MIT
 */
import { useEffect, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { useConfirm } from '../platform/notify/useConfirm';
import { guardNavigation, navigate } from '../platform/router/navigate';

/**
 * @param {boolean}                     dirty   Whether something is unsaved.
 * @param {(params: Object) => boolean} [keeps] Whether a route keeps the unsaved values (moving there needs no
 *                                              question); none by default.
 */
export default function useUnsavedGuard( dirty, keeps ) {
	const { t } = useTranslation();
	const confirm = useConfirm();
	const dirtyRef = useRef( dirty );
	const keepsRef = useRef( keeps );
	useEffect( () => {
		dirtyRef.current = dirty;
		keepsRef.current = keeps;
	}, [ dirty, keeps ] );

	useEffect(
		() =>
			guardNavigation( ( params, options ) => {
				if (
					! dirtyRef.current ||
					( keepsRef.current && keepsRef.current( params ) )
				) {
					return true;
				}
				confirm( {
					title: t( 'admin.settings.leave_title' ),
					text: t( 'admin.settings.leave_text' ),
					confirmText: t( 'admin.settings.leave_confirm' ),
					cancelText: t( 'admin.settings.leave_cancel' ),
					tone: 'danger',
				} ).then( ( leave ) => {
					if ( leave ) {
						navigate( params, { ...options, force: true } );
					}
				} );
				return false;
			} ),
		[ confirm, t ]
	);

	useEffect( () => {
		if ( ! dirty ) {
			return undefined;
		}
		const warn = ( event ) => {
			event.preventDefault();
			// Older browsers show the prompt only when returnValue is set.
			event.returnValue = '';
		};
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ dirty ] );
}
