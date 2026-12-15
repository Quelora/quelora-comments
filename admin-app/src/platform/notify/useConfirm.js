/**
 * Asks the user to confirm an action, in place of the dashboard's `Swal.fire( { showCancelButton } )`.
 *
 * SPDX-License-Identifier: MIT
 */
import { useNotifyStore } from './useNotifyStore';

/**
 * @return {(options: {title?: string, text?: string, confirmText?: string, cancelText?: string, tone?: string}) => Promise<boolean>}
 *         `confirm`, which resolves true on OK and false on Cancel, Escape or a click outside. Every option is text.
 */
export function useConfirm() {
	return useNotifyStore().confirm;
}
