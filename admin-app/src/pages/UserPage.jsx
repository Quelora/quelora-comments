/**
 * The Users tab (`tab=users`, specs/admin-ui-porting.md T15): the site's members with their names, e-mail address,
 * counters, ban state and join date, searched by name and sorted, with pages; per member, ban or unban, and the
 * statistics and comments modal. Ported from quelora-dashboard (src/pages/UserPage.jsx), same layout.
 *
 * Port changes:
 * - No client selector (one site, decision D45) and no push notification button (push is out of scope, Q10).
 * - No city / country column: geolocation is out of scope (Q7), so U1's `location` is always empty.
 * - The confirmations and results are the app's text-only dialogs and notices: a name with markup shows as written
 *   (defect C2). A failure shows the API's message.
 * - The list sends the sort and the order (the original's API function left them out, so the sort controls did
 *   nothing), and the date column sorts by `created_at` (the original sent `date`, which no profile has).
 * - The search keeps letters of every script (userList.js `cleanTextInput`).
 * - Plugin addition (decision D145): per member, "Clear profile links" removes their social accounts (local mode
 *   only: in cloud mode the profiles are the cloud's).
 *
 * SPDX-License-Identifier: MIT
 */
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Avatar,
	Box,
	Chip,
	CircularProgress,
	IconButton,
	MenuItem,
	Paper,
	Stack,
	TableCell,
	TableRow,
	TextField,
	Tooltip,
	Typography,
	styled,
} from '@mui/material';
import {
	ArrowDownward as ArrowDownwardIcon,
	ArrowUpward as ArrowUpwardIcon,
	Block as BlockIcon,
	Bookmark as BookmarkIcon,
	CheckCircle as CheckCircleIcon,
	Comment as CommentIcon,
	Email as EmailIcon,
	Favorite as FavoriteIcon,
	FilterList as FilterListIcon,
	LinkOff as LinkOffIcon,
	People as PeopleIcon,
	QueryStats as QueryStatsIcon,
	Refresh as RefreshIcon,
	Search as SearchIcon,
	Share as ShareIcon,
} from '@mui/icons-material';
import {
	banUser,
	clearSocialLinks,
	getUsersByClient,
	unbanUser,
} from '../api/users';
import { getBootstrap } from '../platform/bootstrap';
import PaginatedTable from '../components/Common/PaginatedTable';
import {
	failureText,
	plainTranslation,
} from '../components/Moderation/moderationText';
import UserCommentsModal from '../components/User/UserCommentsModal';
import {
	USERS_LIST,
	USER_SORTS,
	cleanTextInput,
	userFacts,
} from '../components/User/userList';
import usePaginatedList from '../hooks/usePaginatedList';
import { useConfirm } from '../platform/notify/useConfirm';
import { useNotify } from '../platform/notify/useNotify';

const UserTableHeaders = [
	{
		id: 'avatar',
		labelKey: '',
		numeric: false,
		sortable: false,
		minWidth: 30,
	},
	{
		id: 'name',
		labelKey: 'users.name',
		numeric: false,
		sortable: true,
		minWidth: 200,
	},
	{
		id: 'stats',
		labelKey: 'profileAnalytics.activity',
		numeric: false,
		sortable: false,
		minWidth: 250,
	},
	{
		id: 'created_at',
		labelKey: 'users.date',
		numeric: false,
		sortable: true,
		minWidth: 100,
	},
	{
		id: 'actions',
		labelKey: 'common.actions',
		numeric: false,
		sortable: false,
		minWidth: 100,
	},
];

const StyledTableRow = styled( TableRow )( ( { theme } ) => ( {
	borderBottom: '1px solid var(--border-gray)',
	'&:last-child': { borderBottom: 'none' },
	'&:nth-of-type(odd)': { backgroundColor: 'rgba(0, 0, 0, 0.02)' },
	'&:hover': { backgroundColor: theme.palette.action.hover },
	'[data-theme="dark"] &:nth-of-type(odd)': {
		backgroundColor: 'rgba(255, 255, 255, 0.05)',
	},
} ) );

