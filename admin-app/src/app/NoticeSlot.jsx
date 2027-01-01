/**
 * The app shell's one notice slot (task 5.9; survey §8): under the tab bar, at most one notice at a time, errors
 * first (components/Cloud/cloud.js shellNotice()):
 *
 * - in cloud mode, the site's Quelora Cloud account is suspended (decision D150; the screens that read the cloud fail,
 *   new posts and members wait to be sent): pay or export and return to local mode, with a link to the Cloud tab;
 * - in cloud mode, Quelora Cloud refused the site key (the sync jobs wait): a link to the Cloud tab's connection;
 * - in cloud mode, the site's Quelora Cloud account has no plan and is read-only (decision D154; readers cannot
 *   comment, everything else works): buy a plan or export and return to local mode, with a link to the Cloud tab;
 * - after a plugin update, "What's new" (decision D102), dismissed per user up to the running version;
 * - on the Dashboard tab only, one line about Quelora Cloud (decision D101: local mode, a set-up site,
 *   administrators), dismissed for good per user. No tracking: the link opens the plugin's own Cloud tab;
 * - on the same tab, one line that asks an administrator for a review in the WordPress.org directory, two weeks after
 *   they first opened the app and once the site has comments (UserNotices), dismissed for good per user.
 *
 * Nothing of this reaches wp-admin's own notices: the plugin registers no promotional `admin_notices`.
 *
 * SPDX-License-Identifier: MIT
 */
import { lazy, Suspense, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Alert, Box, Button, IconButton } from '@mui/material';
import { Close as CloseIcon } from '@mui/icons-material';
import { dismissNotice } from '../api/notices';
import { shellNotice } from '../components/Cloud/cloud';
import AdminLink from '../platform/router/AdminLink';

/** Where WordPress.org takes reviews of the plugin. */
const REVIEW_URL =
	'https://wordpress.org/support/plugin/quelora-comments/reviews/#new-post';

const WhatsNewDialog = lazy(
	() => import( /* webpackChunkName: "whats-new" */ './WhatsNewDialog' )
);

/**
 * The close button of a dismissible notice.
 *
 * @param {Object}     props
 * @param {() => void} props.onClick Dismisses it.
 * @param {string}     props.testId  The test id.
 * @return {Element} The button.
 */
function Dismiss( { onClick, testId } ) {
	const { t } = useTranslation();
	return (
		<IconButton
			size="small"
			color="inherit"
			onClick={ onClick }
			aria-label={ t( 'admin.notices.dismiss' ) }
			data-testid={ testId }
		>
			<CloseIcon fontSize="small" />
		</IconButton>
	);
}

/**
 * @param {Object}                  props
 * @param {Object}                  props.bootstrap  The bootstrap object.
 * @param {string}                  props.tab        The open section's slug.
 * @param {boolean}                 props.whatsNew   Whether the "What's new" dialog is open (the shell's button opens it too).
 * @param {(open: boolean) => void} props.onWhatsNew Opens or closes it.
 * @return {Element|null} The notice and the dialog.
 */
