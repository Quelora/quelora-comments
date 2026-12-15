/**
 * Quelora Cloud's Terms of Service and Privacy Policy (decision D149): nothing is sent to the cloud until a site
 * administrator accepts them here. A plain summary of what the cloud receives (the readme's list), then an unchecked
 * checkbox whose links open the documents in a new tab; checking it records the acceptance (`POST /cloud/terms`), after
 * which the box stays checked and says who accepted and when. Connect, Test connection and every step of the move
 * stay disabled until then, and the server refuses them anyway (`quelora_cloud_terms_required`).
 *
 * When a plugin update asks for a newer version, a warning without a close button says that new and changed posts
 * and user accounts wait until an administrator accepts it, while the comments, moderation and personal data
 * requests go on; on this tab only (decision D101: no site-wide notice).
 *
 * SPDX-License-Identifier: MIT
 */
import { useState } from 'react';
import { Trans, useTranslation } from 'react-i18next';
import {
	Alert,
	Box,
	Checkbox,
	CircularProgress,
	FormControlLabel,
	Link,
	Typography,
} from '@mui/material';
import { acceptTerms } from '../../api/cloud';
import { useNotify } from '../../platform/notify/useNotify';
import { formatTime } from './format';
import { visuallyHidden } from './PromotionCard';
import useCloudText from './useCloudText';

/**
 * A link to one of the documents, in a new tab.
 *
 * @param {Object}          props
 * @param {string}          props.href       The address.
 * @param {string}          props.testId     The test id.
 * @param {React.ReactNode} [props.children] The text (Trans gives it).
 * @return {Element} The link.
 */
function DocumentLink( { href, testId, children } ) {
	const { t } = useTranslation();
	return (
		<Link
			href={ href }
			target="_blank"
			rel="noopener noreferrer"
			data-testid={ testId }
			sx={ { position: 'relative' } }
		>
			{ children }
			{ /* Pinned inside the link: an inline link is not positioned, so in right to left the hidden text would
			     otherwise sit where the line ends, past the app's edge. */ }
			<Box component="span" sx={ { ...visuallyHidden, top: 0, left: 0 } }>
				{ ` ${ t( 'cloud.new_tab' ) }` }
			</Box>
		</Link>
	);
}

/**
 * Who accepted and when.
 *
 * @param {Object}                                    accepted The stored acceptance (`terms.accepted`).
 * @param {string}                                    language The app's language.
 * @param {(key: string, options?: Object) => string} t        The translation function.
 * @return {{name: string, time: string}} The values of the texts.
 */
function acceptedBy( accepted, language, t ) {
	return {
		name:
			accepted.userName ||
			t( 'cloud.terms.unknown_user', { id: accepted.userId } ),
		time: formatTime( accepted.acceptedAt, language ),
	};
}

/**
 * @param {Object}                   props
 * @param {Object}                   props.terms     `GET /cloud/status` `terms`.
 * @param {(status: Object) => void} props.onChanged Receives the status after the acceptance.
 * @return {Element} The section.
 */
export default function TermsConsent( { terms, onChanged } ) {
	const { t, i18n } = useTranslation();
	const notify = useNotify();
	const { errorText } = useCloudText();
	const [ busy, setBusy ] = useState( false );
	if ( ! terms ) {
		return null;
	}
	const accepted = terms.accepted || null;
	const outdated = ! terms.current && accepted !== null;

	const accept = async ( event ) => {
		if ( ! event.target.checked || busy ) {
			return;
		}
		setBusy( true );
		try {
			onChanged(
				await acceptTerms( terms.termsVersion, terms.privacyVersion )
			);
		} catch ( failure ) {
			notify( errorText( failure ), 'error' );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Box
			component="section"
			aria-labelledby="qlc-cloud-terms-title"
			data-testid="qlc-cloud-terms"
			data-current={ terms.current ? 'true' : 'false' }
			sx={ ( theme ) => ( {
				mb: 3,
				pb: 2,
				borderBottom: `1px solid ${ theme.wp.border }`,
			} ) }
		>
			<Typography
				variant="subtitle1"
				component="h3"
				id="qlc-cloud-terms-title"
				sx={ { fontWeight: 600, mb: 1 } }
			>
				{ t( 'cloud.terms.title' ) }
			</Typography>
			{ outdated && (
				<Alert
					severity="warning"
					sx={ { mb: 1.5 } }
					data-testid="qlc-cloud-terms-outdated"
				>
					{ t(
						'cloud.terms.outdated',
						acceptedBy( accepted, i18n.language, t )
					) }
				</Alert>
			) }
			{ ! terms.current && (
				<>
					<Typography variant="body2" sx={ { mb: 0.5 } }>
						{ t( 'cloud.terms.lead' ) }
					</Typography>
					<Box
						component="ul"
						data-testid="qlc-cloud-terms-summary"
						sx={ { mt: 0, mb: 1, pl: 3 } }
					>
						{ [ 'sent_connect', 'sent_move', 'sent_cloud' ].map(
							( key ) => (
								<Typography
									key={ key }
									component="li"
									variant="body2"
								>
									{ t( `cloud.terms.${ key }` ) }
								</Typography>
							)
						) }
					</Box>
				</>
			) }
			<Box sx={ { display: 'flex', alignItems: 'center', gap: 1 } }>
				<FormControlLabel
					control={
						<Checkbox
							checked={ Boolean( terms.current ) || busy }
							onChange={ accept }
							disabled={ busy || Boolean( terms.current ) }
							slotProps={ {
								input: {
									'data-testid': 'qlc-cloud-terms-accept',
								},
							} }
						/>
					}
					label={
						<Trans
							i18nKey="cloud.terms.accept"
							components={ {
								terms: (
									<DocumentLink
										href={ terms.termsUrl }
										testId="qlc-cloud-terms-link"
									/>
								),
								privacy: (
									<DocumentLink
										href={ terms.privacyUrl }
										testId="qlc-cloud-privacy-link"
									/>
								),
							} }
						/>
					}
				/>
				{ busy && (
					<CircularProgress
						size={ 20 }
						aria-label={ t( 'cloud.terms.accepting' ) }
					/>
				) }
			</Box>
			{ terms.current && accepted && (
				<Typography
					variant="body2"
					color="text.secondary"
					data-testid="qlc-cloud-terms-accepted"
				>
					{ t( 'cloud.terms.accepted', {
						...acceptedBy( accepted, i18n.language, t ),
						termsVersion: accepted.termsVersion,
						privacyVersion: accepted.privacyVersion,
					} ) }
				</Typography>
			) }
		</Box>
	);
}
