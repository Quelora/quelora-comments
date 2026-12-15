/**
 * The comments held for approval, above the reports (stage 11.3, plan specs/audio-comments.md §13.2). Every audio
 * comment waits here for a moderator, whoever posted it: the moderator plays the recording next to its text, then
 * approves it (M7, it is published) or rejects it (M3 on the held comment, which deletes the recording). Oldest
 * first, the queue's order (M8). Shown only while something waits.
 *
 * Texts are printed as text (defect C2). A recording is fetched only when its player is opened (M9).
 *
 * SPDX-License-Identifier: MIT
 */
import { useCallback, useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import {
	Box,
	Button,
	CircularProgress,
	Link,
	Paper,
	Stack,
	Typography,
} from '@mui/material';
import {
	CheckCircle as CheckCircleIcon,
	Delete as DeleteIcon,
	PlayArrow as PlayArrowIcon,
} from '@mui/icons-material';
import {
	approveComment,
	getCommentAudio,
	getHeldComments,
	hideComment,
} from '../../api/reports';
import { failureText, plainTranslation } from '../Moderation/moderationText';
import { useConfirm } from '../../platform/notify/useConfirm';
import { useNotify } from '../../platform/notify/useNotify';

/**
 * One held comment: author, post, date, text, player and actions.
 *
 * @param {Object}               props
 * @param {Object}               props.comment The comment (ModeratedComment with its `post`).
 * @param {(id: string) => void} props.onDone  Called once it was approved or rejected.
 * @return {Element} The entry.
 */
function HeldComment( { comment, onDone } ) {
	const { t } = useTranslation();
	const confirm = useConfirm();
	const notify = useNotify();
	const [ audio, setAudio ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const author =
		comment.profile?.name ||
		comment.author ||
		t( 'comments.unknownAuthor' );

	const play = async () => {
		setBusy( true );
		try {
			setAudio( await getCommentAudio( comment._id ) );
		} catch ( err ) {
			notify( failureText( err, t( 'common.error' ) ), 'error' );
		} finally {
			setBusy( false );
		}
	};

	const act = async ( action, success ) => {
		setBusy( true );
		try {
			await action();
			notify( success, 'success' );
			onDone( comment._id );
		} catch ( err ) {
			notify( failureText( err, t( 'common.error' ) ), 'error' );
			setBusy( false );
		}
	};

	const reject = async () => {
		const confirmed = await confirm( {
			title: t( 'reports.heldRejectTitle' ),
			text: plainTranslation( t, 'reports.heldRejectText', {
				comment: comment.text,
			} ),
			confirmText: t( 'reports.heldReject' ),
			cancelText: t( 'common.cancel' ),
			tone: 'danger',
		} );
		if ( confirmed ) {
			await act(
				() => hideComment( comment._id ),
				t( 'reports.heldRejected' )
			);
		}
	};

	return (
		<Box
			component="li"
			data-testid="qlc-held-comment"
			data-comment-id={ comment._id }
			sx={ {
				listStyle: 'none',
				p: 2,
				borderTop: 1,
				borderColor: 'divider',
			} }
		>
			<Typography variant="body2" color="text.secondary">
				{ author }
				{ comment.post && (
					<>
						{ ' · ' }
						{ comment.post.link ? (
							<Link
								href={ comment.post.link }
								target="_blank"
								rel="noopener noreferrer"
							>
								{ comment.post.title || comment.post.entity }
							</Link>
						) : (
							comment.post.title || comment.post.entity
						) }
					</>
				) }
				{ comment.timestamp &&
					` · ${ new Date( comment.timestamp ).toLocaleString() }` }
			</Typography>
			<Typography
				variant="body1"
				sx={ {
					my: 1,
					whiteSpace: 'pre-wrap',
					wordBreak: 'break-word',
				} }
				data-testid="qlc-held-text"
			>
				{ comment.text }
			</Typography>
			{ audio ? (
				<audio
					controls
					src={ audio }
					data-testid="qlc-held-player"
					style={ { maxWidth: '100%' } }
				/>
			) : (
				comment.hasAudio && (
					<Button
						size="small"
						startIcon={ <PlayArrowIcon /> }
						onClick={ play }
						disabled={ busy }
						data-testid="qlc-held-play"
					>
						{ t( 'reports.heldPlay' ) }
					</Button>
				)
			) }
			<Stack direction="row" spacing={ 1 } sx={ { mt: 1 } }>
				<Button
					variant="contained"
					size="small"
					startIcon={ <CheckCircleIcon /> }
					onClick={ () =>
						act(
							() => approveComment( comment._id ),
							t( 'reports.heldApproved' )
						)
					}
					disabled={ busy }
					data-testid="qlc-held-approve"
				>
					{ t( 'reports.heldApprove' ) }
				</Button>
				<Button
					variant="outlined"
					color="error"
					size="small"
					startIcon={ <DeleteIcon /> }
					onClick={ reject }
					disabled={ busy }
					data-testid="qlc-held-reject"
				>
					{ t( 'reports.heldReject' ) }
				</Button>
			</Stack>
		</Box>
	);
}

/**
 * @return {Element|null} The panel, or nothing while no comment waits.
 */
export default function HeldComments() {
	const { t } = useTranslation();
	const notify = useNotify();
	const [ comments, setComments ] = useState( [] );
	const [ hasMore, setHasMore ] = useState( false );
	const [ loading, setLoading ] = useState( true );

	const load = useCallback(
		async ( after = null ) => {
			setLoading( true );
			try {
				const page = await getHeldComments( after );
				setComments( ( previous ) =>
					after
						? [ ...previous, ...( page.comments || [] ) ]
						: page.comments || []
				);
				setHasMore( page.hasMore === true );
			} catch ( err ) {
				notify( failureText( err, t( 'common.error' ) ), 'error' );
			} finally {
				setLoading( false );
			}
		},
		[ notify, t ]
	);

	useEffect( () => {
		load();
	}, [ load ] );

	if ( comments.length === 0 ) {
		return null;
	}

	const done = ( id ) =>
		setComments( ( previous ) =>
			previous.filter( ( comment ) => comment._id !== id )
		);

	return (
		<Paper
			elevation={ 0 }
			sx={ { mb: 2, p: 0 } }
			data-testid="qlc-held-comments"
		>
			<Box sx={ { p: 2 } }>
				<Typography variant="h6" component="h2">
					{ t( 'reports.heldTitle' ) }
				</Typography>
				<Typography variant="body2" color="text.secondary">
					{ t( 'reports.heldLead' ) }
				</Typography>
			</Box>
			<Box component="ul" sx={ { m: 0, p: 0 } }>
				{ comments.map( ( comment ) => (
					<HeldComment
						key={ comment._id }
						comment={ comment }
						onDone={ done }
					/>
				) ) }
			</Box>
			{ hasMore && (
				<Box sx={ { p: 2 } }>
					<Button
						onClick={ () =>
							load( comments[ comments.length - 1 ]._id )
						}
						disabled={ loading }
						data-testid="qlc-held-more"
					>
						{ loading ? (
							<CircularProgress size={ 16 } />
						) : (
							t( 'reports.heldMore' )
						) }
					</Button>
				</Box>
			) }
		</Paper>
	);
}
