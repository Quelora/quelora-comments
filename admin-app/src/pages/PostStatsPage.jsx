/**
 * Post analytics (`tab=analytics&section=posts`, specs/admin-ui-porting.md T17): the posts created in the range with
 * their counters (T2), and the interactions per hour of the posts compared (T3). Ported from quelora-dashboard
 * (src/pages/PostStatsPage.jsx).
 *
 * Port changes:
 * - One view, the evolution chart: the geographic tab is not ported (decision D48), so there are no tabs.
 * - No client selector (one site, decision D45) and no `document.title`. The date range belongs to the analytics
 *   tab (AnalyticsPage), so it stays when the section changes.
 * - Real-time mode refreshes every 30 seconds instead of 5, and not while the browser tab is hidden (usePolling,
 *   decision D59).
 * - At most five posts are compared (the original's message for it existed, the limit did not): each one is a
 *   request on every refresh.
 * - A response that arrives after a newer request was sent is dropped (the original deduplicated requests by
 *   time), and a failure to load the list shows the API's message.
 *
 * SPDX-License-Identifier: MIT
 */
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Alert, Box, CircularProgress, Typography } from '@mui/material';
import { fetchPostAnalytics, fetchPostListStats } from '../api/stats';
import DateRangeSelector from '../components/Common/DateRangeSelector';
import PostStatsTable from '../components/Dashboard/PostStatsTable';
import PostTimeChart from '../components/Dashboard/PostTimeChart';
import RefreshStatus from '../components/Dashboard/RefreshStatus';
import {
	MAX_COMPARED,
	POST_STATS_LIST,
	comparedAfterLoad,
	nextSort,
	toggleCompared,
} from '../components/Dashboard/statsData';
import { failureText } from '../components/Moderation/moderationText';
import useDebounce from '../hooks/useDebounce';
import usePolling from '../hooks/usePolling';
import { useNotify } from '../platform/notify/useNotify';

/**
 * @param {Object}                                          props
 * @param {{dateFrom: Date, dateTo: Date}}                  props.dateRange         The analytics tab's range.
 * @param {(range: {dateFrom: Date, dateTo: Date}) => void} props.onDateRangeChange Changes it.
 * @return {Element} The screen.
 */
