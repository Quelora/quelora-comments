/**
 * Calls a function at an interval while a page shows live data (the dashboard's real-time mode), in place of the
 * four `setInterval( …, 5000 )` blocks of the dashboard (specs/admin-ui-porting.md C11, §4.6).
 *
 * Against PHP on shared hosting a five-second poll per open tab is expensive, so decision D59 sets a 30-second
 * minimum, and polling pauses while the browser tab is hidden: nobody sees the numbers then. When the tab is shown
 * again the function runs at once, then at the interval.
 *
 * SPDX-License-Identifier: MIT
 */
import { useEffect, useRef } from 'react';

/**
 * The shortest interval, in milliseconds (decision D59).
 */
export const MIN_POLL_INTERVAL = 30000;

/**
 * @param {() => void} fn                   Called on every tick; the latest one passed is used.
 * @param {Object}     options
 * @param {boolean}    options.enabled      Whether to poll.
 * @param {number}     [options.intervalMs] Interval in milliseconds; at least MIN_POLL_INTERVAL.
 */
export default function usePolling(
	fn,
	{ enabled, intervalMs = MIN_POLL_INTERVAL }
) {
	const latest = useRef( fn );
	latest.current = fn;
	const interval = Math.max( MIN_POLL_INTERVAL, Number( intervalMs ) || 0 );

	useEffect( () => {
		if ( ! enabled ) {
			return undefined;
		}
		let timer = null;
		const start = () => {
			if ( timer === null ) {
				timer = setInterval( () => latest.current(), interval );
			}
		};
		const stop = () => {
			if ( timer !== null ) {
				clearInterval( timer );
				timer = null;
			}
		};
		const onVisibilityChange = () => {
			if ( document.hidden ) {
				stop();
			} else if ( timer === null ) {
				latest.current();
				start();
			}
		};

		if ( ! document.hidden ) {
			start();
		}
		document.addEventListener( 'visibilitychange', onVisibilityChange );
		return () => {
			stop();
			document.removeEventListener(
				'visibilitychange',
				onVisibilityChange
			);
		};
	}, [ enabled, interval ] );
}
