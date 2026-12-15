/**
 * The Posts tab (`tab=posts`, specs/admin-ui-porting.md T12): the site's Quelora posts with search, category filter,
 * sort and pages; per row its comments, its comment settings and the trash. Ported from quelora-dashboard
 * (src/pages/ClientPostsPage.jsx), same layout.
 *
 * Port changes:
 * - No client selector (one site, decision D45), no "New post" button (posts come from WordPress, D49), no live
 *   filter or badge (no live mode).
 * - The confirmation and the result use the app's text-only dialogs and notices (useConfirm, useNotify); a failure
 *   shows the API's message.
 * - "View" opens the post's comments in this tab (`view=comments&post=<_id>`, §4.4).
 * - The category column is not sortable: the original sorted by a field that does not exist.
 * - The heading is the section's name, "Posts", instead of the dashboard's "Client Posts".
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import {
	Box,
	Typography,
	CircularProgress,
	Paper,
	TableCell,
	TableRow,
	TextField,
	MenuItem,
	IconButton,
	Chip,
	Tooltip,
	styled,
} from '@mui/material';
import {
	Refresh as RefreshIcon,
	Search as SearchIcon,
	FilterList as FilterListIcon,
	Visibility as VisibilityIcon,
	Edit as EditIcon,
	Delete as DeleteIcon,
	ArrowUpward as ArrowUpwardIcon,
	ArrowDownward as ArrowDownwardIcon,
	ThumbUp as ThumbUpIcon,
	Share as ShareIcon,
	Comment as CommentIcon,
} from '@mui/icons-material';
import { getClientPosts, movePostToTrash } from '../api/posts';
import PaginatedTable from '../components/Common/PaginatedTable';
import PostModal from '../components/Post/PostModal';
import {
	categoryOf,
	cleanTextInput,
	errorText,
	POSTS_LIST,
	shortReference,
} from '../components/Posts/postList';
import usePaginatedList from '../hooks/usePaginatedList';
import usePostModal from '../hooks/usePostModal';
import { useConfirm } from '../platform/notify/useConfirm';
import { useNotify } from '../platform/notify/useNotify';
import { navigate } from '../platform/router/navigate';

const PostTableHeaders = [
	{
		id: 'reference',
		labelKey: '#',
		numeric: false,
		sortable: false,
		minWidth: 60,
	},
	{
		id: 'title',
		labelKey: 'clientPosts.title',
		numeric: false,
		sortable: true,
		minWidth: 250,
	},
	{
		id: 'category',
		labelKey: 'clientPosts.category',
		numeric: false,
		sortable: false,
		minWidth: 100,
	},
	{
		id: 'created_at',
		labelKey: 'clientPosts.date',
		numeric: false,
		sortable: true,
		minWidth: 100,
	},
	{
		id: 'visibility',
		labelKey: 'clientPosts.visibility',
		numeric: false,
		sortable: false,
		minWidth: 100,
	},
	{
		id: 'likesCount',
		labelKey: 'dashboard.statistics.likes',
		numeric: true,
		sortable: true,
		minWidth: 70,
	},
	{
		id: 'sharesCount',
		labelKey: 'dashboard.statistics.shares',
		numeric: true,
		sortable: true,
		minWidth: 70,
	},
	{
		id: 'commentsCount',
		labelKey: 'dashboard.statistics.comments',
		numeric: true,
		sortable: true,
		minWidth: 70,
	},
	{
		id: 'actions',
		labelKey: 'clientPosts.actions',
		numeric: false,
		sortable: false,
		minWidth: 120,
	},
];

const StyledTableRow = styled( TableRow )( ( { theme } ) => ( {
	borderBottom: '1px solid var(--border-gray)',
	'&:last-child': {
		borderBottom: 'none',
	},
	'&:nth-of-type(odd)': {
		backgroundColor: 'rgba(0, 0, 0, 0.02)',
	},
	'&:hover': {
		backgroundColor: theme.palette.action.hover,
	},
	'[data-theme="dark"] &:nth-of-type(odd)': {
		backgroundColor: 'rgba(255, 255, 255, 0.05)',
	},
} ) );

/**
 * @return {Element} The page.
 */
