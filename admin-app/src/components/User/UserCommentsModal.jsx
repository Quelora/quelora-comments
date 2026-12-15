/**
 * A member's activity (specs/admin-ui-porting.md T15): the statistics of what they wrote over a date range (U2) and
 * the list of their comments with a search (U3). Ported from quelora-dashboard
 * (src/components/User/UserCommentsModal.jsx), same layout.
 *
 * Port changes:
 * - Two tabs: the Nolan analysis is not ported (admin-api.md U4) and the reputation log is version 2 (U5).
 * - Real-time mode refreshes the statistics every 30 seconds instead of 5, and not while the browser tab is hidden
 *   (usePolling, decision D59).
 * - "View Post" opens the post's comments in the Posts tab (`view=comments&post=<_id>`) and is translated; a
 *   comment whose post is gone has no link.
 * - Chart days are U2's UTC days, shown as such (the original showed them in local time, a day early west of UTC).
 * - A failure to load shows the API's message; the original kept it without showing it.
 * - A response that arrives after a newer request was sent is dropped.
 * - The dialog is named by the member's name alone (not the avatar's letter, their id and the close button).
 *
 * SPDX-License-Identifier: MIT
 */
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Alert,
	Avatar,
	Box,
	CircularProgress,
	Dialog,
	DialogContent,
	DialogTitle,
	Grid,
	IconButton,
	Link,
	List,
	Paper,
	Stack,
	Tab,
	TablePagination,
	Tabs,
	TextField,
	Typography,
	useTheme,
} from '@mui/material';
import {
	Autorenew as AutoRenewIcon,
	Close as CloseIcon,
	Comment as CommentIcon,
	Reply as ReplyIcon,
	ThumbUp as ThumbUpIcon,
} from '@mui/icons-material';
import {
	Area,
	AreaChart,
	CartesianGrid,
	ResponsiveContainer,
	Tooltip as RechartsTooltip,
	XAxis,
	YAxis,
} from 'recharts';
import { getCommentsListByUser, getUserCommentStats } from '../../api/users';
import useDebounce from '../../hooks/useDebounce';
import usePolling from '../../hooks/usePolling';
import { navigate } from '../../platform/router/navigate';
import DateRangeSelector from '../Common/DateRangeSelector';
import StatsCard from '../Dashboard/StatsCard';
import { failureText } from '../Moderation/moderationText';
import {
	COMMENTS_TAB,
	STATS_TAB,
	defaultStatsRange,
	pollsStats,
	statsChartData,
} from './userList';

/**
 * @param {Object}          props
 * @param {React.ReactNode} props.children The panel's content.
 * @param {number}          props.value    The current tab.
 * @param {number}          props.index    The panel's tab.
 * @return {Element} The panel.
 */
const TabPanel = ( { children, value, index } ) => (
	<div
		role="tabpanel"
		hidden={ value !== index }
		style={ { height: '100%' } }
	>
		{ value === index && (
			<Box sx={ { p: { xs: 1, sm: 3 }, height: '100%' } }>
				{ children }
			</Box>
		) }
	</div>
);

/**
 * A chart day, shown as the UTC day it is.
 *
 * @param {Date} date The day's start, in UTC.
 * @return {string} The day in the browser's format.
 */
const formatDay = ( date ) =>
	date.toLocaleDateString( undefined, { timeZone: 'UTC' } );

/**
 * @param {Object}     props
 * @param {boolean}    props.open         Whether the modal is open.
 * @param {() => void} props.onClose      Closes it.
 * @param {Object}     props.user         The member (U1 `ProfileRow`).
 * @param {number}     [props.initialTab] The tab to open.
 * @return {Element} The modal.
 */
