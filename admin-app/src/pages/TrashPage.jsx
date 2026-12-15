/**
 * The Trash tab (`tab=trash`, specs/admin-ui-porting.md T12): the trashed Quelora posts with search, category filter,
 * sort and pages, and their restore. Ported from quelora-dashboard (src/pages/TrashPage.jsx), same layout.
 *
 * A trashed post's comments do not show; restoring it shows them again (decision D9). A post whose WordPress post is
 * in the WordPress trash comes back with it, so the API refuses to restore it here and the notice says why.
 *
 * Port changes: no client selector (one site, decision D45); the confirmation and the result use the app's
 * text-only dialogs and notices (useConfirm, useNotify), and a failure shows the API's message; the category column
 * is not sortable (the original sorted by a field that does not exist).
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import {
	Box,
	Typography,
	Paper,
	TableCell,
	TableRow,
	TextField,
	MenuItem,
	IconButton,
	styled,
} from '@mui/material';
import {
	Refresh as RefreshIcon,
	Search as SearchIcon,
	FilterList as FilterListIcon,
	Restore as RestoreIcon,
	ArrowUpward as ArrowUpwardIcon,
	ArrowDownward as ArrowDownwardIcon,
} from '@mui/icons-material';
import { getClientPosts, restorePostFromTrash } from '../api/posts';
import PaginatedTable from '../components/Common/PaginatedTable';
import {
	categoryOf,
	cleanTextInput,
	errorText,
	TRASH_LIST,
	trashedAt,
} from '../components/Posts/postList';
import usePaginatedList from '../hooks/usePaginatedList';
import { useConfirm } from '../platform/notify/useConfirm';
import { useNotify } from '../platform/notify/useNotify';

const TrashTableHeaders = [
	{
		id: 'description',
		labelKey: 'trash.description',
		numeric: false,
		sortable: true,
		minWidth: 250,
	},
	{
		id: 'category',
		labelKey: 'trash.category',
		numeric: false,
		sortable: false,
		minWidth: 100,
	},
	{
		id: 'deleted_at',
		labelKey: 'trash.deletedDate',
		numeric: false,
		sortable: true,
		minWidth: 150,
	},
	{
		id: 'actions',
		labelKey: 'trash.actions',
		numeric: false,
		sortable: false,
		minWidth: 100,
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
export default function TrashPage() {
	const { t } = useTranslation();
	const confirm = useConfirm();
	const notify = useNotify();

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
	} = usePaginatedList( getClientPosts, null, TRASH_LIST );

	const handleSearchChange = ( e ) => {
		handleDebouncedFilterChange( 'search', e.target.value );
	};

	const handleCategoryChange = ( e ) => {
		handleDebouncedFilterChange(
			'category',
			cleanTextInput( e.target.value )
		);
	};

	const handleRestore = async ( entityId, description ) => {
		const confirmed = await confirm( {
			title: t( 'trash.confirmRestoreTitle' ),
			text: t( 'trash.confirmRestoreText', {
				description: description || t( 'trash.noDescription' ),
			} ),
			confirmText: t( 'trash.restore' ),
			cancelText: t( 'trash.cancel' ),
		} );
		if ( ! confirmed ) {
			return;
		}

		try {
			const response = await restorePostFromTrash( null, entityId );
			if ( response.data?.success !== true ) {
				throw new Error( t( 'trash.restoreErrorText' ) );
			}
			notify( t( 'trash.restoreSuccessText' ), 'success' );
			fetchData();
		} catch ( err ) {
			notify(
				errorText( err, err?.message || t( 'trash.restoreErrorText' ) ),
				'error'
			);
		}
	};

	const renderTrashRow = ( post ) => (
		<StyledTableRow
			key={ post._id }
			hover
			data-testid="qlc-trash-row"
			data-entity={ post.entity }
		>
			<TableCell>
				<Typography variant="body2" className="post-title">
					{ post.description || t( 'trash.noDescription' ) }
				</Typography>
			</TableCell>
			<TableCell>{ categoryOf( post ) }</TableCell>
			<TableCell>
				{ new Date( trashedAt( post ) ).toLocaleDateString() }
			</TableCell>
			<TableCell>
				<IconButton
					onClick={ () =>
						handleRestore( post.entity, post.description )
					}
					aria-label={ t( 'trash.restore' ) }
				>
					<RestoreIcon />
				</IconButton>
			</TableCell>
		</StyledTableRow>
	);

	return (
		<Box
			className="post-comments-container"
			sx={ {
				width: '100%',
				gap: 2,
				display: 'flex',
				flexDirection: 'column',
			} }
		>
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
					{ t( 'trash.title' ) }
				</Typography>

				<Box
					className="actions-section"
					sx={ { display: 'flex', alignItems: 'center', gap: 1 } }
				>
					<IconButton
						onClick={ fetchData }
						className="refresh-button"
						size="small"
						aria-label={ t( 'trash.retry' ) }
					>
						<RefreshIcon />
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
						<MenuItem value="deleted_at">
							{ t( 'trash.deletedDate' ) }
						</MenuItem>
						<MenuItem value="title">
							{ t( 'clientPosts.title' ) }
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
				headers={ TrashTableHeaders }
				data={ posts }
				loading={ loading }
				error={ error }
				pagination={ pagination }
				filters={ filters }
				fetchData={ fetchData }
				handleSort={ handleSort }
				handlePageChange={ handlePageChange }
				handleLimitChange={ handleLimitChange }
				renderRow={ renderTrashRow }
			/>
		</Box>
	);
}
