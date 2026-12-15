/**
 * The Reports tab (`tab=reports`, specs/admin-ui-porting.md T14): the pending reports, most reported or most recent
 * first, with pages; per report its comment or profile, post, number and types of reports, date and actions:
 * resolve with an optional reason, view the comment in its post's comments, ban or unban the author, hide or show
 * the comment. Ported from quelora-dashboard (src/pages/ReportsPage.jsx), same layout.
 *
 * Port changes:
 * - No client selector (one site, decision D45); the sort controls are always enabled.
 * - The prompt, confirmations and results are the app's text-only dialogs and notices: a reported comment or a
 *   name with markup shows as written (defect C2). A failure shows the API's message.
 * - The resolution reason is limited to 300 characters, as the API requires.
 * - "View comment context" opens the post's comments in the Posts tab (`view=comments&post=<_id>`).
 * - A comment its author deleted is marked "Comment Deleted" and has no "unhide" (decision D77): only a moderator's
 *   hide can be undone. The hide confirmation no longer says a hide is only reversible in the database.
 * - Plugin addition (stage 11.3): the comments held for approval come first (HeldComments).
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import {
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
	CheckCircle as CheckCircleIcon,
	Comment as CommentIcon,
	Delete as DeleteIcon,
	FilterList as FilterListIcon,
	Person as PersonIcon,
	Refresh as RefreshIcon,
	RestoreFromTrash as RestoreIcon,
	Visibility as VisibilityIcon,
	VisibilityOff as VisibilityOffIcon,
} from '@mui/icons-material';
import {
	getReports,
	hideComment,
	resolveReport,
	unhideComment,
} from '../api/reports';
import { banUser, unbanUser } from '../api/users';
import PaginatedTable from '../components/Common/PaginatedTable';
import HeldComments from '../components/Reports/HeldComments';
import {
	failureText,
	plainTranslation,
} from '../components/Moderation/moderationText';
import {
	MAX_REASON_LENGTH,
	REPORTS_LIST,
	reportFacts,
	reportTypeCounts,
} from '../components/Reports/reportList';
import usePaginatedList from '../hooks/usePaginatedList';
import { useConfirm } from '../platform/notify/useConfirm';
import { useNotify } from '../platform/notify/useNotify';
import { usePrompt } from '../platform/notify/usePrompt';
import { navigate } from '../platform/router/navigate';

const ReportTableHeaders = [
	{
		id: 'entity',
		labelKey: 'reports.comment',
		numeric: false,
		sortable: false,
		minWidth: 300,
	},
	{
		id: 'post',
		labelKey: 'reports.post',
		numeric: false,
		sortable: false,
		minWidth: 200,
	},
	{
		id: 'report_count',
		labelKey: 'reports.reports',
		numeric: true,
		sortable: true,
		minWidth: 100,
	},
	{
		id: 'types',
		labelKey: 'reports.types.title',
		numeric: false,
		sortable: false,
		minWidth: 150,
	},
	{
		id: 'created_at',
		labelKey: 'reports.date',
		numeric: false,
		sortable: true,
		minWidth: 120,
	},
	{
		id: 'actions',
		labelKey: 'reports.actions',
		numeric: false,
		sortable: false,
		minWidth: 150,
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

const STATE_CHIP = {
	height: 20,
	fontSize: '0.7rem',
	'.MuiChip-icon': { fontSize: '0.8rem' },
};

/**
 * @return {Element} The page.
 */