export default function UserCommentsModal( {
	open,
	onClose,
	user,
	initialTab = STATS_TAB,
} ) {
	const { t } = useTranslation();
	const chartColor = useTheme().wp.chart.likes;
	const [ tab, setTab ] = useState( initialTab );

	const [ stats, setStats ] = useState( null );
	const [ loadingStats, setLoadingStats ] = useState( false );
	const [ dateRange, setDateRange ] = useState( defaultStatsRange );
	const [ isRealTimeActive, setIsRealTimeActive ] = useState( false );
	const lastStatsRequest = useRef( 0 );

	const [ comments, setComments ] = useState( [] );
	const [ loadingList, setLoadingList ] = useState( false );
	const [ listPagination, setListPagination ] = useState( {
		page: 0,
		limit: 10,
		totalItems: 0,
	} );
	const [ searchTerm, setSearchTerm ] = useState( '' );
	const debouncedSearchTerm = useDebounce( searchTerm, 500 );
	const lastListRequest = useRef( 0 );

	const [ error, setError ] = useState( null );
	const author = user?.author;

	useEffect( () => {
		if ( open ) {
			setTab( initialTab );
		}
	}, [ initialTab, open ] );

	const handleTabChange = ( event, newValue ) => {
		setTab( newValue );
		setError( null );
	};

	const fetchUserStats = useCallback(
		async ( isBackground = false ) => {
			if ( ! open || ! author ) {
				return;
			}
			const request = ++lastStatsRequest.current;
			if ( ! isBackground ) {
				setLoadingStats( true );
			}
			try {
				const response = await getUserCommentStats(
					author,
					null,
					dateRange
				);
				if (
					request === lastStatsRequest.current &&
					response.success
				) {
					setStats( response.data.stats );
				}
			} catch ( err ) {
				if ( ! isBackground && request === lastStatsRequest.current ) {
					setError( failureText( err, t( 'common.error' ) ) );
				}
			} finally {
				if ( ! isBackground && request === lastStatsRequest.current ) {
					setLoadingStats( false );
				}
			}
		},
		[ open, author, dateRange, t ]
	);

	useEffect( () => {
		fetchUserStats( false );
	}, [ fetchUserStats ] );

	usePolling( () => fetchUserStats( true ), {
		enabled: pollsStats( { realTime: isRealTimeActive, open, tab } ),
	} );

	useEffect( () => {
		if ( ! open || tab !== COMMENTS_TAB || ! author ) {
			return;
		}
		const request = ++lastListRequest.current;
		setLoadingList( true );
		getCommentsListByUser( author, null, {
			page: listPagination.page + 1,
			limit: listPagination.limit,
			search: debouncedSearchTerm,
		} )
			.then( ( res ) => {
				if ( request !== lastListRequest.current ) {
					return;
				}
				setComments( res.data.comments );
				setListPagination( ( prev ) => ( {
					...prev,
					totalItems: res.data.pagination.totalItems,
				} ) );
			} )
			.catch( ( err ) => {
				if ( request === lastListRequest.current ) {
					setError( failureText( err, t( 'common.error' ) ) );
				}
			} )
			.finally( () => {
				if ( request === lastListRequest.current ) {
					setLoadingList( false );
				}
			} );
	}, [
		open,
		tab,
		author,
		listPagination.page,
		listPagination.limit,
		debouncedSearchTerm,
		t,
	] );

	const handleModalClose = () => {
		setIsRealTimeActive( false );
		setTab( STATS_TAB );
		onClose();
	};

	const handleViewPost = ( postId ) => {
		navigate( { tab: 'posts', view: 'comments', post: postId } );
		handleModalClose();
	};

	const chartData = useMemo(
		() => statsChartData( stats?.chartData, formatDay ),
		[ stats ]
	);

	return (
		<Dialog
			open={ open }
			onClose={ handleModalClose }
			fullWidth
			maxWidth="md"
			aria-labelledby="qlc-user-modal-title"
			data-testid="qlc-user-modal"
		>
			<DialogTitle
				id="qlc-user-modal-heading"
				sx={ {
					display: 'flex',
					justifyContent: 'space-between',
					alignItems: 'center',
				} }
			>
				<Box sx={ { display: 'flex', alignItems: 'center', gap: 1.5 } }>
					<Avatar
						src={ user?.picture || undefined }
						alt=""
						aria-hidden
					>
						{ user?.name?.charAt( 0 ) }
					</Avatar>
					<Box>
						<Typography
							variant="h6"
							component="span"
							sx={ { lineHeight: 1.2, display: 'block' } }
							id="qlc-user-modal-title"
							data-testid="qlc-user-modal-name"
						>
							{ user?.name || t( 'users.noName' ) }
						</Typography>
						<Typography variant="caption" color="text.secondary">
							{ author }
						</Typography>
					</Box>
				</Box>
				<IconButton
					onClick={ handleModalClose }
					aria-label={ t( 'comments.close' ) }
					data-testid="qlc-user-modal-close"
				>
					<CloseIcon />
				</IconButton>
			</DialogTitle>

			<DialogContent dividers sx={ { p: 0 } }>
				<Tabs
					value={ tab }
					onChange={ handleTabChange }
					variant="fullWidth"
					sx={ { borderBottom: 1, borderColor: 'divider' } }
				>
					<Tab
						icon={ <AutoRenewIcon /> }
						iconPosition="start"
						label={ t( 'users.statsTab' ) }
						data-testid="qlc-user-modal-stats-tab"
					/>
					<Tab
						icon={ <CommentIcon /> }
						iconPosition="start"
						label={ t( 'users.commentsListTab' ) }
						data-testid="qlc-user-modal-comments-tab"
					/>
				</Tabs>

				{ error && (
					<Alert
						severity="error"
						sx={ { m: 2 } }
						data-testid="qlc-user-modal-error"
					>
						{ error }
					</Alert>
				) }

				<TabPanel value={ tab } index={ STATS_TAB }>
					<Box
						sx={ {
							display: 'flex',
							justifyContent: 'flex-end',
							mb: 2,
						} }
					>
						<DateRangeSelector
							onRangeChange={ ( newRange ) => {
								setIsRealTimeActive( false );
								setDateRange( newRange );
							} }
							dateFrom={ dateRange.dateFrom }
							dateTo={ dateRange.dateTo }
							isRealTimeActive={ isRealTimeActive }
							onRealTimeToggle={ setIsRealTimeActive }
						/>
					</Box>
					{ loadingStats && ! stats ? (
						<CircularProgress />
					) : (
						<Stack spacing={ 3 }>
							<Grid container spacing={ 2 }>
								<Grid size={ { xs: 12, sm: 4 } }>
									<StatsCard
										title="users.totalComments"
										value={ stats?.totalComments }
										icon={ <CommentIcon /> }
										testId="qlc-user-stats-comments"
									/>
								</Grid>
								<Grid size={ { xs: 12, sm: 4 } }>
									<StatsCard
										title="users.likesReceived"
										value={ stats?.totalLikesReceived }
										icon={ <ThumbUpIcon /> }
										testId="qlc-user-stats-likes"
									/>
								</Grid>
								<Grid size={ { xs: 12, sm: 4 } }>
									<StatsCard
										title="users.repliesReceived"
										value={ stats?.totalRepliesReceived }
										icon={ <ReplyIcon /> }
										testId="qlc-user-stats-replies"
									/>
								</Grid>
							</Grid>
							<Box
								sx={ { height: 300 } }
								data-testid="qlc-user-stats-chart"
							>
								<ResponsiveContainer width="100%" height="100%">
									<AreaChart data={ chartData }>
										<CartesianGrid strokeDasharray="3 3" />
										<XAxis dataKey="date" />
										<YAxis allowDecimals={ false } />
										<RechartsTooltip />
										<Area
											type="monotone"
											dataKey="count"
											stroke={ chartColor }
											fill={ chartColor }
										/>
									</AreaChart>
								</ResponsiveContainer>
							</Box>
						</Stack>
					) }
				</TabPanel>

				<TabPanel value={ tab } index={ COMMENTS_TAB }>
					<TextField
						fullWidth
						size="small"
						placeholder={ t( 'clientPosts.search' ) }
						value={ searchTerm }
						onChange={ ( e ) => {
							setSearchTerm( e.target.value );
							setListPagination( ( prev ) => ( {
								...prev,
								page: 0,
							} ) );
						} }
						inputProps={ {
							'aria-label': t( 'users.search' ),
							'data-testid': 'qlc-user-comments-search',
						} }
						sx={ { mb: 2 } }
					/>
					{ loadingList ? (
						<CircularProgress />
					) : (
						<>
							<List data-testid="qlc-user-comments">
								{ comments.map( ( c ) => (
									<Paper
										key={ c._id }
										sx={ { p: 2, mb: 1 } }
										data-testid="qlc-user-comment"
										data-id={ c._id }
									>
										<Typography
											variant="body2"
											dir="auto"
											data-testid="qlc-user-comment-text"
										>
											{ c.text }
										</Typography>
										<Typography
											variant="caption"
											color="text.secondary"
										>
											{ new Date(
												c.created_at
											).toLocaleString() }
										</Typography>
										{ c.post?._id && (
											<Link
												component="button"
												variant="caption"
												onClick={ () =>
													handleViewPost( c.post._id )
												}
												sx={ {
													display: 'block',
													mt: 0.5,
												} }
												data-testid="qlc-user-comment-view"
											>
												{ t( 'reports.viewComment' ) }
											</Link>
										) }
									</Paper>
								) ) }
							</List>
							<TablePagination
								component="div"
								count={ listPagination.totalItems }
								page={ listPagination.page }
								rowsPerPage={ listPagination.limit }
								onPageChange={ ( e, p ) =>
									setListPagination( ( prev ) => ( {
										...prev,
										page: p,
									} ) )
								}
								onRowsPerPageChange={ ( e ) =>
									setListPagination( ( prev ) => ( {
										...prev,
										limit: Number( e.target.value ),
										page: 0,
									} ) )
								}
								labelRowsPerPage={ t( 'common.rowsPerPage' ) }
								data-testid="qlc-user-comments-pagination"
							/>
						</>
					) }
				</TabPanel>
			</DialogContent>
		</Dialog>
	);
}