/**
 * A counter of a member, with its name as tooltip.
 *
 * @param {Object}            props
 * @param {number}            props.value   The count.
 * @param {React.ElementType} props.icon    Its icon.
 * @param {string}            props.label   Its name.
 * @param {string}            [props.color] The color.
 * @return {Element} The counter.
 */
const StatItem = ( { value, icon: Icon, label, color = 'text.secondary' } ) => (
	<Tooltip title={ label } arrow>
		<Box
			sx={ {
				display: 'flex',
				alignItems: 'center',
				gap: 0.5,
				color,
				minWidth: 45,
			} }
		>
			<Icon fontSize="inherit" sx={ { opacity: 0.7 } } />
			<Typography variant="caption" fontWeight="bold">
				{ value || 0 }
			</Typography>
		</Box>
	</Tooltip>
);

/**
 * @return {Element} The page.
 */
export default function UserPage() {
	const { t } = useTranslation();
	const confirm = useConfirm();
	const cloud = getBootstrap().mode === 'cloud';
	const notify = useNotify();
	const [ modalUser, setModalUser ] = useState( null );
	const [ modalInitialTab, setModalInitialTab ] = useState( 0 );

	const {
		data: users,
		loading,
		error,
		pagination,
		filters,
		tempInputs,
		fetchData,
		forceRefresh,
		handleDebouncedFilterChange,
		handleOrderToggle,
		handlePageChange,
		handleLimitChange,
		handleSortChange: handleSort,
	} = usePaginatedList( getUsersByClient, null, USERS_LIST );

	const handleSearchChange = ( e ) => {
		handleDebouncedFilterChange(
			'search',
			cleanTextInput( e.target.value )
		);
	};

	const handleBanUser = async ( author, name, isBanned ) => {
		const action = isBanned ? 'unban' : 'ban';
		const Action = isBanned ? 'Unban' : 'Ban';
		const confirmed = await confirm( {
			title: t( `users.confirm${ Action }Title` ),
			text: plainTranslation( t, `users.confirm${ Action }Text`, {
				user: name,
			} ),
			confirmText: t( `users.${ action }` ),
			cancelText: t( 'users.cancel' ),
			tone: isBanned ? 'default' : 'danger',
		} );
		if ( ! confirmed ) {
			return;
		}
		try {
			await ( isBanned ? unbanUser : banUser )( author );
			notify( t( `users.${ action }SuccessText` ), 'success' );
			forceRefresh();
		} catch ( err ) {
			notify(
				failureText( err, t( `users.${ action }ErrorText` ) ),
				'error'
			);
		}
	};

	const handleClearLinks = async ( author, name ) => {
		const confirmed = await confirm( {
			title: t( 'users.confirmClearLinksTitle' ),
			text: plainTranslation( t, 'users.confirmClearLinksText', {
				user: name,
			} ),
			confirmText: t( 'users.clearLinks' ),
			cancelText: t( 'users.cancel' ),
			tone: 'danger',
		} );
		if ( ! confirmed ) {
			return;
		}
		try {
			await clearSocialLinks( author );
			notify( t( 'users.clearLinksSuccessText' ), 'success' );
		} catch ( err ) {
			notify(
				failureText( err, t( 'users.clearLinksErrorText' ) ),
				'error'
			);
		}
	};

	const handleViewComments = ( user, tabIndex = 0 ) => {
		setModalUser( user );
		setModalInitialTab( tabIndex );
	};

	const renderUserRow = ( user ) => {
		const facts = userFacts( user, t( 'users.noName' ) );

		return (
			<StyledTableRow
				key={ user._id }
				hover
				data-testid="qlc-user-row"
				data-author={ user.author }
			>
				<TableCell>
					<Avatar
						src={ user.picture || undefined }
						alt=""
						sx={ { width: 32, height: 32, cursor: 'pointer' } }
						onClick={ () => handleViewComments( user, 0 ) }
					>
						{ ! user.picture && facts.initial }
					</Avatar>
				</TableCell>
				<TableCell>
					<Box>
						<Stack
							direction="row"
							spacing={ 0.5 }
							alignItems="center"
						>
							{ facts.isBanned && (
								<Tooltip title={ t( 'users.banned' ) }>
									<Chip
										icon={ <BlockIcon /> }
										label={ t( 'users.banned' ) }
										color="error"
										size="small"
										variant="outlined"
										sx={ {
											height: 20,
											fontSize: '0.7rem',
										} }
										data-testid="qlc-user-banned"
									/>
								</Tooltip>
							) }
							<Typography
								variant="body2"
								sx={ { fontWeight: 500, cursor: 'pointer' } }
								onClick={ () => handleViewComments( user, 0 ) }
								data-testid="qlc-user-name"
							>
								{ facts.displayName }
							</Typography>
							<Typography
								variant="caption"
								color="textSecondary"
								data-testid="qlc-user-full-name"
							>
								{ facts.fullName
									? `(${ facts.fullName })`
									: '' }
							</Typography>
						</Stack>
						{ user.email && (
							<Stack
								direction="row"
								alignItems="center"
								spacing={ 0.5 }
								sx={ { mt: 0.5 } }
							>
								<EmailIcon
									fontSize="inherit"
									color="action"
									sx={ { fontSize: 14 } }
								/>
								<Typography
									variant="caption"
									color="textSecondary"
								>
									<a
										href={ `mailto:${ user.email }` }
										style={ {
											textDecoration: 'none',
											color: 'inherit',
										} }
									>
										{ user.email }
									</a>
								</Typography>
							</Stack>
						) }
					</Box>
				</TableCell>
				<TableCell>
					<Stack spacing={ 1 }>
						<Stack direction="row" spacing={ 2 }>
							<StatItem
								value={ user.commentsCount }
								icon={ CommentIcon }
								label={ t( 'users.comments' ) }
							/>
							<StatItem
								value={ user.likesCount }
								icon={ FavoriteIcon }
								label={ t( 'users.likes' ) }
							/>
							<StatItem
								value={ user.bookmarksCount }
								icon={ BookmarkIcon }
								label={ t( 'users.bookmarks' ) }
							/>
						</Stack>
						<Stack direction="row" spacing={ 2 }>
							<StatItem
								value={ user.followersCount }
								icon={ PeopleIcon }
								label={ t( 'users.followers' ) }
								color="primary.main"
							/>
							<StatItem
								value={ user.followingCount }
								icon={ PeopleIcon }
								label={ t( 'users.following' ) }
							/>
							<StatItem
								value={ user.sharesCount }
								icon={ ShareIcon }
								label={ t( 'users.shares' ) }
							/>
						</Stack>
					</Stack>
				</TableCell>
				<TableCell>
					<Typography variant="caption" color="textSecondary">
						{ new Date( user.created_at ).toLocaleDateString() }
					</Typography>
				</TableCell>
				<TableCell>
					<Stack direction="row" spacing={ 0 }>
						<Tooltip title={ t( 'users.viewComments' ) }>
							<IconButton
								size="small"
								aria-label={ t( 'users.viewComments' ) }
								data-testid="qlc-user-view"
								onClick={ () => handleViewComments( user, 0 ) }
							>
								<QueryStatsIcon fontSize="small" />
							</IconButton>
						</Tooltip>
						<Tooltip
							title={
								facts.isBanned
									? t( 'users.unban' )
									: t( 'users.ban' )
							}
						>
							<IconButton
								size="small"
								aria-label={
									facts.isBanned
										? t( 'users.unban' )
										: t( 'users.ban' )
								}
								data-testid={
									facts.isBanned
										? 'qlc-user-unban'
										: 'qlc-user-ban'
								}
								onClick={ () =>
									handleBanUser(
										user.author,
										facts.displayName,
										facts.isBanned
									)
								}
							>
								{ facts.isBanned ? (
									<CheckCircleIcon
										fontSize="small"
										color="success"
									/>
								) : (
									<BlockIcon fontSize="small" color="error" />
								) }
							</IconButton>
						</Tooltip>
						{ ! cloud && (
							<Tooltip title={ t( 'users.clearLinks' ) }>
								<IconButton
									size="small"
									aria-label={ t( 'users.clearLinks' ) }
									data-testid="qlc-user-clear-links"
									onClick={ () =>
										handleClearLinks(
											user.author,
											facts.displayName
										)
									}
								>
									<LinkOffIcon fontSize="small" />
								</IconButton>
							</Tooltip>
						) }
					</Stack>
				</TableCell>
			</StyledTableRow>
		);
	};

	return (
		<Box className="users-container" data-testid="qlc-users">
			<Box
				sx={ {
					display: 'flex',
					justifyContent: 'space-between',
					alignItems: 'center',
					flexWrap: 'wrap',
					mb: 3,
					py: 1,
				} }
			>
				<Typography variant="h4" className="title">
					{ t( 'users.title' ) }
				</Typography>
				<IconButton
					onClick={ fetchData }
					size="small"
					disabled={ loading }
					aria-label={ t( 'common.retry' ) }
					data-testid="qlc-users-refresh"
				>
					{ loading ? (
						<CircularProgress size={ 20 } />
					) : (
						<RefreshIcon />
					) }
				</IconButton>
			</Box>

			<Paper
				elevation={ 0 }
				sx={ { background: 'var(--content-bg)', p: 0, mb: 2 } }
			>
				<Box
					sx={ {
						display: 'flex',
						flexDirection: 'row',
						alignItems: 'center',
						gap: 2,
						p: 2,
						background: 'var(--surface-color)',
						borderRadius: 'inherit',
						flexWrap: 'wrap',
					} }
				>
					<TextField
						label={ t( 'users.search' ) }
						variant="outlined"
						size="small"
						InputProps={ {
							startAdornment: <SearchIcon color="action" />,
						} }
						value={ tempInputs.search }
						onChange={ handleSearchChange }
						sx={ { flexGrow: 1, minWidth: '200px' } }
					/>
					<TextField
						select
						label={ t( 'users.sortBy' ) }
						variant="outlined"
						size="small"
						value={ filters.sort }
						onChange={ ( e ) => handleSort( e.target.value ) }
						sx={ { width: '150px', flexGrow: 0 } }
					>
						{ USER_SORTS.map( ( sort ) => (
							<MenuItem key={ sort.value } value={ sort.value }>
								{ t( sort.labelKey ) }
							</MenuItem>
						) ) }
					</TextField>
					<IconButton
						onClick={ handleOrderToggle }
						sx={ { flexShrink: 0 } }
						aria-label={
							filters.order === 'desc'
								? t( 'clientPosts.sortDesc' )
								: t( 'clientPosts.sortAsc' )
						}
					>
						<FilterListIcon />
						{ filters.order === 'desc' ? (
							<ArrowDownwardIcon fontSize="small" />
						) : (
							<ArrowUpwardIcon fontSize="small" />
						) }
					</IconButton>
				</Box>
			</Paper>

			<PaginatedTable
				headers={ UserTableHeaders }
				data={ users }
				loading={ loading }
				error={ error }
				pagination={ pagination }
				filters={ filters }
				fetchData={ fetchData }
				handleSort={ handleSort }
				handlePageChange={ handlePageChange }
				handleLimitChange={ handleLimitChange }
				renderRow={ renderUserRow }
			/>

			{ modalUser && (
				<UserCommentsModal
					open={ Boolean( modalUser ) }
					onClose={ () => setModalUser( null ) }
					user={ modalUser }
					initialTab={ modalInitialTab }
				/>
			) }
		</Box>
	);
}
