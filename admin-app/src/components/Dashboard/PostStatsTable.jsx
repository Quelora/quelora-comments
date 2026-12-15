/**
 * The post analytics list: the posts created in the range with their counters, sortable by each column, paginated;
 * a click on a row adds the post to the comparison or takes it out. Ported from quelora-dashboard
 * (src/components/Dashboard/PostStatsTable.jsx).
 *
 * Port changes: the checkbox is labelled with the post's title (the original pointed `aria-labelledby` at the title
 * text, which is not an element id); a header sorts from the keyboard too (its label's Enter and Space), not only on
 * the cell's click.
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import {
	Checkbox,
	Paper,
	Table,
	TableBody,
	TableCell,
	TableContainer,
	TableHead,
	TablePagination,
	TableRow,
	TableSortLabel,
	Typography,
} from '@mui/material';

/** The columns: T2 field (or `select`), title, alignment, whether T2 sorts by it. */
const headCells = [
	{
		id: 'select',
		labelKey: 'dashboard.postStats.header.select',
		numeric: false,
	},
	{
		id: 'title',
		labelKey: 'dashboard.postStats.header.title',
		numeric: false,
		sortable: true,
	},
	{
		id: 'created_at',
		labelKey: 'dashboard.postStats.header.date',
		numeric: false,
		sortable: true,
	},
	{
		id: 'viewsCount',
		labelKey: 'dashboard.postStats.header.views',
		numeric: true,
		sortable: true,
	},
	{
		id: 'likesCount',
		labelKey: 'dashboard.postStats.header.likes',
		numeric: true,
		sortable: true,
	},
	{
		id: 'commentCount',
		labelKey: 'dashboard.postStats.header.comments',
		numeric: true,
		sortable: true,
	},
	{
		id: 'sharesCount',
		labelKey: 'dashboard.postStats.header.shares',
		numeric: true,
		sortable: true,
	},
];

/**
 * A column's alignment: numbers to the right, the checkbox in the middle.
 *
 * @param {Object} headCell The column.
 * @return {string} The alignment.
 */
const alignOf = ( headCell ) => {
	if ( headCell.numeric ) {
		return 'right';
	}
	return headCell.id === 'select' ? 'center' : 'left';
};

/**
 * @param {Object}                   props
 * @param {Array<Object>}            props.data                 The page's posts (T2 `data`).
 * @param {Object}                   props.pagination           `sortBy`, `sortOrder`, `currentPage`, `limit`,
 *                                                              `totalPosts`.
 * @param {(column: string) => void} props.handleSort           Sorts by a column.
 * @param {(page: number) => void}   props.handlePageChange     Goes to a page (1-based).
 * @param {(limit: number) => void}  props.handleLimitChange    Changes the page size.
 * @param {Array<string>}            props.selectedPostEntities The compared posts.
 * @param {(entity: string) => void} props.handleTogglePost     Adds or removes a post.
 * @return {Element} The list.
 */
const PostStatsTable = ( {
	data,
	pagination,
	handleSort,
	handlePageChange,
	handleLimitChange,
	selectedPostEntities,
	handleTogglePost,
} ) => {
	const { t } = useTranslation();
	const { sortBy, sortOrder, currentPage, limit, totalPosts } = pagination;

	return (
		<Paper
			sx={ { width: '100%', mb: 2 } }
			data-testid="qlc-post-stats-table"
		>
			<TableContainer>
				<Table
					stickyHeader
					aria-label={ t( 'dashboard.postStats.title' ) }
				>
					<TableHead>
						<TableRow>
							{ headCells.map( ( headCell ) => (
								<TableCell
									key={ headCell.id }
									align={ alignOf( headCell ) }
									sortDirection={
										sortBy === headCell.id
											? sortOrder
											: false
									}
									onClick={
										headCell.sortable
											? () => handleSort( headCell.id )
											: undefined
									}
									sx={ {
										cursor: headCell.sortable
											? 'pointer'
											: 'default',
									} }
									data-testid={ `qlc-post-stats-sort-${ headCell.id }` }
								>
									{ headCell.sortable ? (
										<TableSortLabel
											// The label is the header's button: the cell's click does not reach the
											// keyboard (Enter and Space activate the label only).
											onClick={ ( event ) => {
												event.stopPropagation();
												handleSort( headCell.id );
											} }
											active={ sortBy === headCell.id }
											direction={
												sortBy === headCell.id
													? sortOrder
													: 'desc'
											}
										>
											{ t( headCell.labelKey ) }
										</TableSortLabel>
									) : (
										t( headCell.labelKey )
									) }
								</TableCell>
							) ) }
						</TableRow>
					</TableHead>
					<TableBody>
						{ data.map( ( post ) => {
							const isItemSelected =
								selectedPostEntities.includes( post.entity );
							return (
								<TableRow
									hover
									key={ post.entity }
									onClick={ () =>
										handleTogglePost( post.entity )
									}
									role="checkbox"
									aria-checked={ isItemSelected }
									selected={ isItemSelected }
									sx={ { cursor: 'pointer' } }
									data-testid="qlc-post-stats-row"
									data-entity={ post.entity }
								>
									<TableCell
										padding="checkbox"
										align="center"
									>
										<Checkbox
											color="primary"
											checked={ isItemSelected }
											slotProps={ {
												input: {
													'aria-label': post.title,
												},
											} }
											onClick={ ( e ) => {
												e.stopPropagation();
												handleTogglePost( post.entity );
											} }
										/>
									</TableCell>
									<TableCell component="th" scope="row">
										<Typography variant="body2" noWrap>
											{ post.title }
										</Typography>
									</TableCell>
									<TableCell>
										{ new Date(
											post.created_at
										).toLocaleDateString() }
									</TableCell>
									<TableCell align="right">
										{ post.viewsCount.toLocaleString() }
									</TableCell>
									<TableCell align="right">
										{ post.likesCount.toLocaleString() }
									</TableCell>
									<TableCell align="right">
										{ post.commentCount.toLocaleString() }
									</TableCell>
									<TableCell align="right">
										{ post.sharesCount.toLocaleString() }
									</TableCell>
								</TableRow>
							);
						} ) }
					</TableBody>
				</Table>
			</TableContainer>
			<TablePagination
				rowsPerPageOptions={ [ 10, 25, 50 ] }
				component="div"
				count={ totalPosts }
				rowsPerPage={ limit }
				page={ Math.max( 0, currentPage - 1 ) }
				onPageChange={ ( event, newPage ) =>
					handlePageChange( newPage + 1 )
				}
				onRowsPerPageChange={ ( event ) =>
					handleLimitChange( parseInt( event.target.value, 10 ) )
				}
				labelRowsPerPage={ t( 'common.rowsPerPage' ) }
				labelDisplayedRows={ ( { from, to, count } ) =>
					t( 'common.displayedRows', { from, to, count } )
				}
			/>
		</Paper>
	);
};

export default PostStatsTable;
