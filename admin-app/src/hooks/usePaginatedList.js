/**
 * The state of a paginated, sortable, filterable list fed by an API function: the hook behind the posts, trash,
 * reports and users pages and the user's comments. Ported from quelora-dashboard (src/hooks/usePaginatedList.js).
 *
 * The response parsing (`dataKey`, `paginationKey`, `totalItems`) is the list contract the admin API answers
 * (specs/admin-api.md). Text filters are debounced 500 ms; any filter or sort change goes back to the first page.
 *
 * Port changes (specs/admin-ui-porting.md §2.3, decision D45):
 * - One site: the `cid` argument is kept so the ported pages call the hook unchanged, and defaults to the site's
 *   pseudo-cid `local`. The API functions ignore it. The client selector's `handleCidChange` and the browser
 *   storage of the selected client (`embedStorage`) are gone.
 * - A response that arrives after a newer request was sent is dropped, so a slow page cannot overwrite a newer
 *   filter's results.
 *
 * SPDX-License-Identifier: MIT
 */
import { useState, useEffect, useCallback, useRef } from 'react';
import { SITE_CID } from '../platform/site';

const DEBOUNCE_DELAY = 500;

/**
 * @param {string} order `asc` or `desc`.
 * @return {string} The other one.
 */
const reversed = ( order ) => ( order === 'desc' ? 'asc' : 'desc' );

/**
 * The API function receives `( cid, params )` with params `{ page, limit, search, sort, order, …filters }`, `page`
 * 1-based. The configuration is `{ limit, search, sort, order, filters, dataKey, paginationKey }`.
 *
 * @param {(cid: string, params: Object) => Promise<Object>} fetchApiFn      The API function.
 * @param {string}                                           [initialCid]    The cid to pass on (default `local`).
 * @param {Object}                                           [initialConfig] The list's configuration.
 * @return {Object} The list's state and handlers.
 */
const usePaginatedList = ( fetchApiFn, initialCid, initialConfig = {} ) => {
	const [ data, setData ] = useState( [] );
	const [ loading, setLoading ] = useState( false );
	const [ error, setError ] = useState( null );
	const [ selectedCid, setSelectedCid ] = useState(
		() => initialCid || SITE_CID
	);
	const [ refreshKey, setRefreshKey ] = useState( 0 );

	const [ pagination, setPagination ] = useState( {
		page: 0,
		limit: initialConfig.limit || 10,
		total: 0,
	} );

	const [ filters, setFilters ] = useState( {
		search: initialConfig.search || '',
		sort: initialConfig.sort || 'created_at',
		order: initialConfig.order || 'desc',
		...initialConfig.filters,
	} );

	const [ tempInputs, setTempInputs ] = useState( {
		search: filters.search,
		category: filters.category || '',
	} );

	const debounceTimeout = useRef( null );
	const lastRequest = useRef( 0 );

	const { dataKey = 'posts', paginationKey = 'pagination' } = initialConfig;

	const fetchData = useCallback( async () => {
		if ( ! selectedCid ) {
			return;
		}
		// refreshKey is read so that forceRefresh() makes a new fetchData and the effect below loads again.
		const request = refreshKey >= 0 ? ++lastRequest.current : 0;

		try {
			setLoading( true );
			setError( null );

			const response = await fetchApiFn( selectedCid, {
				page: pagination.page + 1,
				limit: pagination.limit,
				...filters,
			} );
			if ( request !== lastRequest.current ) {
				return;
			}

			const responseData =
				response[ dataKey ] ||
				response.data?.[ dataKey ] ||
				response.data?.posts ||
				response.data?.users ||
				[];
			const responsePagination =
				response[ paginationKey ] ||
				response.data?.[ paginationKey ] ||
				response.data?.pagination ||
				{};

			setData( responseData );
			setPagination( ( prev ) => ( {
				...prev,
				total: responsePagination.totalItems || 0,
				sort: filters.sort,
				order: filters.order,
			} ) );
		} catch ( err ) {
			if ( request !== lastRequest.current ) {
				return;
			}
			setError( err.response?.data?.error || 'Error fetching data' );
			setData( [] );
		} finally {
			if ( request === lastRequest.current ) {
				setLoading( false );
			}
		}
	}, [
		selectedCid,
		pagination.page,
		pagination.limit,
		filters,
		fetchApiFn,
		dataKey,
		paginationKey,
		refreshKey,
	] );

	useEffect( () => {
		fetchData();
	}, [ fetchData ] );

	useEffect(
		() => () => {
			if ( debounceTimeout.current ) {
				clearTimeout( debounceTimeout.current );
			}
		},
		[]
	);

	const handleFilterChange = useCallback( ( filterName, value ) => {
		setFilters( ( prev ) => ( { ...prev, [ filterName ]: value } ) );
		setPagination( ( prev ) => ( { ...prev, page: 0 } ) );
	}, [] );

	const handleDebouncedFilterChange = useCallback(
		( filterName, value ) => {
			setTempInputs( ( prev ) => ( { ...prev, [ filterName ]: value } ) );

			if ( debounceTimeout.current ) {
				clearTimeout( debounceTimeout.current );
			}

			debounceTimeout.current = setTimeout( () => {
				handleFilterChange( filterName, value );
			}, DEBOUNCE_DELAY );
		},
		[ handleFilterChange ]
	);

	const handleSortChange = useCallback( ( key ) => {
		setFilters( ( prev ) => ( {
			...prev,
			sort: key,
			order: prev.sort === key ? reversed( prev.order ) : prev.order,
		} ) );
		setPagination( ( prev ) => ( { ...prev, page: 0 } ) );
	}, [] );

	const handleOrderToggle = useCallback( () => {
		setFilters( ( prev ) => ( {
			...prev,
			order: reversed( prev.order ),
		} ) );
	}, [] );

	const handlePageChange = useCallback( ( event, newPage ) => {
		setPagination( ( prev ) => ( { ...prev, page: newPage } ) );
	}, [] );

	const handleLimitChange = useCallback( ( event ) => {
		setPagination( ( prev ) => ( {
			...prev,
			limit: parseInt( event.target.value, 10 ),
			page: 0,
		} ) );
	}, [] );

	const forceRefresh = useCallback( () => {
		setRefreshKey( ( prev ) => prev + 1 );
	}, [] );

	return {
		data,
		loading,
		error,
		pagination,
		filters,
		tempInputs,
		selectedCid,
		fetchData,
		forceRefresh,
		handleFilterChange,
		handleDebouncedFilterChange,
		handleSortChange,
		handleOrderToggle,
		handlePageChange,
		handleLimitChange,
		setSelectedCid,
		setTempInputs,
		setError,
		setLoading,
		setData,
		setPagination,
	};
};

export default usePaginatedList;
