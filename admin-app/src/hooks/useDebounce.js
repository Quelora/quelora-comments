/**
 * A value that follows another after it has stopped changing for a delay. Ported from quelora-dashboard
 * (src/hooks/useDebounce.js), unchanged.
 *
 * SPDX-License-Identifier: MIT
 */
import { useState, useEffect } from 'react';

/**
 * @param {unknown} value The value to follow.
 * @param {number}  delay Milliseconds without change before it is taken.
 * @return {unknown} The debounced value.
 */
const useDebounce = ( value, delay ) => {
	const [ debouncedValue, setDebouncedValue ] = useState( value );

	useEffect( () => {
		const handler = setTimeout( () => {
			setDebouncedValue( value );
		}, delay );

		return () => {
			clearTimeout( handler );
		};
	}, [ value, delay ] );

	return debouncedValue;
};

export default useDebounce;
