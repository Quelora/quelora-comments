/**
 * A post's comments (`tab=posts&view=comments&post=<_id>`, specs/admin-ui-porting.md T13): its visible comments,
 * newest first, each with its two newest replies, a search, pages, the post's comment settings, and per comment
 * "delete" and "ban user". Ported from quelora-dashboard (src/pages/PostCommentsPage.jsx), same layout.
 *
 * Port changes:
 * - The post comes from the URL's `post` parameter; the back button returns to the Posts tab.
 * - "Delete" hides the comment (M3) and "Ban user" bans its author (M5): the dashboard only showed a success popup
 *   (defect C3). A hidden comment leaves this list and the site; with visible replies it stays there as "removed"
 *   (decision D28). It is not erased, so the confirmation no longer says the action cannot be undone (decision D77):
 *   a moderator can show it again from the Reports tab while it is reported.
 * - Confirmations and results are the app's text-only dialogs and notices: a user name with markup shows as
 *   written (defect C2). A failure shows the API's message.
 * - The search highlight matches the term literally (the dashboard built a regular expression from it).
 * - The moderation prompt and the banned words open in popovers, not menus: they hold text, no menu items, and a
 *   menu without items confused screen readers.
 * - Right to left: the back arrow points right, and the post's description and the comments take the direction of
 *   their own text, so an English comment keeps its punctuation in place in Arabic or Hebrew.
 *
 * SPDX-License-Identifier: MIT
 */
import { Fragment, useCallback, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Avatar,
	Box,
	Button,
	Chip,
	CircularProgress,
	Collapse,
	Divider,
	IconButton,
	List,
	ListItem,
	ListItemText,
	Paper,
	Popover,
	TablePagination,
	TextField,
	Tooltip,
	Typography,
	styled,
} from '@mui/material';
import {
	ArrowBack as ArrowBackIcon,
	ArrowDropDown as ArrowDropDownIcon,
	Block as BlockIcon,
	Delete as DeleteIcon,
	ExpandLess as ExpandLessIcon,
	ExpandMore as ExpandMoreIcon,
	FilterAlt as FilterAltIcon,
	Gavel as GavelIcon,
	Refresh as RefreshIcon,
	Search as SearchIcon,
	ThumbUp as ThumbUpIcon,
	Visibility as VisibilityIcon,
} from '@mui/icons-material';
import { getPostComments } from '../api/posts';
import { hideComment } from '../api/reports';
import { banUser } from '../api/users';
import {
	failureText,
	highlightParts,
	mentions,
	plainTranslation,
	truncateText,
} from '../components/Moderation/moderationText';
import { useConfirm } from '../platform/notify/useConfirm';
import { useNotify } from '../platform/notify/useNotify';
import { navigate } from '../platform/router/navigate';
import { useAdminRoute } from '../platform/router/useAdminRoute';

const DEBOUNCE_DELAY = 800;

const formatDate = ( timestamp ) => new Date( timestamp ).toLocaleString();

const StyledReplyPaper = styled( Paper, {
	shouldForwardProp: ( prop ) => prop !== 'isreply',
} )( ( { theme, isreply } ) => ( {
	// A comment as a wp-admin panel, a reply on the list table's stripe color (decision D79).
	padding: theme.spacing( 1 ),
	border: `1px solid ${ theme.wp.divider }`,
	marginBottom: theme.spacing( 1 ),
	borderRadius: theme.shape.borderRadius,
	backgroundColor: isreply === 'true' ? theme.wp.stripe : theme.wp.surface,
	boxShadow: 'none',
} ) );

/**
 * A text with the search term's matches marked.
 *
 * @param {Object} props
 * @param {string} props.text The text.
 * @param {string} props.term The search term.
 * @return {Element} The text.
 */
function Highlighted( { text, term } ) {
	return highlightParts( text, term ).map( ( part, index ) =>
		part.match ? (
			<mark
				key={ index }
				style={ { backgroundColor: '#ffdb4c', color: '#1A1A1A' } }
			>
				{ part.text }
			</mark>
		) : (
			<Fragment key={ index }>{ part.text }</Fragment>
		)
	);
}

