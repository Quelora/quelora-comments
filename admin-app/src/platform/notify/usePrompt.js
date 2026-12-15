/**
 * Asks the user for a text, in place of the dashboard's `Swal.fire( { input: 'text' | 'textarea' } )`.
 *
 * SPDX-License-Identifier: MIT
 */
import { useNotifyStore } from './useNotifyStore';

/**
 * @return {(options: Object) => Promise<string|null>} `prompt( { title, text, label, placeholder, defaultValue,
 *         multiline, required, maxLength, confirmText, cancelText } )`, which resolves with the text, or null on
 *         Cancel, Escape or a click outside. Every option is text.
 */
export function usePrompt() {
	return useNotifyStore().prompt;
}
