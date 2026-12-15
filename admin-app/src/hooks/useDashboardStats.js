/**
 * The dashboard's figures (T1) over a date range, today by default, refreshed in real-time mode. Ported from
 * quelora-dashboard (src/hooks/useDashboardStats.js).
 *
 * Port changes:
 * - No client selector and no geographic data: one site (decision D45), no geolocation (decision D48).
 * - Real-time mode refreshes every 30 seconds instead of 5, and not while the browser tab is hidden (usePolling,
 *   decision D59).
 * - A response that arrives after a newer request was sent is dropped (the original deduplicated requests by time
 *   instead), and a failure is kept to be shown; the figures already shown stay.
 *
 * SPDX-License-Identifier: MIT
 */
import { useCallback, useEffect, useRef, useState } from 'react';
import { fetchStats } from '../api/stats';
import { lastDaysRange } from '../components/Dashboard/statsData';
import usePolling from './usePolling';

/**
 * @return {Object} `{ stats, dateRange, lastUpdated, error, isRealTimeActive, onDateRangeChange, onRealTimeToggle }`.
 */
export default function useDashboardStats() {
	const [ stats, setStats ] = useState( null );
	const [ dateRange, setDateRange ] = useState( () => lastDaysRange( 0 ) );
	const [ lastUpdated, setLastUpdated ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ isRealTimeActive, setIsRealTimeActive ] = useState( false );
	const lastRequest = useRef( 0 );

	const load = useCallback( async () => {
		const request = ++lastRequest.current;
		try {
			const data = await fetchStats(
				null,
				dateRange.dateFrom,
				dateRange.dateTo
			);
			if ( request === lastRequest.current ) {
				setStats( data );
				setError( null );
				setLastUpdated( new Date() );
			}
		} catch ( err ) {
			if ( request === lastRequest.current ) {
				setError( err );
			}
		}
	}, [ dateRange ] );

	useEffect( () => {
		load();
	}, [ load ] );

	usePolling( load, { enabled: isRealTimeActive } );

	const onDateRangeChange = useCallback( ( dateFrom, dateTo ) => {
		setIsRealTimeActive( false );
		setDateRange( { dateFrom, dateTo } );
	}, [] );

	const onRealTimeToggle = useCallback(
		( isActive ) => {
			setIsRealTimeActive( isActive );
			if ( isActive ) {
				load();
			}
		},
		[ load ]
	);

	return {
		stats,
		dateRange,
		lastUpdated,
		error,
		isRealTimeActive,
		onDateRangeChange,
		onRealTimeToggle,
	};
}
