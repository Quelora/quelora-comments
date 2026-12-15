/**
 * Reads the progress of one of the administrator's own long operations (an export, an upload's check, an import) every
 * few seconds while it runs, so the screen follows it and, after a reload, picks it up where the site is (task 5.9).
 *
 * Unlike the dashboard's live mode (usePolling, decision D59: 30 seconds at least), this runs only while an operation
 * the administrator started is under way and stops when it ends; each read is one small option read on the site, and
 * it also lets WP-Cron start the next job sooner. Paused while the browser tab is hidden; when it is shown again the
 * function runs at once.
 *
 * SPDX-License-Identifier: MIT
 */
import { useEffect, useRef } from 'react';
import { PROGRESS_INTERVAL } from '../components/Cloud/cloud';

/**
 * @param {() => Promise<unknown>|void} fn         Reads the progress; the latest one passed is used. The next read
 *                                                 waits for it to settle.
 * @param {boolean}                     enabled    Whether an operation runs.
 * @param {number}                      [interval] Milliseconds between two reads.
 */
export default function useProgressPoll(
	fn,
	enabled,
	interval = PROGRESS_INTERVAL
) {
	const latest = useRef( fn );
	latest.current = fn;

	useEffect( () => {
		if ( ! enabled ) {
			return undefined;
		}
		let timer = null;
		let stopped = false;
		let reading = false;
		const schedule = () => {
			if ( ! stopped && ! document.hidden ) {
				timer = setTimeout( tick, interval );
			}
		};
		const tick = async () => {
			timer = null;
			reading = true;
			try {
				await latest.current();
			} catch {
				// The screen shows its own error; the next read may succeed.
			}
			reading = false;
			schedule();
		};
		const onVisibilityChange = () => {
			if ( ! document.hidden && timer === null && ! reading ) {
				tick();
			} else if ( document.hidden && timer !== null ) {
				clearTimeout( timer );
				timer = null;
			}
		};
		schedule();
		document.addEventListener( 'visibilitychange', onVisibilityChange );
		return () => {
			stopped = true;
			if ( timer !== null ) {
				clearTimeout( timer );
			}
			document.removeEventListener(
				'visibilitychange',
				onVisibilityChange
			);
		};
	}, [ enabled, interval ] );
}
