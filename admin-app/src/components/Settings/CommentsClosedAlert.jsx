/**
 * One warning while WordPress keeps comments closed (src/Admin/Status/ClosedComments.php), on the Dashboard and
 * Settings tabs and at the end of the setup wizard: the plugin is then set up and shows nothing on the site. It says
 * what is closed, new posts or the published ones, and links the WordPress screens that open them. It has no close
 * button: it lasts as long as the comments are closed. The state is the page load's, and those screens load another
 * page.
 *
 * SPDX-License-Identifier: MIT
 */
import { useTranslation } from 'react-i18next';
import { Alert, AlertTitle, Link, Typography } from '@mui/material';
import { getBootstrap } from '../../platform/bootstrap';

/**
 * What is closed, with its link.
 *
 * @param {Object} props
 * @param {string} props.text   What is closed and where it is opened.
 * @param {string} props.link   The link's text.
 * @param {string} props.href   The WordPress screen.
 * @param {string} props.testId The link's test id.
 * @return {Element} The line.
 */
function ClosedLine( { text, link, href, testId } ) {
	return (
		<Typography variant="body2" sx={ { mt: 0.5 } }>
			{ text }{ ' ' }
			<Link
				href={ href }
				color="inherit"
				underline="always"
				data-testid={ testId }
			>
				{ link }
			</Link>
		</Typography>
	);
}

/**
 * @return {Element|null} The alert, or nothing.
 */
export default function CommentsClosedAlert() {
	const { t } = useTranslation();
	const closed = getBootstrap().commentsClosed;
	if ( ! closed ) {
		return null;
	}

	return (
		<Alert
			severity="warning"
			data-testid="qlc-comments-closed"
			sx={ { mb: 2, maxWidth: 900, textAlign: 'start' } }
		>
			<AlertTitle>{ t( 'admin.comments_closed.title' ) }</AlertTitle>
			{ t( 'admin.comments_closed.intro' ) }
			{ closed.newPosts && (
				<ClosedLine
					text={ t( 'admin.comments_closed.new_posts' ) }
					link={ t( 'admin.comments_closed.settings_link' ) }
					href={ closed.settingsUrl }
					testId="qlc-comments-closed-settings"
				/>
			) }
			{ closed.published && (
				<ClosedLine
					text={ t( 'admin.comments_closed.published' ) }
					link={ t( 'admin.comments_closed.posts_link' ) }
					href={ closed.postsUrl }
					testId="qlc-comments-closed-posts"
				/>
			) }
		</Alert>
	);
}