const PostStatsPage = ( { dateRange, onDateRangeChange } ) => {
	const { t } = useTranslation();
	const notify = useNotify();

	const [ postStats, setPostStats ] = useState( [] );
	const [ pagination, setPagination ] = useState( POST_STATS_LIST );
	const [ loadingTable, setLoadingTable ] = useState( true );
	const [ error, setError ] = useState( null );
	const [ selected, setSelected ] = useState( [] );
	const [ analyzed, setAnalyzed ] = useState( {} );
	const [ loadingAnalytics, setLoadingAnalytics ] = useState( false );
	const [ chartMetric, setChartMetric ] = useState( 'total' );
	const [ isRealTimeActive, setIsRealTimeActive ] = useState( false );
	const [ lastUpdated, setLastUpdated ] = useState( null );

	const lastListRequest = useRef( 0 );
	const lastAnalyticsRequest = useRef( 0 );
	const debouncedSelected = useDebounce( selected, 300 );
	const { currentPage, limit, sortBy, sortOrder } = pagination;

	const loadList = useCallback(
		async ( isBackground ) => {
			const request = ++lastListRequest.current;
			if ( ! isBackground ) {
				setLoadingTable( true );
			}
			try {
				const res = await fetchPostListStats( null, {
					page: currentPage,
					limit,
					sortBy,
					sortOrder,
					dateFrom: dateRange.dateFrom,
					dateTo: dateRange.dateTo,
				} );
				if ( request !== lastListRequest.current ) {
					return;
				}
				const rows = res.data || [];
				setPostStats( rows );
				setError( null );
				setPagination( ( prev ) => ( { ...prev, ...res.pagination } ) );
				if ( ! isBackground ) {
					setSelected( ( prev ) =>
						comparedAfterLoad( rows, prev, currentPage )
					);
				}
				setLastUpdated( new Date() );
			} catch ( err ) {
				if ( request === lastListRequest.current && ! isBackground ) {
					setPostStats( [] );
					setError( failureText( err, t( 'common.error' ) ) );
				}
			} finally {
				if ( request === lastListRequest.current && ! isBackground ) {
					setLoadingTable( false );
				}
			}
		},
		[ currentPage, limit, sortBy, sortOrder, dateRange, t ]
	);

	const loadAnalytics = useCallback(
		async ( entities, isBackground ) => {
			const request = ++lastAnalyticsRequest.current;
			if ( entities.length === 0 ) {
				setAnalyzed( {} );
				setLoadingAnalytics( false );
				return;
			}
			if ( ! isBackground ) {
				setLoadingAnalytics( true );
			}
			const results = await Promise.all(
				entities.map( ( entity ) =>
					fetchPostAnalytics( entity, null, dateRange )
						.then( ( data ) => [ entity, data ] )
						.catch( () => [ entity, null ] )
				)
			);
			if ( request !== lastAnalyticsRequest.current ) {
				return;
			}
			setAnalyzed(
				Object.fromEntries( results.filter( ( [ , data ] ) => data ) )
			);
			setLastUpdated( new Date() );
			setLoadingAnalytics( false );
		},
		[ dateRange ]
	);

	useEffect( () => {
		loadList( false );
	}, [ loadList ] );

	useEffect( () => {
		loadAnalytics( debouncedSelected, false );
	}, [ debouncedSelected, loadAnalytics ] );

	usePolling(
		() => {
			loadList( true );
			loadAnalytics( selected, true );
		},
		{ enabled: isRealTimeActive }
	);

	const handleDateRangeChange = useCallback(
		( range ) => {
			setIsRealTimeActive( false );
			setPagination( ( prev ) => ( { ...prev, currentPage: 1 } ) );
			onDateRangeChange( range );
		},
		[ onDateRangeChange ]
	);

	const handleRealTimeToggle = useCallback(
		( isActive ) => {
			setIsRealTimeActive( isActive );
			if ( isActive ) {
				loadList( true );
				loadAnalytics( selected, true );
			}
		},
		[ loadList, loadAnalytics, selected ]
	);

	const handleTogglePost = useCallback(
		( entity ) => {
			const next = toggleCompared( selected, entity );
			if ( next.refused ) {
				notify(
					t( 'dashboard.postStats.maxSelectionReached', {
						max: MAX_COMPARED,
					} ),
					'warning'
				);
				return;
			}
			setSelected( next.selected );
			setAnalyzed( ( prev ) =>
				Object.fromEntries(
					Object.entries( prev ).filter( ( [ id ] ) =>
						next.selected.includes( id )
					)
				)
			);
		},
		[ selected, notify, t ]
	);

	const postTitlesMap = useMemo(
		() =>
			Object.fromEntries(
				postStats.map( ( post ) => [ post.entity, post.title ] )
			),
		[ postStats ]
	);

	return (
		<Box sx={ { flexGrow: 1 } } data-testid="qlc-post-stats">
			<Typography variant="h4" sx={ { mb: 2 } }>
				{ t( 'dashboard.postStats.title' ) }
			</Typography>

			<Box
				sx={ {
					display: 'flex',
					flexDirection: 'column',
					alignItems: 'flex-end',
					mb: 3,
				} }
			>
				<DateRangeSelector
					onRangeChange={ handleDateRangeChange }
					dateFrom={ dateRange.dateFrom }
					dateTo={ dateRange.dateTo }
					isRealTimeActive={ isRealTimeActive }
					onRealTimeToggle={ handleRealTimeToggle }
				/>
				<RefreshStatus
					isRealTimeActive={ isRealTimeActive }
					lastUpdated={ lastUpdated }
				/>
			</Box>

			{ error && (
				<Alert severity="error" sx={ { mb: 2 } }>
					{ error }
				</Alert>
			) }

			<Box sx={ { mb: 2, borderBottom: 1, borderColor: 'divider' } }>
				<Typography
					variant="h6"
					sx={ { mb: 1, fontSize: '1rem', color: 'text.secondary' } }
				>
					{ t( 'dashboard.postStats.currentlyComparing' ) }:{ ' ' }
					<Box
						component="span"
						sx={ { color: 'text.primary', fontWeight: 500 } }
						data-testid="qlc-post-stats-compared"
					>
						{ selected.length > 0
							? selected
									.map(
										( id ) =>
											postTitlesMap[ id ] ||
											t( 'common.loading' )
									)
									.join( ', ' )
							: t( 'dashboard.postStats.selectPostPrompt' ) }
					</Box>
				</Typography>
			</Box>

			<Box sx={ { minHeight: 400, mb: 2 } }>
				<PostTimeChart
					analyzedPostsData={ analyzed }
					postTitlesMap={ postTitlesMap }
					loading={ loadingAnalytics && ! isRealTimeActive }
					chartMetric={ chartMetric }
					onMetricChange={ setChartMetric }
				/>
			</Box>

			{ loadingTable && ! isRealTimeActive ? (
				<Box
					sx={ { display: 'flex', justifyContent: 'center', mt: 4 } }
				>
					<CircularProgress />
				</Box>
			) : (
				<PostStatsTable
					data={ postStats }
					pagination={ pagination }
					handleSort={ ( column ) =>
						setPagination( ( prev ) => ( {
							...prev,
							...nextSort( prev, column ),
						} ) )
					}
					handlePageChange={ ( page ) =>
						setPagination( ( prev ) => ( {
							...prev,
							currentPage: page,
						} ) )
					}
					handleLimitChange={ ( newLimit ) =>
						setPagination( ( prev ) => ( {
							...prev,
							limit: newLimit,
							currentPage: 1,
						} ) )
					}
					selectedPostEntities={ selected }
					handleTogglePost={ handleTogglePost }
				/>
			) }
		</Box>
	);
};

export default PostStatsPage;