export default function ReportsPage() {
	const { t } = useTranslation();
	const confirm = useConfirm();
	const prompt = usePrompt();
	const notify = useNotify();

	const {
		data: reports,
		loading,
		error,
		pagination,
		filters,
		fetchData,
		forceRefresh,
		handleOrderToggle,
		handlePageChange,
		handleLimitChange,
		handleSortChange: handleSort,
	} = usePaginatedList( getReports, null, REPORTS_LIST );

	/**
	 * Runs an action of a row after its dialog, then shows the result and loads the page again.
	 *
	 * @param {() => Promise<unknown>} action   The request.
	 * @param {string}                 success  The notice on success.
	 * @param {string}                 fallback The notice on a failure without a message.
	 */
	const run = async ( action, success, fallback ) => {
		try {
			await action();
			notify( success, 'success' );
			forceRefresh();
		} catch ( err ) {
			notify( failureText( err, fallback ), 'error' );
		}
	};

	const handleResolve = async ( reportId ) => {
		const reason = await prompt( {
			title: t( 'reports.confirmResolveTitle' ),
			label: t( 'reports.resolveReasonInputLabel' ),
			placeholder: t( 'reports.resolveReasonPlaceholder' ),
			multiline: true,
			maxLength: MAX_REASON_LENGTH,
			confirmText: t( 'reports.resolve' ),
			cancelText: t( 'common.cancel' ),
		} );
		if ( reason === null ) {
			return;
		}
		await run(
			() => resolveReport( reportId, reason.trim() || null ),
			t( 'reports.resolveSuccessText' ),
			t( 'common.error' )
		);
	};

	const handleBan = async ( authorId, authorName, isBanned ) => {
		const action = isBanned ? 'unban' : 'ban';
		const Action = isBanned ? 'Unban' : 'Ban';
		const confirmed = await confirm( {
			title: t( `users.confirm${ Action }Title` ),
			text: plainTranslation( t, `users.confirm${ Action }Text`, {
				user: authorName,
			} ),
			confirmText: t( `users.${ action }` ),
			cancelText: t( 'common.cancel' ),
			tone: isBanned ? 'default' : 'danger',
		} );
		if ( ! confirmed ) {
			return;
		}
		await run(
			() => ( isBanned ? unbanUser : banUser )( authorId ),
			t( `users.${ action }SuccessText` ),
			t( `users.${ action }ErrorText` )
		);
	};

	const handleHideComment = async ( commentId, commentText ) => {
		const confirmed = await confirm( {
			title: t( 'reports.confirmHideTitle' ),
			text: plainTranslation( t, 'reports.confirmHideText', {
				comment: commentText,
			} ),
			confirmText: t( 'reports.hide' ),
			cancelText: t( 'common.cancel' ),
			tone: 'danger',
		} );
		if ( ! confirmed ) {
			return;
		}
		await run(
			() => hideComment( commentId ),
			t( 'reports.hideSuccessText' ),
			t( 'common.error' )
		);
	};

	const handleUnhideComment = async ( commentId, commentText ) => {
		const confirmed = await confirm( {
			title: t( 'reports.confirmUnhideTitle' ),
			text: plainTranslation( t, 'reports.confirmUnhideText', {
				comment: commentText,
			} ),
			confirmText: t( 'reports.unhide' ),
			cancelText: t( 'common.cancel' ),
		} );
		if ( ! confirmed ) {
			return;
		}
		await run(
			() => unhideComment( commentId ),
			t( 'reports.unhideSuccessText' ),
			t( 'common.error' )
		);
	};

	const renderReportRow = ( report ) => {
		const { comment, post, reported_profile_doc: profile, _id } = report;
		const facts = reportFacts( report, t( 'comments.unknownAuthor' ) );

		return (
			<StyledTableRow
				key={ _id }
				hover
				data-testid="qlc-report-row"
				data-id={ _id }
				data-target={ report.target_id }
			>
				<TableCell>
					<Box>
						<Stack
							direction="row"
							spacing={ 0.5 }
							alignItems="center"
							sx={ { mb: 0.5 } }
						>
							{ facts.isCommentReport ? (
								<Tooltip title="Comment Report">
									<CommentIcon
										fontSize="small"
										color="action"
									/>
								</Tooltip>
							) : (
								<Tooltip title="Profile Report">
									<PersonIcon
										fontSize="small"
										color="action"
									/>
								</Tooltip>
							) }

							{ facts.hasComment && ! facts.isCommentVisible && (
								<Chip
									icon={ <VisibilityOffIcon /> }
									label={
										facts.isDeletedByAuthor
											? t( 'reports.commentDeleted' )
											: t( 'reports.hidden' )
									}
									color="warning"
									size="small"
									variant="outlined"
									sx={ STATE_CHIP }
									data-testid={
										facts.isDeletedByAuthor
											? 'qlc-report-deleted'
											: 'qlc-report-hidden'
									}
								/>
							) }

							{ facts.isBanned && (
								<Chip
									icon={ <BlockIcon /> }
									label={ t( 'users.banned' ) }
									color="error"
									size="small"
									variant="outlined"
									sx={ STATE_CHIP }
									data-testid="qlc-report-banned"
								/>
							) }

							<Typography
								variant="body2"
								sx={ { fontWeight: 500 } }
								data-testid="qlc-report-author"
							>
								{ facts.authorName }
							</Typography>
						</Stack>

						{ facts.hasComment && (
							<Typography
								variant="caption"
								color="text.secondary"
								sx={ {
									fontStyle: 'italic',
									textDecoration: facts.isCommentVisible
										? 'none'
										: 'line-through',
								} }
								dir="auto"
								data-testid="qlc-report-text"
							>
								&quot;{ comment.text }&quot;
							</Typography>
						) }
						{ facts.isCommentReport && ! facts.hasComment && (
							<Chip
								label={ t( 'reports.commentDeleted' ) }
								size="small"
								color="error"
								variant="outlined"
							/>
						) }
						{ facts.isProfileReport && profile && (
							<Typography
								variant="caption"
								color="text.secondary"
							>
								{ profile.email || `@${ profile.author }` }
							</Typography>
						) }
					</Box>
				</TableCell>

				<TableCell>
					{ facts.isCommentReport ? (
						<Typography variant="caption" noWrap>
							{ post?.title || t( 'reports.postNotFound' ) }
						</Typography>
					) : (
						<Typography variant="caption" color="text.disabled">
							—
						</Typography>
					) }
				</TableCell>

				<TableCell align="center">
					<Chip
						label={ report.report_count }
						color="error"
						size="small"
					/>
				</TableCell>

				<TableCell>
					<Box sx={ { display: 'flex', flexWrap: 'wrap', gap: 0.5 } }>
						{ reportTypeCounts( report.reports ).map(
							( { type, count } ) => (
								<Chip
									key={ type }
									label={ `${ t(
										`reports.types.${ type }`
									) } (${ count })` }
									size="small"
									sx={ { mr: 0.5, mb: 0.5 } }
								/>
							)
						) }
					</Box>
				</TableCell>

				<TableCell>
					{ new Date( report.created_at ).toLocaleDateString() }
				</TableCell>

				<TableCell>
					<Stack direction="row" spacing={ 0.5 }>
						<Tooltip title={ t( 'reports.resolve' ) }>
							<IconButton
								size="small"
								color="success"
								aria-label={ t( 'reports.resolve' ) }
								data-testid="qlc-report-resolve"
								onClick={ () => handleResolve( _id ) }
							>
								<CheckCircleIcon fontSize="small" />
							</IconButton>
						</Tooltip>

						{ facts.hasComment && facts.postId && (
							<Tooltip title={ t( 'reports.viewComment' ) }>
								<IconButton
									size="small"
									aria-label={ t( 'reports.viewComment' ) }
									data-testid="qlc-report-view"
									onClick={ () =>
										navigate( {
											tab: 'posts',
											view: 'comments',
											post: facts.postId,
										} )
									}
								>
									<VisibilityIcon fontSize="small" />
								</IconButton>
							</Tooltip>
						) }

						{ facts.authorId && (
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
											? 'qlc-report-unban'
											: 'qlc-report-ban'
									}
									onClick={ () =>
										handleBan(
											facts.authorId,
											facts.authorName,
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
										<BlockIcon
											fontSize="small"
											color="error"
										/>
									) }
								</IconButton>
							</Tooltip>
						) }

						{ facts.hasComment && facts.isCommentVisible && (
							<Tooltip title={ t( 'reports.hide' ) }>
								<IconButton
									size="small"
									color="warning"
									aria-label={ t( 'reports.hide' ) }
									data-testid="qlc-report-hide"
									onClick={ () =>
										handleHideComment(
											comment._id,
											facts.confirmText
										)
									}
								>
									<DeleteIcon fontSize="small" />
								</IconButton>
							</Tooltip>
						) }

						{ facts.canUnhide && (
							<Tooltip title={ t( 'reports.unhide' ) }>
								<IconButton
									size="small"
									color="info"
									aria-label={ t( 'reports.unhide' ) }
									data-testid="qlc-report-unhide"
									onClick={ () =>
										handleUnhideComment(
											comment._id,
											facts.confirmText
										)
									}
								>
									<RestoreIcon fontSize="small" />
								</IconButton>
							</Tooltip>
						) }
					</Stack>
				</TableCell>
			</StyledTableRow>
		);
	};

	return (
		<Box
			className="reports-container"
			data-testid="qlc-reports"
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
					{ t( 'sidebar.reports' ) }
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

			<HeldComments />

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
					<Box sx={ { flexGrow: 1 } } />

					<TextField
						select
						label={ t( 'clientPosts.sortBy' ) }
						variant="outlined"
						size="small"
						value={ filters.sort }
						onChange={ ( e ) => handleSort( e.target.value ) }
						sx={ { minWidth: '150px' } }
						data-testid="qlc-reports-sort"
					>
						<MenuItem value="report_count">
							{ t( 'reports.mostReported' ) }
						</MenuItem>
						<MenuItem value="created_at">
							{ t( 'reports.mostRecent' ) }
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
				headers={ ReportTableHeaders }
				data={ reports }
				loading={ loading }
				error={ error }
				pagination={ pagination }
				filters={ filters }
				fetchData={ fetchData }
				handleSort={ handleSort }
				handlePageChange={ handlePageChange }
				handleLimitChange={ handleLimitChange }
				renderRow={ renderReportRow }
			/>
		</Box>
	);
}
