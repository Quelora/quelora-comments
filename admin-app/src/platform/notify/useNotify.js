/**
 * Shows a short message, in place of the dashboard's timed `Swal.fire( { icon } )` popups and the settings page's
 * Snackbar.
 *
 * SPDX-License-Identifier: MIT
 */
import { useNotifyStore } from './useNotifyStore';

/**
 * @return {(message: string, severity?: 'success'|'info'|'warning'|'error') => void} `notify`.
 */
export function useNotify() {
	return useNotifyStore().notify;
}