export default function NoticeSlot( { bootstrap, tab, whatsNew, onWhatsNew } ) {
	const { t } = useTranslation();
	const [ dismissed, setDismissed ] = useState( {} );
	const notice = shellNotice( { bootstrap, tab, dismissed } );
	const version = bootstrap.notices?.whatsNew?.version || bootstrap.version;

	const dismiss = ( id ) => {
		setDismissed( ( current ) => ( { ...current, [ id ]: true } ) );
		// Best effort: a failure shows the notice again on the next page, nothing else.
		dismissNotice( id ).catch( () => {} );
	};

	let alert = null;
	if ( notice?.id === 'cloud-suspended' ) {
		alert = (
			<Alert
				severity="error"
				data-testid="qlc-notice-cloud-suspended"
				action={
					bootstrap.caps?.manage_options ? (
						<Button
							color="inherit"
							size="small"
							component={ AdminLink }
							to={ { tab: 'cloud' } }
						>
							{ t( 'admin.notices.cloud_suspended_action' ) }
						</Button>
					) : null
				}
			>
				{ t( 'admin.notices.cloud_suspended' ) }
			</Alert>
		);
	} else if ( notice?.id === 'cloud-problem' ) {
		alert = (
			<Alert
				severity="error"
				data-testid="qlc-notice-cloud-problem"
				action={
					<Button
						color="inherit"
						size="small"
						component={ AdminLink }
						to={ { tab: 'cloud', section: 'connection' } }
					>
						{ t( 'admin.notices.cloud_problem_action' ) }
					</Button>
				}
			>
				{ t( 'admin.notices.cloud_problem', {
					code: bootstrap.cloudProblem,
				} ) }
			</Alert>
		);
	} else if ( notice?.id === 'cloud-read-only' ) {
		// No close button: it lasts as long as the account has no plan (decision D154, as D150).
		alert = (
			<Alert
				severity="warning"
				data-testid="qlc-notice-cloud-read-only"
				action={
					bootstrap.caps?.manage_options ? (
						<Button
							color="inherit"
							size="small"
							component={ AdminLink }
							to={ { tab: 'cloud' } }
						>
							{ t( 'admin.notices.cloud_read_only_action' ) }
						</Button>
					) : null
				}
			>
				{ t( 'admin.notices.cloud_read_only' ) }
			</Alert>
		);
	} else if ( notice?.id === 'whats-new' ) {
		alert = (
			<Alert
				severity="info"
				data-testid="qlc-notice-whats-new"
				action={
					<Box
						sx={ {
							display: 'flex',
							alignItems: 'center',
							gap: 0.5,
						} }
					>
						<Button
							color="inherit"
							size="small"
							onClick={ () => onWhatsNew( true ) }
							data-testid="qlc-notice-whats-new-open"
						>
							{ t( 'admin.notices.whats_new_action' ) }
						</Button>
						<Dismiss
							onClick={ () => dismiss( 'whats-new' ) }
							testId="qlc-notice-whats-new-dismiss"
						/>
					</Box>
				}
			>
				{ t( 'admin.notices.whats_new', { version } ) }
			</Alert>
		);
	} else if ( notice?.id === 'cloud-promotion' ) {
		alert = (
			<Alert
				severity="info"
				data-testid="qlc-notice-cloud-promotion"
				action={
					<Box
						sx={ {
							display: 'flex',
							alignItems: 'center',
							gap: 0.5,
						} }
					>
						<Button
							color="inherit"
							size="small"
							component={ AdminLink }
							to={ { tab: 'cloud' } }
							data-testid="qlc-notice-cloud-promotion-learn"
						>
							{ t( 'admin.notices.promotion_action' ) }
						</Button>
						<Dismiss
							onClick={ () => dismiss( 'cloud-promotion' ) }
							testId="qlc-notice-cloud-promotion-dismiss"
						/>
					</Box>
				}
			>
				{ t( 'admin.notices.promotion' ) }
			</Alert>
		);
	} else if ( notice?.id === 'review' ) {
		alert = (
			<Alert
				severity="info"
				data-testid="qlc-notice-review"
				action={
					<Box
						sx={ {
							display: 'flex',
							alignItems: 'center',
							gap: 0.5,
						} }
					>
						<Button
							color="inherit"
							size="small"
							href={ REVIEW_URL }
							target="_blank"
							rel="noopener noreferrer"
							onClick={ () => dismiss( 'review' ) }
							data-testid="qlc-notice-review-open"
						>
							{ t( 'admin.notices.review_action' ) }
						</Button>
						<Dismiss
							onClick={ () => dismiss( 'review' ) }
							testId="qlc-notice-review-dismiss"
						/>
					</Box>
				}
			>
				{ t( 'admin.notices.review' ) }
			</Alert>
		);
	}

	return (
		<>
			{ alert && (
				<Box sx={ { pt: 2 } } data-testid="qlc-notice-slot">
					{ alert }
				</Box>
			) }
			{ whatsNew && (
				<Suspense fallback={ null }>
					<WhatsNewDialog
						version={ version }
						onClose={ () => {
							onWhatsNew( false );
							if ( notice?.id === 'whats-new' ) {
								dismiss( 'whats-new' );
							}
						} }
					/>
				</Suspense>
			) }
		</>
	);
}