export default function PostsPage() {
	const { t } = useTranslation();
	const confirm = useConfirm();
	const notify = useNotify();
	const {
		isOpen: postModalOpen,
		currentPost,
		openModal: openPostModal,
		closeModal: closePostModal,
		mode: postModalMode,
	} = usePostModal();

	const {
		data: posts,
		loading,
		error,
		pagination,
		filters,
		tempInputs,
		fetchData,
		handleDebouncedFilterChange,
		handleOrderToggle,
		handlePageChange,
		handleLimitChange,
		handleSortChange: handleSort,
	} = usePaginatedList( getClientPosts, null, POSTS_LIST );

	const handleSearchChange = ( e ) => {
		handleDebouncedFilterChange( 'search', e.target.value );
	};

	const handleCategoryChange = ( e ) => {
		handleDebouncedFilterChange(
			'category',
			cleanTextInput( e.target.value )
		);
	};

	const handleMoveToTrash = async ( entityId ) => {
		const confirmed = await confirm( {
			title: t( 'clientPosts.confirmMoveToTrashTitle' ),
			text: t( 'clientPosts.confirmMoveToTrashText' ),
			confirmText: t( 'clientPosts.moveToTrash' ),
			cancelText: t( 'clientPosts.cancel' ),
			tone: 'danger',
		} );
		if ( ! confirmed ) {
			return;
		}
		try {
			await movePostToTrash( null, entityId );
			notify( t( 'clientPosts.movedToTrashSuccessText' ), 'success' );
			fetchData();
		} catch ( err ) {
			notify(
				errorText( err, t( 'clientPosts.moveToTrashErrorText' ) ),
				'error'
			);
		}
	};

	const handlePostSave = () => {
		fetchData();
		closePostModal();
	};

	const renderPostRow = ( post ) => (
		<StyledTableRow
			key={ post._id }
			hover
			data-testid="qlc-post-row"
			data-entity={ post.entity }
		>
			<TableCell>
				<Tooltip title={ post.reference || '--' } placement="top" arrow>
					<Typography variant="body2" className="post-title">
						{ shortReference( post.reference ) }
					</Typography>
				</Tooltip>
			</TableCell>
			<TableCell>
				<Typography
					variant="body2"
					className="post-title"
					noWrap
					sx={ { maxWidth: 300 } }
				>
					{ post.title || t( 'clientPosts.noTitle' ) }
				</Typography>
			</TableCell>
			<TableCell>{ categoryOf( post ) }</TableCell>
			<TableCell>
				{ new Date( post.created_at ).toLocaleDateString() }
			</TableCell>
			<TableCell>
				<Chip
					label={
						post.config?.visibility === 'public'
							? t( 'clientPosts.public' )
							: t( 'clientPosts.private' )
					}
					size="small"
					className={ `visibility-chip ${ post.config?.visibility }` }
				/>
			</TableCell>
			<TableCell align="center">
				<Box
					sx={ {
						display: 'flex',
						alignItems: 'center',
						justifyContent: 'center',
					} }
				>
					<Tooltip title={ t( 'dashboard.statistics.likes' ) } arrow>
						<ThumbUpIcon fontSize="small" sx={ { mr: 0.5 } } />
					</Tooltip>
					{ post.likesCount || 0 }
				</Box>
			</TableCell>
			<TableCell align="center">
				<Box
					sx={ {
						display: 'flex',
						alignItems: 'center',
						justifyContent: 'center',
					} }
				>
					<Tooltip title={ t( 'dashboard.statistics.shares' ) } arrow>
						<ShareIcon fontSize="small" sx={ { mr: 0.5 } } />
					</Tooltip>
					{ post.sharesCount || 0 }
				</Box>
			</TableCell>
			<TableCell align="center">
				<Box
					sx={ {
						display: 'flex',
						alignItems: 'center',
						justifyContent: 'center',
					} }
				>
					<Tooltip
						title={ t( 'dashboard.statistics.comments' ) }
						arrow
					>
						<CommentIcon fontSize="small" sx={ { mr: 0.5 } } />
					</Tooltip>
					{ post.commentsCount || 0 }
				</Box>
			</TableCell>
			<TableCell>
				<IconButton
					size="small"
					aria-label={ t( 'clientPosts.view' ) }
					onClick={ () =>
						navigate( {
							tab: 'posts',
							view: 'comments',
							post: post._id,
						} )
					}
				>
					<VisibilityIcon fontSize="small" />
				</IconButton>
				<IconButton
					size="small"
					aria-label={ t( 'clientPosts.edit' ) }
					onClick={ () => openPostModal( post ) }
				>
					<EditIcon fontSize="small" />
				</IconButton>
				<IconButton
					size="small"
					aria-label={ t( 'clientPosts.moveToTrash' ) }
					onClick={ () => handleMoveToTrash( post.entity ) }
				>
					<DeleteIcon fontSize="small" />
				</IconButton>
			</TableCell>
		</StyledTableRow>
	);

	return (
		<Box className="client-posts-container">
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
					{ t( 'sidebar.posts' ) }
				</Typography>
				<Box
					className="actions-section"
					sx={ { display: 'flex', alignItems: 'center', gap: 1 } }
				>
					<IconButton
						onClick={ fetchData }
						className="refresh-button"
						size="small"
						disabled={ loading }
						aria-label={ t( 'clientPosts.retry' ) }
					>
						{ loading ? (
							<CircularProgress size={ 20 } />
						) : (
							<RefreshIcon />
						) }
					</IconButton>
				</Box>
			</Box>
			<Paper
				elevation={ 0 }
				sx={ {
					background: 'var(--content-bg)',
					p: 0,
					mb: 2,
					textAlign: { xs: 'left', sm: 'right' },
				} }
			>
				<Box
					sx={ {
						display: 'flex',
						flexWrap: 'wrap',
						gap: 1,
						p: 2,
						background: 'var(--surface-color)',
						borderRadius: 'inherit',
					} }
				>
					<TextField
						label={ t( 'clientPosts.search' ) }
						variant="outlined"
						size="small"
						InputProps={ {
							startAdornment: <SearchIcon color="action" />,
						} }
						value={ tempInputs.search }
						onChange={ handleSearchChange }
						sx={ { flexGrow: 1, minWidth: '150px' } }
					/>
					<TextField
						label={ t( 'clientPosts.category' ) }
						variant="outlined"
						size="small"
						value={ tempInputs.category }
						onChange={ handleCategoryChange }
						inputProps={ { maxLength: 30 } }
						sx={ { minWidth: '120px' } }
					/>
					<TextField
						select
						label={ t( 'clientPosts.sortBy' ) }
						variant="outlined"
						size="small"
						value={ filters.sort }
						onChange={ ( e ) => handleSort( e.target.value ) }
						sx={ { minWidth: '120px' } }
					>
						<MenuItem value="created_at">
							{ t( 'clientPosts.date' ) }
						</MenuItem>
						<MenuItem value="title">
							{ t( 'clientPosts.title' ) }
						</MenuItem>
						<MenuItem value="likesCount">
							{ t( 'dashboard.statistics.likes' ) }
						</MenuItem>
						<MenuItem value="commentsCount">
							{ t( 'dashboard.statistics.comments' ) }
						</MenuItem>
					</TextField>
					<IconButton
						onClick={ handleOrderToggle }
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
				headers={ PostTableHeaders }
				data={ posts }
				loading={ loading }
				error={ error }
				pagination={ pagination }
				filters={ filters }
				fetchData={ fetchData }
				handleSort={ handleSort }
				handlePageChange={ handlePageChange }
				handleLimitChange={ handleLimitChange }
				renderRow={ renderPostRow }
			/>
			{ postModalOpen && (
				<PostModal
					open
					onClose={ closePostModal }
					initialData={ currentPost }
					mode={ postModalMode }
					onSave={ handlePostSave }
				/>
			) }
		</Box>
	);
}
