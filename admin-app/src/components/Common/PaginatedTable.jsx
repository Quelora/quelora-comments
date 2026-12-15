/**
 * The dashboard's list table: sortable headers, rows drawn by the caller, pagination, and the empty, loading and
 * error states. It takes the state and handlers of usePaginatedList (`pagination.page` is 0-based here and sent as
 * `page + 1`). Ported from quelora-dashboard (src/components/Common/PaginatedTable.jsx).
 *
 * Port changes, for the keyboard: a sortable header sorts with its label's Enter and Space (the original sorted on
 * the cell's click only), and the table stays on screen while a sort, a page or a search loads, under a progress
 * bar, so the focus stays on the control that asked for it (the original replaced the table with a spinner).
 *
 * Port change (decision D79): the table is a wp-admin list table on the page, not inside a card; the theme draws its
 * border, header and stripes.
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import {
	Table,
	TableBody,
	TableCell,
	TableContainer,
	TableHead,
	TableRow,
	TablePagination,
	TableSortLabel,
	Paper,
	Box,
	Typography,
	CircularProgress,
	Button,
	LinearProgress,
} from '@mui/material';
import {
	ArrowUpward as ArrowUpwardIcon,
	ArrowDownward as ArrowDownwardIcon,
} from '@mui/icons-material';

/**
 * @param {Object}                                   props
 * @param {Array}                                    props.headers           `{ id, labelKey, sortable?, numeric?, minWidth? }` per column.
 * @param {Array}                                    props.data              The rows' items.
 * @param {boolean}                                  props.loading           Whether a page is loading.
 * @param {string}                                   props.error             The error of the last load, or null.
 * @param {Object}                                   props.pagination        `{ page, limit, total }`.
 * @param {Object}                                   props.filters           `{ sort, order, … }`.
 * @param {() => void}                               props.fetchData         Loads the page again (the retry button).
 * @param {(id: string) => void}                     props.handleSort        Sorts by a column id.
 * @param {(event: Object, page: number) => void}    props.handlePageChange  TablePagination's page handler.
 * @param {(event: Object) => void}                  props.handleLimitChange TablePagination's rows-per-page handler.
 * @param {(item: Object, index: number) => Element} props.renderRow         `( item, index ) => <TableRow>`.
 * @return {Element} The table.
 */
const PaginatedTable = ( {
	headers,
	data,
	loading,
	error,
	pagination,
	filters,
	fetchData,
	handleSort,
	handlePageChange,
	handleLimitChange,
	renderRow,
} ) => {
	const { t } = useTranslation();

	if ( ! pagination.total && ! loading && ! error ) {
		return (
			<Paper
				className="client-paper"
				sx={ { p: 3, textAlign: 'center' } }
			>
				<Typography variant="body1">
					{ t( 'common.no_data_available' ) || 'No data available' }
				</Typography>
			</Paper>
		);
	}

	// The first load shows a spinner; later ones (a sort, a page, a search) keep the table, so the focus stays on the
	// control that asked for them.
	if ( loading && ! data?.length ) {
		return (
			<Box sx={ { display: 'flex', justifyContent: 'center', p: 4 } }>
				<CircularProgress />
			</Box>
		);
	}

	if ( error ) {
		return (
			<Paper
				className="error-paper client-paper"
				sx={ { p: 3, textAlign: 'center' } }
			>
				<Typography color="error">{ error }</Typography>
				<Button onClick={ fetchData } sx={ { mt: 2 } }>
					{ t( 'common.retry' ) || 'Retry' }
				</Button>
			</Paper>
		);
	}

	return (
		<Paper
			className="client-paper"
			elevation={ 0 }
			sx={ {
				width: '100%',
				gap: 2,
				p: 0,
				border: 0,
				bgcolor: 'transparent',
				display: 'flex',
				flexDirection: 'column',
			} }
		>
			{ loading && <LinearProgress sx={ { mx: 2 } } /> }
			<TableContainer
				component={ Paper }
				aria-busy={ loading }
				className="posts-table-container"
				elevation={ 0 }
			>
				<Table stickyHeader aria-label="paginated data table">
					<TableHead>
						<TableRow>
							{ headers.map( ( headCell ) => (
								<TableCell
									key={ headCell.id }
									align={
										headCell.numeric ? 'right' : 'left'
									}
									sortDirection={
										filters.sort === headCell.id
											? filters.order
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
										minWidth: headCell.minWidth || 'auto',
									} }
								>
									{ headCell.sortable ? (
										<TableSortLabel
											// The label is the header's button: the cell's click does not reach the
											// keyboard (Enter and Space activate the label only).
											onClick={ ( event ) => {
												event.stopPropagation();
												handleSort( headCell.id );
											} }
											active={
												filters.sort === headCell.id
											}
											direction={
												filters.sort === headCell.id
													? filters.order
													: 'desc'
											}
											IconComponent={ () => (
												<Box
													sx={ {
														display: 'flex',
														flexDirection: 'column',
														ml: 0.5,
													} }
												>
													<ArrowUpwardIcon
														fontSize="small"
														sx={ {
															visibility:
																filters.sort ===
																	headCell.id &&
																filters.order ===
																	'asc'
																	? 'visible'
																	: 'hidden',
															m: 0,
															p: 0,
															height: 10,
														} }
													/>
													<ArrowDownwardIcon
														fontSize="small"
														sx={ {
															visibility:
																filters.sort ===
																	headCell.id &&
																filters.order ===
																	'desc'
																	? 'visible'
																	: 'hidden',
															m: 0,
															p: 0,
															height: 10,
															mt: '-8px',
														} }
													/>
												</Box>
											) }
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
						{ data.map( ( item, index ) =>
							renderRow( item, index )
						) }
					</TableBody>
				</Table>
			</TableContainer>

			<TablePagination
				rowsPerPageOptions={ [ 5, 10, 25 ] }
				component="div"
				count={ pagination.total }
				rowsPerPage={ pagination.limit }
				page={ pagination.page }
				onPageChange={ handlePageChange }
				onRowsPerPageChange={ handleLimitChange }
				className="pagination"
				labelRowsPerPage={ t( 'common.rowsPerPage' ) }
				labelDisplayedRows={ ( { from, to, count } ) =>
					t( 'common.displayedRows', { from, to, count } )
				}
			/>
		</Paper>
	);
};

export default PaginatedTable;