/**
 * @return {Element} The page.
 */
export default function PostCommentsPage() {
	const { t } = useTranslation();
	const confirm = useConfirm();
	const notify = useNotify();
	const { post: postId = '' } = useAdminRoute();

	const [ comments, setComments ] = useState( [] );
	const [ loading, setLoading ] = useState( true );
	const [ error, setError ] = useState( null );
	const [ searchTerm, setSearchTerm ] = useState( '' );
	const [ pagination, setPagination ] = useState( {
		page: 0,
		limit: 10,
		totalItems: 0,
	} );
	const [ postConfig, setPostConfig ] = useState( {
		allowComments: true,
		toxicityFilter: true,
		visibility: 'public',
		banned_words: [],
		enable_content_moderation: true,
		moderation_prompt: '',
		description: '',
	} );
	const [ expandedReplies, setExpandedReplies ] = useState( {} );
	const [ promptAnchorEl, setPromptAnchorEl ] = useState( null );
	const [ wordsAnchorEl, setWordsAnchorEl ] = useState( null );

	const debounceTimeout = useRef( null );

	useEffect( () => {
		return () => {
			if ( debounceTimeout.current ) {
				clearTimeout( debounceTimeout.current );
			}
		};
	}, [] );

	const fetchComments = useCallback( async () => {
		if ( ! postId ) {
			// Without a post the request would be the posts list (P1).
			setError( t( 'comments.errorFetching' ) );
			setLoading( false );
			return;
		}
		try {
			setLoading( true );

			const response = await getPostComments( postId, {
				page: pagination.page + 1,
				limit: pagination.limit,
				...( searchTerm && { search: searchTerm } ),
			} );

			setComments( response.data.comments );
			setPostConfig( response.data.postConfig );
			setPagination( ( prev ) => ( {
				...prev,
				totalItems: response.data.pagination.totalItems,
			} ) );
			setError( null );

			const initialExpanded = {};
			response.data.comments.forEach( ( comment ) => {
				if ( comment.replies?.length > 0 ) {
					initialExpanded[ comment._id ] = comment.replies.some(
						( reply ) => mentions( reply.text, searchTerm )
					);
				}
			} );
			setExpandedReplies( initialExpanded );
		} catch ( err ) {
			setError( failureText( err, t( 'comments.errorFetching' ) ) );
		} finally {
			setLoading( false );
		}
	}, [ postId, pagination.page, pagination.limit, searchTerm, t ] );

	useEffect( () => {
		fetchComments();
	}, [ fetchComments ] );

	const handleSearchChange = ( value ) => {
		if ( debounceTimeout.current ) {
			clearTimeout( debounceTimeout.current );
		}

		debounceTimeout.current = setTimeout( () => {
			setSearchTerm( value );
			setPagination( ( prev ) => ( { ...prev, page: 0 } ) );
		}, DEBOUNCE_DELAY );
	};

	const handlePageChange = ( event, newPage ) => {
		setPagination( ( prev ) => ( { ...prev, page: newPage } ) );
	};

	const handleLimitChange = ( event ) => {
		setPagination( ( prev ) => ( {
			...prev,
			limit: parseInt( event.target.value, 10 ),
			page: 0,
		} ) );
	};

	const handleBackClick = () => {
		navigate( { tab: 'posts' } );
	};

	const handleRefresh = () => {
		if ( debounceTimeout.current ) {
			clearTimeout( debounceTimeout.current );
		}
		fetchComments();
	};

	const toggleReplies = ( commentId ) => {
		setExpandedReplies( ( prev ) => ( {
			...prev,
			[ commentId ]: ! prev[ commentId ],
		} ) );
	};

	const handleDeleteComment = async ( commentId ) => {
		const confirmed = await confirm( {
			title: t( 'comments.deleteConfirmTitle' ),
			text: t( 'comments.deleteConfirmText' ),
			confirmText: t( 'comments.delete' ),
			cancelText: t( 'comments.cancel' ),
			tone: 'danger',
		} );
		if ( ! confirmed ) {
			return;
		}
		try {
			await hideComment( commentId );
			notify( t( 'comments.deletedText' ), 'success' );
		} catch ( err ) {
			notify( failureText( err, t( 'common.error' ) ), 'error' );
		}
		fetchComments();
	};

	const handleBanUser = async ( author, userName ) => {
		const user = userName || t( 'comments.unknownAuthor' );
		const confirmed = await confirm( {
			title: t( 'comments.banConfirmTitle' ),
			text: plainTranslation( t, 'comments.banConfirmText', { user } ),
			confirmText: t( 'comments.banUser' ),
			cancelText: t( 'comments.cancel' ),
			tone: 'danger',
		} );
		if ( ! confirmed ) {
			return;
		}
		try {
			await banUser( author );
			notify(
				plainTranslation( t, 'comments.bannedText', { user } ),
				'success'
			);
		} catch ( err ) {
			notify( failureText( err, t( 'users.banErrorText' ) ), 'error' );
		}
		fetchComments();
	};

	const renderVisibilityLabel = () => {
		switch ( postConfig.visibility ) {
			case 'public':
				return t( 'comments.visibility.public' );
			case 'private':
				return t( 'comments.visibility.private' );
			case 'restricted':
				return t( 'comments.visibility.restricted' );
			default:
				return postConfig.visibility;
		}
	};

	/**
	 * The header of a comment or a reply: avatar, name, date, language and actions.
	 *
	 * @param {Object}  comment A comment of P6.
	 * @param {boolean} isReply Whether it is a reply.
	 * @return {Element} The header.
	 */
	const renderHeader = ( comment, isReply ) => (
		<Box
			sx={ {
				display: 'flex',
				alignItems: 'center',
				justifyContent: 'space-between',
			} }
		>
			<Box sx={ { display: 'flex', alignItems: 'center', flexGrow: 1 } }>
				<Avatar
					sx={ {
						width: isReply ? 24 : 32,
						height: isReply ? 24 : 32,
						mr: isReply ? 1 : 1.5,
						flexShrink: 0,
					} }
					src={ comment.profile?.picture || undefined }
					imgProps={ { style: { objectFit: 'cover' } } }
				>
					{ ! comment.profile?.picture &&
						( comment.profile?.name?.charAt( 0 ) || 'U' ) }
				</Avatar>
				<Box>
					<Typography
						variant="subtitle2"
						sx={ { fontWeight: 600 } }
						data-testid="qlc-comment-name"
					>
						{ comment.profile?.name ||
							t( 'comments.unknownAuthor' ) }
					</Typography>
					<Typography variant="caption" color="textSecondary">
						{ formatDate( comment.timestamp ) }
						{ ! isReply &&
							comment.isEdited &&
							` • ${ t( 'comments.edited' ) }` }
						{ comment.language &&
							comment.language !== 'un' &&
							` • ${ t(
								`comments.language.${ comment.language }`,
								{
									defaultValue:
										comment.language.toUpperCase(),
								}
							) }` }
					</Typography>
				</Box>
			</Box>
			<Box
				sx={ {
					display: 'flex',
					alignItems: 'center',
					gap: isReply ? 0.5 : 1,
					flexShrink: 0,
				} }
			>
				<Box sx={ { display: 'flex', alignItems: 'center' } }>
					<Tooltip title={ t( 'comments.like' ) }>
						<IconButton
							size="small"
							aria-label={ t( 'comments.like' ) }
						>
							<ThumbUpIcon
								fontSize="small"
								sx={ { color: 'primary.main' } }
							/>
						</IconButton>
					</Tooltip>
					<Typography
						variant="caption"
						sx={ { fontWeight: 600, minWidth: isReply ? 10 : 15 } }
					>
						{ comment.likes }
					</Typography>
				</Box>
				<Box
					sx={ {
						display: 'flex',
						alignItems: 'center',
						ml: isReply ? 0 : 1,
						gap: 0.5,
					} }
				>
					<Tooltip title={ t( 'comments.banUser' ) }>
						<IconButton
							size="small"
							aria-label={ t( 'comments.banUser' ) }
							data-testid="qlc-comment-ban"
							onClick={ () =>
								handleBanUser(
									comment.author,
									comment.profile?.name
								)
							}
						>
							<BlockIcon fontSize="small" color="error" />
						</IconButton>
					</Tooltip>
					<Tooltip title={ t( 'comments.delete' ) }>
						<IconButton
							size="small"
							aria-label={ t( 'comments.delete' ) }
							data-testid="qlc-comment-delete"
							onClick={ () => handleDeleteComment( comment._id ) }
						>
							<DeleteIcon fontSize="small" color="error" />
						</IconButton>
					</Tooltip>
				</Box>
			</Box>
		</Box>
	);

	return (
		<Box
			className="post-comments-container"
			data-testid="qlc-post-comments"
			sx={ {
				width: '100%',
				gap: 2,
				display: 'flex',
				flexDirection: 'column',
			} }
		>
			<Paper
				elevation={ 0 }
				sx={ { p: 0, background: 'var(--content-bg)' } }
			>
				<Box
					sx={ {
						display: 'flex',
						justifyContent: 'space-between',
						alignItems: 'center',
						p: 2,
					} }
				>
					<Box
						sx={ {
							display: 'flex',
							alignItems: 'center',
							flexGrow: 1,
						} }
					>
						<Tooltip title={ t( 'comments.back' ) }>
							<IconButton
								onClick={ handleBackClick }
								size="small"
								sx={ { mr: 1 } }
								aria-label={ t( 'comments.back' ) }
								data-testid="qlc-post-comments-back"
							>
								<ArrowBackIcon
									fontSize="small"
									sx={ ( theme ) => ( {
										transform:
											theme.direction === 'rtl'
												? 'scaleX(-1)'
												: 'none',
									} ) }
								/>
							</IconButton>
						</Tooltip>
						<Typography
							variant="h5"
							dir="auto"
							sx={ { fontWeight: 500 } }
						>
							{ truncateText( postConfig.description ) ||
								t( 'comments.title' ) }
						</Typography>
					</Box>

					<Box
						sx={ {
							display: 'flex',
							alignItems: 'center',
							gap: 1,
							flexShrink: 0,
						} }
					>
						<Tooltip title={ t( 'comments.refresh' ) }>
							<IconButton
								onClick={ handleRefresh }
								size="small"
								aria-label={ t( 'comments.refresh' ) }
							>
								<RefreshIcon fontSize="small" />
							</IconButton>
						</Tooltip>
					</Box>
				</Box>
			</Paper>

			<Paper
				elevation={ 0 }
				sx={ { background: 'var(--content-bg)', p: 0, mb: 2 } }
			>
				<Box
					sx={ {
						display: 'flex',
						flexWrap: 'wrap',
						gap: 1,
						p: 2,
						background: 'var(--surface-color)',
						borderRadius: 'inherit',
						alignItems: 'center',
						justifyContent: 'flex-start',
					} }
				>
					<TextField
						fullWidth
						variant="outlined"
						size="small"
						placeholder={ t( 'comments.searchPlaceholder' ) }
						onChange={ ( e ) =>
							handleSearchChange( e.target.value )
						}
						InputProps={ {
							startAdornment: (
								<SearchIcon color="action" fontSize="small" />
							),
						} }
						inputProps={ { 'aria-label': t( 'comments.search' ) } }
						sx={ { flexGrow: 1, minWidth: '150px' } }
					/>
				</Box>
			</Paper>

			{ loading && (
				<Box className="loading-container">
					<CircularProgress size={ 24 } />
				</Box>
			) }
			{ ! loading && error && (
				<Paper
					className="error-paper"
					elevation={ 0 }
					sx={ { p: 3, textAlign: 'center' } }
				>
					<Typography
						variant="body2"
						color="error"
						data-testid="qlc-post-comments-error"
					>
						{ error }
					</Typography>
					<Button size="small" onClick={ fetchComments }>
						{ t( 'comments.retry' ) }
					</Button>
				</Paper>
			) }
			{ ! loading && ! error && (
				<>
					<Paper
						elevation={ 0 }
						sx={ {
							width: '100%',
							gap: 2,
							display: 'flex',
							flexDirection: 'column',
							p: 0,
						} }
					>
						<Box
							sx={ {
								display: 'flex',
								flexWrap: 'wrap',
								gap: 1,
								p: 2,
							} }
						>
							<Chip
								label={ `${ t( 'comments.totalComments' ) }: ${
									pagination.totalItems
								}` }
								size="small"
								data-testid="qlc-post-comments-total"
							/>
							<Chip
								icon={ <FilterAltIcon fontSize="small" /> }
								label={ `${ t( 'comments.commentsAllowed' ) }: ${
									postConfig.allowComments
										? t( 'comments.yes' )
										: t( 'comments.no' )
								}` }
								size="small"
							/>
							<Chip
								icon={ <FilterAltIcon fontSize="small" /> }
								label={ `${ t( 'comments.toxicityFilter' ) }: ${
									postConfig.toxicityFilter
										? t( 'comments.active' )
										: t( 'comments.inactive' )
								}` }
								size="small"
							/>
							<Chip
								icon={ <VisibilityIcon fontSize="small" /> }
								label={ `${ t(
									'comments.visibility.label'
								) }: ${ renderVisibilityLabel() }` }
								size="small"
							/>
							{ postConfig.enable_content_moderation && (
								<>
									<Chip
										icon={ <GavelIcon fontSize="small" /> }
										label={
											<Box
												display="flex"
												alignItems="center"
											>
												{ t(
													'comments.moderationActive'
												) }
												<ArrowDropDownIcon fontSize="small" />
											</Box>
										}
										size="small"
										onClick={ ( event ) =>
											setPromptAnchorEl(
												event.currentTarget
											)
										}
										clickable
									/>
									<Popover
										anchorEl={ promptAnchorEl }
										open={ Boolean( promptAnchorEl ) }
										onClose={ () =>
											setPromptAnchorEl( null )
										}
										anchorOrigin={ {
											vertical: 'bottom',
											horizontal: 'left',
										} }
										transformOrigin={ {
											vertical: 'top',
											horizontal: 'left',
										} }
									>
										<Box
											sx={ {
												width: 320,
												maxWidth: '100%',
												p: 2,
											} }
										>
											<Typography
												variant="subtitle2"
												gutterBottom
											>
												{ t(
													'comments.moderationPromptTitle'
												) }
											</Typography>
											<Typography variant="body2">
												{ postConfig.moderation_prompt ||
													t(
														'comments.noModerationPrompt'
													) }
											</Typography>
										</Box>
									</Popover>
								</>
							) }
							{ postConfig.banned_words?.length > 0 && (
								<>
									<Chip
										icon={ <BlockIcon fontSize="small" /> }
										label={
											<Box
												display="flex"
												alignItems="center"
											>
												{ t( 'comments.bannedWords' ) }
												<ArrowDropDownIcon fontSize="small" />
											</Box>
										}
										size="small"
										onClick={ ( event ) =>
											setWordsAnchorEl(
												event.currentTarget
											)
										}
										clickable
									/>
									<Popover
										anchorEl={ wordsAnchorEl }
										open={ Boolean( wordsAnchorEl ) }
										onClose={ () =>
											setWordsAnchorEl( null )
										}
										anchorOrigin={ {
											vertical: 'bottom',
											horizontal: 'left',
										} }
										transformOrigin={ {
											vertical: 'top',
											horizontal: 'left',
										} }
									>
										<Box
											sx={ {
												width: 320,
												maxWidth: '100%',
											} }
										>
											<List dense>
												<ListItem>
													<ListItemText
														primary={ t(
															'comments.bannedWords'
														) }
														secondary={ t(
															'comments.bannedWordsCount',
															{
																count: postConfig
																	.banned_words
																	.length,
															}
														) }
													/>
												</ListItem>
												<Divider />
												<Box
													sx={ {
														maxHeight: 200,
														overflow: 'auto',
													} }
												>
													{ postConfig.banned_words.map(
														( word, index ) => (
															<ListItem
																key={ index }
																dense
															>
																<ListItemText
																	primary={ `${
																		index +
																		1
																	}. ${ word }` }
																	sx={ {
																		ml: 2,
																	} }
																/>
															</ListItem>
														)
													) }
												</Box>
											</List>
										</Box>
									</Popover>
								</>
							) }
						</Box>

						<Box
							sx={ {
								width: '100%',
								gap: 1,
								display: 'flex',
								flexDirection: 'column',
								p: 2,
							} }
						>
							{ comments.length === 0 ? (
								<Paper
									elevation={ 0 }
									sx={ {
										p: 2,
										textAlign: 'center',
										background: 'none',
									} }
								>
									<Typography variant="body2">
										{ t( 'comments.noComments' ) }
									</Typography>
								</Paper>
							) : (
								comments.map( ( comment ) => (
									<StyledReplyPaper
										key={ comment._id }
										elevation={ 0 }
										isreply="false"
										sx={ {
											borderBottom:
												'1px solid var(--border-gray)',
										} }
										data-testid="qlc-comment"
										data-id={ comment._id }
									>
										{ renderHeader( comment, false ) }

										<Typography
											sx={ { mt: 1, ml: 4.7 } }
											dir="auto"
											data-testid="qlc-comment-text"
										>
											<Highlighted
												text={ comment.text }
												term={ searchTerm }
											/>
										</Typography>

										{ comment.replies?.length > 0 && (
											<>
												<Button
													size="small"
													startIcon={
														expandedReplies[
															comment._id
														] ? (
															<ExpandLessIcon />
														) : (
															<ExpandMoreIcon />
														)
													}
													onClick={ () =>
														toggleReplies(
															comment._id
														)
													}
													sx={ {
														mt: 1,
														ml: 4.7,
														textTransform: 'none',
													} }
													data-testid="qlc-comment-replies-toggle"
												>
													{ expandedReplies[
														comment._id
													]
														? t(
																'comments.hideReplies'
															)
														: `${ comment.replies.length } ${ t(
																'comments.replies'
															) }` }
												</Button>
												<Collapse
													in={ Boolean(
														expandedReplies[
															comment._id
														]
													) }
												>
													<Box
														sx={ {
															borderLeft: 2,
															borderColor:
																'divider',
															ml: 5,
															pl: 2,
															mt: 1,
														} }
													>
														{ comment.replies.map(
															( reply ) => (
																<StyledReplyPaper
																	key={
																		reply._id
																	}
																	elevation={
																		0
																	}
																	isreply="true"
																	sx={ {
																		p: 1.5,
																	} }
																	data-testid="qlc-comment"
																	data-id={
																		reply._id
																	}
																>
																	{ renderHeader(
																		reply,
																		true
																	) }
																	<Typography
																		sx={ {
																			mt: 0.5,
																			ml: 4,
																		} }
																		dir="auto"
																		data-testid="qlc-comment-text"
																	>
																		<Highlighted
																			text={
																				reply.text
																			}
																			term={
																				searchTerm
																			}
																		/>
																	</Typography>
																</StyledReplyPaper>
															)
														) }
													</Box>
												</Collapse>
											</>
										) }
									</StyledReplyPaper>
								) )
							) }
						</Box>
					</Paper>
					<TablePagination
						component="div"
						count={ pagination.totalItems }
						rowsPerPage={ pagination.limit }
						page={ pagination.page }
						onPageChange={ handlePageChange }
						onRowsPerPageChange={ handleLimitChange }
						rowsPerPageOptions={ [ 5, 10, 25 ] }
						labelRowsPerPage={ t( 'common.itemsPerPage' ) }
						labelDisplayedRows={ ( { from, to, count } ) =>
							`${ from }-${ to } ${ t( 'common.of' ) } ${ count }`
						}
						className="pagination"
					/>
				</>
			) }
		</Box>
	);
}
